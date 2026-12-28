<?php
/* Copyright (C) 2026 Omega Junior
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * Helpers for concurrent, traceable physical inventory counting.
 */

require_once DOL_DOCUMENT_ROOT.'/product/inventory/class/inventory.class.php';

/**
 * Return whether warehouse-reassignment audit tables are installed.
 *
 * @param DoliDB $db Database handler
 * @return bool
 */
function inventaireplusWarehouseMigrationStorageAvailable($db)
{
	return (bool) $db->DDLDescTable(MAIN_DB_PREFIX.'inventaireplus_warehouse_migration')
		&& (bool) $db->DDLDescTable(MAIN_DB_PREFIX.'inventaireplus_warehouse_migration_line');
}

/**
 * Fetch the migration for an inventory used as a source.
 *
 * @param DoliDB $db Database handler
 * @param int $inventoryId Source inventory id
 * @return object|null
 */
function inventaireplusFetchWarehouseMigration($db, $inventoryId)
{
	if (!inventaireplusWarehouseMigrationStorageAvailable($db)) return null;
	$sql = 'SELECT m.*, i.ref AS target_ref FROM '.MAIN_DB_PREFIX.'inventaireplus_warehouse_migration AS m';
	$sql .= ' INNER JOIN '.MAIN_DB_PREFIX.'inventory AS i ON i.rowid = m.fk_inventory_target AND i.entity = m.entity';
	$sql .= ' WHERE m.entity = '.((int) getEntity('inventory')).' AND m.fk_inventory_source = '.((int) $inventoryId);
	$resql = $db->query($sql);
	return ($resql ? $db->fetch_object($resql) : null);
}

/**
 * Build a unique reference for an inventory recreated in another warehouse.
 *
 * @param DoliDB $db Database handler
 * @param string $sourceRef Source inventory reference
 * @param int $warehouseId Target warehouse id
 * @return string
 */
function inventaireplusBuildReassignedInventoryRef($db, $sourceRef, $warehouseId)
{
	$base = dol_substr(trim((string) $sourceRef), 0, 26).'-W'.((int) $warehouseId).'-'.dol_print_date(dol_now(), '%Y%m%d%H%M%S');
	$base = dol_substr($base, 0, 48);
	$ref = $base;
	$suffix = 1;
	do {
		$sql = 'SELECT rowid FROM '.MAIN_DB_PREFIX.'inventory WHERE entity = '.((int) getEntity('inventory'))." AND ref = '".$db->escape($ref)."'";
		$resql = $db->query($sql);
		if ($resql && $db->num_rows($resql) === 0) return $ref;
		$ending = '-'.$suffix++;
		$ref = dol_substr($base, 0, 48 - dol_strlen($ending)).$ending;
	} while ($suffix < 1000);

	return '';
}

/**
 * Atomically recreate an open inventory in another warehouse and copy its
 * immutable collaborative contributions to the matching native lines.
 *
 * Quantities entered directly in inventorydet.qty_view, controls and verified
 * counts are deliberately not migrated.
 *
 * @param DoliDB $db Database handler
 * @param User $user Current user
 * @param int $inventoryId Source inventory id
 * @param int $targetWarehouseId Target warehouse id
 * @return array<string,mixed>
 */
function inventaireplusReassignInventoryWarehouse($db, $user, $inventoryId, $targetWarehouseId)
{
	$entity = (int) getEntity('inventory');
	$inventoryId = (int) $inventoryId;
	$targetWarehouseId = (int) $targetWarehouseId;
	if ($inventoryId <= 0 || $targetWarehouseId <= 0) return array('ok' => false, 'error' => 'InventoryPlusWarehouseMigrationInvalidRequest');
	if (!inventaireplusWarehouseMigrationStorageAvailable($db)) return array('ok' => false, 'error' => 'InventoryPlusWarehouseMigrationStorageMissing');

	$db->begin();
	try {
		$resql = $db->query('SELECT * FROM '.MAIN_DB_PREFIX.'inventory WHERE rowid = '.$inventoryId.' AND entity = '.$entity.' FOR UPDATE');
		$source = ($resql ? $db->fetch_object($resql) : null);
		if (!$source || (int) $source->status !== Inventory::STATUS_VALIDATED) throw new Exception('InventoryPlusWarehouseMigrationInventoryNotOpen');
		if ((int) $source->fk_warehouse <= 0 || (int) $source->fk_warehouse === $targetWarehouseId) throw new Exception('InventoryPlusWarehouseMigrationInvalidWarehouse');

		$resql = $db->query('SELECT rowid FROM '.MAIN_DB_PREFIX.'entrepot WHERE rowid = '.$targetWarehouseId.' AND entity IN ('.getEntity('stock').') AND statut = 1');
		if (!$resql || !$db->fetch_object($resql)) throw new Exception('InventoryPlusWarehouseMigrationInvalidWarehouse');

		$resql = $db->query('SELECT rowid, fk_inventory_target FROM '.MAIN_DB_PREFIX.'inventaireplus_warehouse_migration WHERE entity = '.$entity.' AND fk_inventory_source = '.$inventoryId.' FOR UPDATE');
		$existingMigration = ($resql ? $db->fetch_object($resql) : null);
		if ($existingMigration) return inventaireplusRollbackMigration($db, 'InventoryPlusWarehouseMigrationAlreadyDone', array('target_inventory_id' => (int) $existingMigration->fk_inventory_target));

		$resql = $db->query('SELECT rowid, status FROM '.MAIN_DB_PREFIX.'inventaireplus_count_session WHERE entity = '.$entity.' AND fk_inventory = '.$inventoryId.' FOR UPDATE');
		$sourceSession = ($resql ? $db->fetch_object($resql) : null);
		if (!$sourceSession || (int) $sourceSession->status !== 0) throw new Exception('InventoryPlusWarehouseMigrationCampaignNotOpen');

		$resql = $db->query('SELECT COUNT(*) AS movement_count FROM '.MAIN_DB_PREFIX.'inventorydet WHERE fk_inventory = '.$inventoryId.' AND fk_movement IS NOT NULL AND fk_movement > 0');
		$movementRow = ($resql ? $db->fetch_object($resql) : null);
		if (!$movementRow || (int) $movementRow->movement_count > 0) throw new Exception('InventoryPlusWarehouseMigrationMovementsExist');

		$sql = 'SELECT COUNT(*) AS contribution_count FROM '.MAIN_DB_PREFIX.'inventaireplus_count_contribution';
		$sql .= ' WHERE entity = '.$entity.' AND fk_session = '.((int) $sourceSession->rowid).' AND fk_inventory = '.$inventoryId;
		$resql = $db->query($sql);
		if (!$resql) throw new Exception('InventoryPlusCollaborativeDatabaseError');
		$contributionCountRow = $db->fetch_object($resql);
		$contributionCount = ($contributionCountRow ? (int) $contributionCountRow->contribution_count : 0);
		if ($contributionCount <= 0) throw new Exception('InventoryPlusWarehouseMigrationNoContribution');

		$sourceObject = new Inventory($db);
		if ($sourceObject->fetch($inventoryId) <= 0) throw new Exception('InventoryPlusCollaborativeDatabaseError');
		$targetRef = inventaireplusBuildReassignedInventoryRef($db, $sourceObject->ref, $targetWarehouseId);
		if ($targetRef === '') throw new Exception('InventoryPlusWarehouseMigrationReferenceFailed');

		$target = new Inventory($db);
		$target->ref = $targetRef;
		$target->title = dol_substr(trim((string) $sourceObject->title).' - correction entrepôt', 0, 255);
		$target->fk_warehouse = $targetWarehouseId;
		$target->fk_product = (int) $sourceObject->fk_product;
		$target->categories_product = (is_array($sourceObject->categories_product) ? implode(',', array_map('intval', $sourceObject->categories_product)) : (string) $sourceObject->categories_product);
		if (!empty($sourceObject->date_inventory)) $target->date_inventory = $sourceObject->date_inventory;
		if ($target->create($user) <= 0) throw new Exception('InventoryPlusWarehouseMigrationCreateFailed');
		if ($target->validate($user, 0, 0) <= 0) throw new Exception('InventoryPlusWarehouseMigrationCreateFailed');

		$sql = 'SELECT fk_product, COALESCE(batch, \'\') AS batch, COUNT(*) AS line_count FROM '.MAIN_DB_PREFIX.'inventorydet';
		$sql .= ' WHERE fk_inventory = '.((int) $target->id).' AND fk_warehouse = '.$targetWarehouseId;
		$sql .= ' GROUP BY fk_product, COALESCE(batch, \'\') HAVING COUNT(*) > 1';
		$resql = $db->query($sql);
		if (!$resql) throw new Exception('InventoryPlusCollaborativeDatabaseError');
		if ($db->fetch_object($resql)) throw new Exception('InventoryPlusWarehouseMigrationAmbiguousLine');

		$missing = array();
		$sql = 'SELECT c.fk_product, COALESCE(c.batch, \'\') AS batch, p.ref FROM '.MAIN_DB_PREFIX.'inventaireplus_count_contribution AS c';
		$sql .= ' LEFT JOIN '.MAIN_DB_PREFIX.'inventorydet AS id ON id.fk_inventory = '.((int) $target->id).' AND id.fk_warehouse = '.$targetWarehouseId;
		$sql .= ' AND id.fk_product = c.fk_product AND COALESCE(id.batch, \'\') = COALESCE(c.batch, \'\')';
		$sql .= ' LEFT JOIN '.MAIN_DB_PREFIX.'product AS p ON p.rowid = c.fk_product';
		$sql .= ' WHERE c.entity = '.$entity.' AND c.fk_session = '.((int) $sourceSession->rowid).' AND id.rowid IS NULL';
		$sql .= ' GROUP BY c.fk_product, COALESCE(c.batch, \'\'), p.ref ORDER BY MIN(c.rowid) ASC'.$db->plimit(20, 0);
		$resql = $db->query($sql);
		if (!$resql) throw new Exception('InventoryPlusCollaborativeDatabaseError');
		while ($missingLine = $db->fetch_object($resql)) {
			$missing[] = (string) $missingLine->ref.((string) $missingLine->batch !== '' ? ' / '.(string) $missingLine->batch : '');
		}
		if (!empty($missing)) return inventaireplusRollbackMigration($db, 'InventoryPlusWarehouseMigrationMissingLines', array('details' => implode(', ', array_slice(array_values($missing), 0, 20))));

		$now = dol_now();
		$sql = 'INSERT INTO '.MAIN_DB_PREFIX.'inventaireplus_count_session (entity, fk_inventory, status, datec, fk_user_author) VALUES (';
		$sql .= $entity.', '.((int) $target->id).", 0, '".$db->idate($now)."', ".((int) $user->id).')';
		if (!$db->query($sql)) throw new Exception('InventoryPlusCollaborativeDatabaseError');
		$targetSessionId = (int) $db->last_insert_id(MAIN_DB_PREFIX.'inventaireplus_count_session');

		$sql = 'INSERT INTO '.MAIN_DB_PREFIX.'inventaireplus_warehouse_migration';
		$sql .= ' (entity, fk_inventory_source, fk_inventory_target, fk_session_source, fk_session_target, fk_warehouse_source, fk_warehouse_target, contribution_count, datec, fk_user_author) VALUES (';
		$sql .= $entity.', '.$inventoryId.', '.((int) $target->id).', '.((int) $sourceSession->rowid).', '.$targetSessionId.', '.((int) $source->fk_warehouse).', '.$targetWarehouseId.', '.$contributionCount.", '".$db->idate($now)."', ".((int) $user->id).')';
		if (!$db->query($sql)) throw new Exception('InventoryPlusCollaborativeDatabaseError');
		$migrationId = (int) $db->last_insert_id(MAIN_DB_PREFIX.'inventaireplus_warehouse_migration');

		$sql = 'INSERT INTO '.MAIN_DB_PREFIX.'inventaireplus_count_contribution';
		$sql .= ' (entity, fk_session, fk_inventory, fk_inventorydet, fk_warehouse, fk_product, batch, zone, qty, scan_key, active, datec, fk_user_author, date_void, fk_user_void)';
		$sql .= ' SELECT '.$entity.', '.$targetSessionId.', '.((int) $target->id).', id.rowid, '.$targetWarehouseId.', c.fk_product, c.batch, c.zone, c.qty, c.scan_key, c.active, c.datec, c.fk_user_author, c.date_void, c.fk_user_void';
		$sql .= ' FROM '.MAIN_DB_PREFIX.'inventaireplus_count_contribution AS c';
		$sql .= ' INNER JOIN '.MAIN_DB_PREFIX.'inventorydet AS id ON id.fk_inventory = '.((int) $target->id).' AND id.fk_warehouse = '.$targetWarehouseId;
		$sql .= ' AND id.fk_product = c.fk_product AND COALESCE(id.batch, \'\') = COALESCE(c.batch, \'\')';
		$sql .= ' WHERE c.entity = '.$entity.' AND c.fk_session = '.((int) $sourceSession->rowid).' ORDER BY c.rowid ASC';
		$resinsert = $db->query($sql);
		if (!$resinsert || $db->affected_rows($resinsert) !== $contributionCount) throw new Exception('InventoryPlusWarehouseMigrationConcurrentUpdate');

		$sql = 'INSERT INTO '.MAIN_DB_PREFIX.'inventaireplus_warehouse_migration_line (entity, fk_migration, fk_contribution_source, fk_contribution_target)';
		$sql .= ' SELECT '.$entity.', '.$migrationId.', source.rowid, target.rowid';
		$sql .= ' FROM '.MAIN_DB_PREFIX.'inventaireplus_count_contribution AS source';
		$sql .= ' INNER JOIN '.MAIN_DB_PREFIX.'inventaireplus_count_contribution AS target ON target.fk_session = '.$targetSessionId.' AND target.scan_key = source.scan_key';
		$sql .= ' WHERE source.fk_session = '.((int) $sourceSession->rowid).' ORDER BY source.rowid ASC';
		$resinsert = $db->query($sql);
		if (!$resinsert || $db->affected_rows($resinsert) !== $contributionCount) throw new Exception('InventoryPlusWarehouseMigrationConcurrentUpdate');

		if (!$db->query('UPDATE '.MAIN_DB_PREFIX.'inventaireplus_count_control SET status = 2 WHERE fk_session = '.((int) $sourceSession->rowid).' AND status <> 2')) throw new Exception('InventoryPlusCollaborativeDatabaseError');
		$sql = 'UPDATE '.MAIN_DB_PREFIX.'inventaireplus_count_verification_report SET status = 2 WHERE status <> 2 AND fk_control IN (';
		$sql .= 'SELECT rowid FROM '.MAIN_DB_PREFIX.'inventaireplus_count_control WHERE fk_session = '.((int) $sourceSession->rowid).')';
		if (!$db->query($sql)) throw new Exception('InventoryPlusCollaborativeDatabaseError');
		$sql = 'UPDATE '.MAIN_DB_PREFIX.'inventaireplus_count_session SET status = 3, date_close = \''.$db->idate($now).'\', fk_user_close = '.((int) $user->id).' WHERE rowid = '.((int) $sourceSession->rowid).' AND status = 0';
		$resupdate = $db->query($sql);
		if (!$resupdate || $db->affected_rows($resupdate) !== 1) throw new Exception('InventoryPlusWarehouseMigrationConcurrentUpdate');
		if ($sourceObject->setCanceled($user) <= 0) throw new Exception('InventoryPlusWarehouseMigrationCancelFailed');

		$db->commit();
		return array('ok' => true, 'target_inventory_id' => (int) $target->id, 'target_ref' => $targetRef, 'contributions' => $contributionCount);
	} catch (Throwable $e) {
		$db->rollback();
		$error = $e->getMessage();
		if (strpos($error, 'InventoryPlus') !== 0) $error = 'InventoryPlusCollaborativeDatabaseError';
		return array('ok' => false, 'error' => $error);
	}
}

/**
 * Roll back a warehouse migration and return a structured error.
 *
 * @param DoliDB $db Database handler
 * @param string $error Translation key
 * @param array<string,mixed> $extra Extra result values
 * @return array<string,mixed>
 */
function inventaireplusRollbackMigration($db, $error, array $extra = array())
{
	$db->rollback();
	return array_merge(array('ok' => false, 'error' => $error), $extra);
}

/**
 * Return whether an inventory has an open collaborative campaign.
 *
 * @param DoliDB $db Database handler
 * @param int $inventoryId Inventory id
 * @return bool
 */
function inventaireplusHasOpenCollaborativeCount($db, $inventoryId)
{
	$sql = 'SELECT rowid FROM '.MAIN_DB_PREFIX.'inventaireplus_count_session';
	$sql .= ' WHERE entity = '.((int) getEntity('inventory'));
	$sql .= ' AND fk_inventory = '.((int) $inventoryId).' AND status = 0';
	$resql = $db->query($sql);
	return ($resql && $db->num_rows($resql) > 0);
}

/**
 * Atomically reserve an inventory for the native close action.
 *
 * A contribution locks the same inventory row before opening/writing a campaign,
 * so either the contribution wins and closing is refused, or closing wins and
 * subsequent contributions are refused.
 *
 * @param DoliDB $db Database handler
 * @param int $inventoryId Inventory id
 * @param User $user Current user
 * @return bool False when an open count campaign prevents closing
 */
function inventaireplusReserveInventoryForClosing($db, $inventoryId, $user)
{
	$entity = (int) getEntity('inventory');
	$db->begin();
	$resql = $db->query('SELECT rowid, status FROM '.MAIN_DB_PREFIX.'inventory WHERE rowid = '.((int) $inventoryId).' AND entity = '.$entity.' FOR UPDATE');
	$inventory = ($resql ? $db->fetch_object($resql) : null);
	if (!$inventory || (int) $inventory->status !== Inventory::STATUS_VALIDATED) {
		$db->rollback();
		return false;
	}
	$session = inventaireplusFetchCountSession($db, $inventoryId);
	if ($session && (int) $session->status === 0) {
		$db->rollback();
		return false;
	}
	if ($session) {
		$resql = $db->query('UPDATE '.MAIN_DB_PREFIX.'inventaireplus_count_session SET status = 2 WHERE rowid = '.((int) $session->rowid).' AND status <> 0');
	} else {
		$sql = 'INSERT INTO '.MAIN_DB_PREFIX.'inventaireplus_count_session (entity, fk_inventory, status, datec, fk_user_author) VALUES (';
		$sql .= $entity.', '.((int) $inventoryId).', 2, \''.$db->idate(dol_now()).'\', '.((int) $user->id).')';
		$resql = $db->query($sql);
	}
	if (!$resql) {
		$db->rollback();
		return false;
	}
	$db->commit();
	return true;
}

/**
 * Fetch the collaborative campaign for an inventory, without creating it.
 *
 * @param DoliDB $db Database handler
 * @param int $inventoryId Inventory id
 * @return object|null
 */
function inventaireplusFetchCountSession($db, $inventoryId)
{
	$sql = 'SELECT rowid, fk_inventory, status, datec, date_close, fk_user_author, fk_user_close';
	$sql .= ' FROM '.MAIN_DB_PREFIX.'inventaireplus_count_session';
	$sql .= ' WHERE entity = '.((int) getEntity('inventory')).' AND fk_inventory = '.((int) $inventoryId);
	$resql = $db->query($sql);
	return ($resql ? $db->fetch_object($resql) : null);
}

/**
 * Fetch or create the single collaborative campaign for an inventory.
 *
 * @param DoliDB $db Database handler
 * @param int $inventoryId Inventory id
 * @param User $user Current user
 * @return object|null
 */
function inventaireplusGetOrCreateCountSession($db, $inventoryId, $user)
{
	$entity = (int) getEntity('inventory');
	$session = inventaireplusFetchCountSession($db, $inventoryId);
	if ($session) {
		return $session;
	}

	$sql = 'INSERT INTO '.MAIN_DB_PREFIX.'inventaireplus_count_session';
	$sql .= ' (entity, fk_inventory, status, datec, fk_user_author) VALUES (';
	$sql .= $entity.', '.((int) $inventoryId).', 0, \''.$db->idate(dol_now()).'\', '.((int) $user->id).')';
	if (!$db->query($sql)) {
		// A concurrent first access may have created the unique session.
		$resql = $db->query('SELECT rowid, fk_inventory, status, datec, date_close, fk_user_author, fk_user_close FROM '.MAIN_DB_PREFIX.'inventaireplus_count_session WHERE entity = '.$entity.' AND fk_inventory = '.((int) $inventoryId));
		return ($resql ? $db->fetch_object($resql) : null);
	}

	$resql = $db->query('SELECT rowid, fk_inventory, status, datec, date_close, fk_user_author, fk_user_close FROM '.MAIN_DB_PREFIX.'inventaireplus_count_session WHERE rowid = '.((int) $db->last_insert_id(MAIN_DB_PREFIX.'inventaireplus_count_session')));
	return ($resql ? $db->fetch_object($resql) : null);
}

/**
 * Resolve exactly one native inventory line from a scanned product token.
 *
 * @param DoliDB $db Database handler
 * @param int $inventoryId Inventory id
 * @param string $token Product id, ref or barcode
 * @param string $batch Batch/serial, when relevant
 * @return array<string,mixed>
 */
function inventaireplusResolveScannedInventoryLine($db, $inventoryId, $token, $batch)
{
	$token = trim($token);
	$batch = trim($batch);
	if ($token === '') {
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeProductRequired');
	}

	$matches = array();
	$sql = 'SELECT id.rowid, id.fk_inventory, id.fk_warehouse, id.fk_product, id.batch, p.ref, p.label, p.barcode';
	$sql .= ' FROM '.MAIN_DB_PREFIX.'inventorydet AS id';
	$sql .= ' INNER JOIN '.MAIN_DB_PREFIX.'product AS p ON p.rowid = id.fk_product';
	$sql .= ' INNER JOIN '.MAIN_DB_PREFIX.'inventory AS i ON i.rowid = id.fk_inventory';
	$sql .= ' WHERE id.fk_inventory = '.((int) $inventoryId);
	$sql .= ' AND i.entity = '.((int) getEntity('inventory'));
	$sql .= ' AND (';
	if (preg_match('/^[0-9]+$/', $token)) {
		$sql .= 'p.rowid = '.((int) $token).' OR ';
	}
	$sql .= 'p.ref = \''.$db->escape($token).'\' OR p.barcode = \''.$db->escape($token).'\')';
	if ($batch !== '') {
		$sql .= ' AND id.batch = \''.$db->escape($batch).'\'';
	}
	$sql .= ' ORDER BY '.(preg_match('/^[0-9]+$/', $token) ? 'CASE WHEN p.rowid = '.((int) $token).' THEN 0 ELSE 1 END, ' : '').'id.rowid ASC';
	$resql = $db->query($sql);
	if (!$resql) {
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeDatabaseError');
	}
	while ($obj = $db->fetch_object($resql)) {
		$matches[] = $obj;
	}
	$db->free($resql);
	if (preg_match('/^[0-9]+$/', $token) && !empty($matches) && (int) $matches[0]->fk_product === (int) $token) {
		$matches = array_values(array_filter($matches, function ($line) use ($token) {
			return (int) $line->fk_product === (int) $token;
		}));
	}
	if (empty($matches)) {
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeProductNotInInventory');
	}
	if (count($matches) > 1 || ($batch === '' && (string) $matches[0]->batch !== '')) {
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeBatchRequired');
	}
	return array('ok' => true, 'line' => $matches[0]);
}

/**
 * Add one idempotent contribution while holding the campaign lock.
 *
 * @param DoliDB $db Database handler
 * @param User $user Current user
 * @param int $inventoryId Inventory id
 * @param string $token Product token
 * @param string $batch Batch/serial
 * @param string $zone Physical zone
 * @param float $qty Positive counted quantity
 * @param string $scanKey Browser-generated idempotency key
 * @return array<string,mixed>
 */
function inventaireplusAddCountContribution($db, $user, $inventoryId, $token, $batch, $zone, $qty, $scanKey)
{
	$zone = trim($zone);
	$scanKey = preg_replace('/[^a-zA-Z0-9_-]/', '', $scanKey);
	if ($zone === '') return array('ok' => false, 'error' => 'InventoryPlusCollaborativeZoneRequired');
	if (strlen($zone) > 128 || strlen($batch) > 128 || strlen($token) > 255) return array('ok' => false, 'error' => 'ErrorBadParameters');
	if (!is_finite($qty) || $qty <= 0 || $qty > 1000000000000) return array('ok' => false, 'error' => 'InventoryPlusCollaborativePositiveQtyRequired');
	if ($scanKey === '' || strlen($scanKey) > 64) return array('ok' => false, 'error' => 'InventoryPlusCollaborativeInvalidScanKey');

	// Resolve migration availability before opening the stock transaction.
	inventaireplusControlStorageAvailable($db);
	$db->begin();
	$resql = $db->query('SELECT rowid, status FROM '.MAIN_DB_PREFIX.'inventory WHERE rowid = '.((int) $inventoryId).' AND entity = '.((int) getEntity('inventory')).' FOR UPDATE');
	$inventory = ($resql ? $db->fetch_object($resql) : null);
	if (!$inventory || (int) $inventory->status !== Inventory::STATUS_VALIDATED) {
		$db->rollback();
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeInventoryNotOpen');
	}

	$session = inventaireplusGetOrCreateCountSession($db, $inventoryId, $user);
	if (!$session) {
		$db->rollback();
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeDatabaseError');
	}
	$resql = $db->query('SELECT rowid, status FROM '.MAIN_DB_PREFIX.'inventaireplus_count_session WHERE rowid = '.((int) $session->rowid).' FOR UPDATE');
	$session = ($resql ? $db->fetch_object($resql) : null);
	if (!$session || (int) $session->status !== 0) {
		$db->rollback();
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeCampaignClosed');
	}

	$resql = $db->query('SELECT rowid, fk_user_author FROM '.MAIN_DB_PREFIX.'inventaireplus_count_contribution WHERE fk_session = '.((int) $session->rowid).' AND scan_key = \''.$db->escape($scanKey).'\'');
	if ($resql && ($duplicate = $db->fetch_object($resql))) {
		if ((int) $duplicate->fk_user_author === (int) $user->id) {
			$db->commit();
			return array('ok' => true, 'duplicate' => true);
		}
		$db->rollback();
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeInvalidScanKey');
	}

	$resolved = inventaireplusResolveScannedInventoryLine($db, $inventoryId, $token, $batch);
	if (empty($resolved['ok'])) {
		$db->rollback();
		return $resolved;
	}
	$line = $resolved['line'];
	$sql = 'INSERT INTO '.MAIN_DB_PREFIX.'inventaireplus_count_contribution';
	$sql .= ' (entity, fk_session, fk_inventory, fk_inventorydet, fk_warehouse, fk_product, batch, zone, qty, scan_key, active, datec, fk_user_author) VALUES (';
	$sql .= ((int) getEntity('inventory')).', '.((int) $session->rowid).', '.((int) $inventoryId).', '.((int) $line->rowid).', '.((int) $line->fk_warehouse).', '.((int) $line->fk_product).', ';
	$sql .= ($line->batch === null ? 'NULL' : '\''.$db->escape($line->batch).'\'').', \''.$db->escape($zone).'\', '.((float) $qty).', \''.$db->escape($scanKey).'\', 1, \''.$db->idate(dol_now()).'\', '.((int) $user->id).')';
	if (!$db->query($sql)) {
		$db->rollback();
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeDatabaseError');
	}
	if (!inventaireplusInvalidateControlReports($db, (int) $session->rowid)) {
		$db->rollback();
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeDatabaseError');
	}
	$db->commit();
	return array('ok' => true, 'line' => $line);
}

/**
 * Void one contribution without destroying its audit trail.
 *
 * @param DoliDB $db Database handler
 * @param User $user Current user
 * @param int $inventoryId Inventory id
 * @param int $contributionId Contribution id
 * @param bool $canManage Whether the user may void another user's entry
 * @return bool
 */
function inventaireplusVoidCountContribution($db, $user, $inventoryId, $contributionId, $canManage)
{
	// Resolve migration availability before opening the stock transaction.
	inventaireplusControlStorageAvailable($db);
	$db->begin();
	$resql = $db->query('SELECT rowid, status FROM '.MAIN_DB_PREFIX.'inventory WHERE rowid = '.((int) $inventoryId).' AND entity = '.((int) getEntity('inventory')).' FOR UPDATE');
	$inventory = ($resql ? $db->fetch_object($resql) : null);
	if (!$inventory || (int) $inventory->status !== Inventory::STATUS_VALIDATED) {
		$db->rollback();
		return false;
	}
	$resql = $db->query('SELECT rowid, status FROM '.MAIN_DB_PREFIX.'inventaireplus_count_session WHERE entity = '.((int) getEntity('inventory')).' AND fk_inventory = '.((int) $inventoryId).' FOR UPDATE');
	$session = ($resql ? $db->fetch_object($resql) : null);
	if (!$session || (int) $session->status !== 0) {
		$db->rollback();
		return false;
	}
	$sql = 'SELECT rowid, fk_session, fk_user_author, active FROM '.MAIN_DB_PREFIX.'inventaireplus_count_contribution';
	$sql .= ' WHERE rowid = '.((int) $contributionId).' AND fk_inventory = '.((int) $inventoryId).' AND fk_session = '.((int) $session->rowid).' FOR UPDATE';
	$resql = $db->query($sql);
	$row = ($resql ? $db->fetch_object($resql) : null);
	if (!$row || !(int) $row->active || (!$canManage && (int) $row->fk_user_author !== (int) $user->id)) {
		$db->rollback();
		return false;
	}
	$sql = 'UPDATE '.MAIN_DB_PREFIX.'inventaireplus_count_contribution SET active = 0, date_void = \''.$db->idate(dol_now()).'\', fk_user_void = '.((int) $user->id).' WHERE rowid = '.((int) $contributionId).' AND active = 1';
	if (!$db->query($sql)) {
		$db->rollback();
		return false;
	}
	if (!inventaireplusInvalidateControlReports($db, (int) $row->fk_session)) {
		$db->rollback();
		return false;
	}
	$db->commit();
	return true;
}

/**
 * Atomically close a campaign and copy contribution totals to native qty_view.
 *
 * @param DoliDB $db Database handler
 * @param User $user Current user
 * @param int $inventoryId Inventory id
 * @return array<string,mixed>
 */
function inventaireplusConsolidateCollaborativeCount($db, $user, $inventoryId)
{
	if (empty($user->admin) && !inventaireplusControlStorageAvailable($db)) {
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeControlStorageMissing');
	}
	$db->begin();
	$resql = $db->query('SELECT rowid, status FROM '.MAIN_DB_PREFIX.'inventory WHERE rowid = '.((int) $inventoryId).' AND entity = '.((int) getEntity('inventory')).' FOR UPDATE');
	$inventory = ($resql ? $db->fetch_object($resql) : null);
	if (!$inventory || (int) $inventory->status !== Inventory::STATUS_VALIDATED) {
		$db->rollback();
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeInventoryNotOpen');
	}
	$resql = $db->query('SELECT rowid, status FROM '.MAIN_DB_PREFIX.'inventaireplus_count_session WHERE entity = '.((int) getEntity('inventory')).' AND fk_inventory = '.((int) $inventoryId).' FOR UPDATE');
	$session = ($resql ? $db->fetch_object($resql) : null);
	if (!$session || (int) $session->status !== 0) {
		$db->rollback();
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeCampaignClosed');
	}
	$verifiedTotals = null;
	if (empty($user->admin)) {
		$controlCheck = inventaireplusCheckApprovedControl($db, $inventoryId, (int) $session->rowid);
		if (empty($controlCheck['ok'])) {
			$db->rollback();
			return $controlCheck;
		}
		$verificationCheck = inventaireplusGetVerificationTotals($db, $inventoryId, (int) $controlCheck['report']->rowid);
		if (empty($verificationCheck['ok'])) {
			$db->rollback();
			return $verificationCheck;
		}
		$verifiedTotals = $verificationCheck['totals'];
	} elseif (inventaireplusVerificationStorageAvailable($db)) {
		$sql = 'SELECT rowid FROM '.MAIN_DB_PREFIX.'inventaireplus_count_control WHERE fk_session = '.((int) $session->rowid).' AND status IN (0, 1) ORDER BY sequence DESC'.$db->plimit(1, 0);
		$resql = $db->query($sql);
		$currentControl = ($resql ? $db->fetch_object($resql) : null);
		if ($currentControl) {
			$verificationCheck = inventaireplusGetVerificationTotals($db, $inventoryId, (int) $currentControl->rowid);
			if (!empty($verificationCheck['ok'])) $verifiedTotals = $verificationCheck['totals'];
		}
	}

	$totals = array();
	if (is_array($verifiedTotals)) {
		$totals = $verifiedTotals;
	} else {
		$sql = 'SELECT c.fk_inventorydet, SUM(c.qty) AS counted_qty FROM '.MAIN_DB_PREFIX.'inventaireplus_count_contribution AS c';
		$sql .= ' INNER JOIN '.MAIN_DB_PREFIX.'inventorydet AS id ON id.rowid = c.fk_inventorydet AND id.fk_inventory = c.fk_inventory';
		$sql .= ' WHERE c.fk_session = '.((int) $session->rowid).' AND c.active = 1 GROUP BY c.fk_inventorydet';
		$resql = $db->query($sql);
		if (!$resql) {
			$db->rollback();
			return array('ok' => false, 'error' => 'InventoryPlusCollaborativeDatabaseError');
		}
		while ($obj = $db->fetch_object($resql)) $totals[(int) $obj->fk_inventorydet] = (float) $obj->counted_qty;
	}
	foreach ($totals as $lineId => $qty) {
		$sql = 'UPDATE '.MAIN_DB_PREFIX.'inventorydet SET qty_view = '.((float) $qty).' WHERE rowid = '.((int) $lineId).' AND fk_inventory = '.((int) $inventoryId);
		$resql = $db->query($sql);
		if (!$resql) {
			$db->rollback();
			return array('ok' => false, 'error' => 'InventoryPlusCollaborativeDatabaseError');
		}
	}
	$sql = 'UPDATE '.MAIN_DB_PREFIX.'inventaireplus_count_session SET status = 1, date_close = \''.$db->idate(dol_now()).'\', fk_user_close = '.((int) $user->id).' WHERE rowid = '.((int) $session->rowid).' AND status = 0';
	if (!$db->query($sql)) {
		$db->rollback();
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeDatabaseError');
	}
	$db->commit();
	return array('ok' => true, 'lines' => count($totals));
}

/**
 * Validate the latest second-count document and aggregate its immutable values.
 * Must be called from the consolidation transaction after inventory/session locks.
 *
 * @param DoliDB $db Database handler
 * @param int $inventoryId Inventory id
 * @param int $controlId First control report id
 * @return array<string,mixed>
 */
function inventaireplusGetVerificationTotals($db, $inventoryId, $controlId)
{
	if (!inventaireplusVerificationStorageAvailable($db)) return array('ok' => false, 'error' => 'InventoryPlusCollaborativeVerificationStorageMissing');
	$sql = 'SELECT c.fk_session, c.content_hash FROM '.MAIN_DB_PREFIX.'inventaireplus_count_control AS c';
	$sql .= ' INNER JOIN '.MAIN_DB_PREFIX.'inventaireplus_count_session AS s ON s.rowid = c.fk_session';
	$sql .= ' INNER JOIN '.MAIN_DB_PREFIX.'inventory AS i ON i.rowid = s.fk_inventory';
	$sql .= ' WHERE c.rowid = '.((int) $controlId).' AND i.rowid = '.((int) $inventoryId).' AND c.entity = '.((int) getEntity('inventory')).' FOR UPDATE';
	$resql = $db->query($sql);
	$control = ($resql ? $db->fetch_object($resql) : null);
	$currentControlDataset = ($control ? inventaireplusBuildControlDataset($db, $inventoryId, (int) $control->fk_session) : null);
	if (!$control || !$currentControlDataset || (string) $control->content_hash !== (string) $currentControlDataset['content_hash']) {
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeControlObsolete');
	}
	$sql = 'SELECT rowid FROM '.MAIN_DB_PREFIX.'inventaireplus_count_verification_report';
	$sql .= ' WHERE fk_control = '.((int) $controlId).' AND status = 0 ORDER BY sequence DESC'.$db->plimit(1, 0);
	$resql = $db->query($sql);
	$latest = ($resql ? $db->fetch_object($resql) : null);
	if (!$latest) return array('ok' => false, 'error' => 'InventoryPlusCollaborativeVerificationRequired');

	$resql = $db->query('SELECT rowid FROM '.MAIN_DB_PREFIX.'inventaireplus_count_verification WHERE fk_control = '.((int) $controlId).' ORDER BY rowid FOR UPDATE');
	if (!$resql) return array('ok' => false, 'error' => 'InventoryPlusCollaborativeDatabaseError');
	while ($db->fetch_object($resql)) {
		// Reading all locked rows prevents a concurrent page save during consolidation.
	}
	$resql = $db->query('SELECT * FROM '.MAIN_DB_PREFIX.'inventaireplus_count_verification_report WHERE rowid = '.((int) $latest->rowid).' AND status = 0 FOR UPDATE');
	$report = ($resql ? $db->fetch_object($resql) : null);
	$dataset = ($report ? inventaireplusBuildVerificationDataset($db, $inventoryId, $controlId) : null);
	if (!$report || !$dataset || empty($dataset['complete']) || (int) $report->line_count !== (int) $dataset['line_count'] || (string) $report->content_hash !== (string) $dataset['content_hash']) {
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeVerificationRequired');
	}
	$totals = array();
	$resql = $db->query('SELECT fk_inventorydet, SUM(qty_verified) AS counted_qty FROM '.MAIN_DB_PREFIX.'inventaireplus_count_verification WHERE fk_control = '.((int) $controlId).' GROUP BY fk_inventorydet');
	if (!$resql) return array('ok' => false, 'error' => 'InventoryPlusCollaborativeDatabaseError');
	while ($obj = $db->fetch_object($resql)) $totals[(int) $obj->fk_inventorydet] = (float) $obj->counted_qty;
	return array('ok' => true, 'totals' => $totals, 'report' => $report);
}

/**
 * Fetch totals by native line for display.
 *
 * @param DoliDB $db Database handler
 * @param int $sessionId Session id
 * @param int $limit Maximum rows, 0 for no limit
 * @param int $offset First row offset
 * @param array<string,mixed> $filters List filters
 * @return array<int,object>
 */
function inventaireplusFetchCollaborativeTotals($db, $sessionId, $limit = 0, $offset = 0, $filters = array())
{
	$rows = array();
	$sql = 'SELECT c.fk_inventorydet, c.fk_product, c.batch, p.ref, p.label, id.qty_stock, SUM(c.qty) AS counted_qty, COUNT(c.rowid) AS contribution_count';
	$sql .= ' FROM '.MAIN_DB_PREFIX.'inventaireplus_count_contribution AS c';
	$sql .= ' LEFT JOIN '.MAIN_DB_PREFIX.'product AS p ON p.rowid = c.fk_product';
	$sql .= ' LEFT JOIN '.MAIN_DB_PREFIX.'inventorydet AS id ON id.rowid = c.fk_inventorydet';
	$sql .= ' WHERE c.fk_session = '.((int) $sessionId).' AND c.active = 1';
	$filterSql = inventaireplusBuildCollaborativeTotalsFilterSql($filters);
	$sql .= $filterSql['where'];
	$sql .= ' GROUP BY c.fk_inventorydet, c.fk_product, c.batch, p.ref, p.label, id.qty_stock';
	$sql .= $filterSql['having'];
	$sql .= ' ORDER BY p.ref ASC, c.batch ASC, c.fk_inventorydet ASC';
	if ($limit > 0) $sql .= $db->plimit(max(1, (int) $limit), max(0, (int) $offset));
	$resql = $db->query($sql);
	if ($resql) while ($obj = $db->fetch_object($resql)) $rows[] = $obj;
	return $rows;
}

/**
 * Count collaborative totals grouped by native inventory line.
 *
 * @param DoliDB $db Database handler
 * @param int $sessionId Session id
 * @param array<string,mixed> $filters List filters
 * @return int
 */
function inventaireplusCountCollaborativeTotals($db, $sessionId, $filters = array())
{
	$sql = 'SELECT COUNT(*) AS nb FROM (';
	$sql .= 'SELECT c.fk_inventorydet';
	$sql .= ' FROM '.MAIN_DB_PREFIX.'inventaireplus_count_contribution AS c';
	$sql .= ' LEFT JOIN '.MAIN_DB_PREFIX.'product AS p ON p.rowid = c.fk_product';
	$sql .= ' LEFT JOIN '.MAIN_DB_PREFIX.'inventorydet AS id ON id.rowid = c.fk_inventorydet';
	$sql .= ' WHERE c.fk_session = '.((int) $sessionId).' AND c.active = 1';
	$filterSql = inventaireplusBuildCollaborativeTotalsFilterSql($filters);
	$sql .= $filterSql['where'];
	$sql .= ' GROUP BY c.fk_inventorydet, c.fk_product, c.batch, p.ref, p.label, id.qty_stock';
	$sql .= $filterSql['having'];
	$sql .= ') AS filtered_totals';
	$resql = $db->query($sql);
	if (!$resql) return 0;
	$obj = $db->fetch_object($resql);
	return ($obj ? (int) $obj->nb : 0);
}

/**
 * Build WHERE and HAVING clauses shared by collaborative totals queries.
 *
 * @param array<string,mixed> $filters List filters
 * @return array{where:string,having:string}
 */
function inventaireplusBuildCollaborativeTotalsFilterSql($filters)
{
	$where = '';
	$having = '';
	if (!empty($filters['ref'])) $where .= natural_search('p.ref', $filters['ref']);
	if (!empty($filters['label'])) $where .= natural_search('p.label', $filters['label']);
	if (!empty($filters['batch'])) $where .= natural_search('c.batch', $filters['batch']);
	if ((string) ($filters['theoretical'] ?? '') !== '') $where .= natural_search('id.qty_stock', $filters['theoretical'], 1);
	if ((string) ($filters['scans'] ?? '') !== '') $having .= inventaireplusBuildNumericFilterSql('COUNT(c.rowid)', $filters['scans']);
	if ((string) ($filters['physical'] ?? '') !== '') $having .= inventaireplusBuildNumericFilterSql('SUM(c.qty)', $filters['physical']);
	if ((string) ($filters['delta'] ?? '') !== '') $having .= inventaireplusBuildNumericFilterSql('(SUM(c.qty) - id.qty_stock)', $filters['delta']);
	return array('where' => $where, 'having' => ($having !== '' ? ' HAVING 1 = 1'.$having : ''));
}

/**
 * Build a strict numeric SQL condition for an aggregate expression.
 *
 * @param string $expression Trusted SQL expression defined by the module
 * @param mixed $value User numeric criterion, optionally prefixed by a comparison operator
 * @return string
 */
function inventaireplusBuildNumericFilterSql($expression, $value)
{
	$value = preg_replace('/\s+/', '', trim((string) $value));
	if (!preg_match('/^(<=|>=|<>|!=|=|<|>)?(-?[0-9]+(?:[\.,][0-9]+)?)$/', $value, $matches)) return ' AND 1 = 2';
	$operator = !empty($matches[1]) ? $matches[1] : '=';
	$numericValue = price2num($matches[2]);
	if (!is_numeric($numericValue)) return ' AND 1 = 2';
	return ' AND '.$expression.' '.$operator.' '.((float) $numericValue);
}

/**
 * Count all contribution entries, including canceled entries kept for audit.
 *
 * @param DoliDB $db Database handler
 * @param int $sessionId Session id
 * @param array<string,mixed> $filters List filters
 * @return int
 */
function inventaireplusCountContributions($db, $sessionId, $filters = array())
{
	$sql = 'SELECT COUNT(c.rowid) AS nb';
	$sql .= ' FROM '.MAIN_DB_PREFIX.'inventaireplus_count_contribution AS c';
	$sql .= ' LEFT JOIN '.MAIN_DB_PREFIX.'product AS p ON p.rowid = c.fk_product';
	$sql .= ' LEFT JOIN '.MAIN_DB_PREFIX.'user AS u ON u.rowid = c.fk_user_author';
	$sql .= ' WHERE c.fk_session = '.((int) $sessionId);
	$sql .= inventaireplusBuildContributionsFilterSql($db, $filters);
	$resql = $db->query($sql);
	if (!$resql) return 0;
	$obj = $db->fetch_object($resql);
	return ($obj ? (int) $obj->nb : 0);
}

/**
 * Fetch contribution entries for audit and correction, newest first.
 *
 * @param DoliDB $db Database handler
 * @param int $sessionId Session id
 * @param int $limit Maximum rows, 0 for no limit
 * @param int $offset First row offset
 * @param array<string,mixed> $filters List filters
 * @return array<int,object>
 */
function inventaireplusFetchRecentContributions($db, $sessionId, $limit = 50, $offset = 0, $filters = array())
{
	$rows = array();
	$sql = 'SELECT c.rowid, c.fk_user_author, c.batch, c.zone, c.qty, c.active, c.datec, p.ref, p.label, u.login';
	$sql .= ' FROM '.MAIN_DB_PREFIX.'inventaireplus_count_contribution AS c';
	$sql .= ' LEFT JOIN '.MAIN_DB_PREFIX.'product AS p ON p.rowid = c.fk_product';
	$sql .= ' LEFT JOIN '.MAIN_DB_PREFIX.'user AS u ON u.rowid = c.fk_user_author';
	$sql .= ' WHERE c.fk_session = '.((int) $sessionId);
	$sql .= inventaireplusBuildContributionsFilterSql($db, $filters);
	$sql .= ' ORDER BY c.rowid DESC';
	if ($limit > 0) $sql .= $db->plimit(max(1, (int) $limit), max(0, (int) $offset));
	$resql = $db->query($sql);
	if ($resql) while ($obj = $db->fetch_object($resql)) $rows[] = $obj;
	return $rows;
}

/**
 * Build the WHERE clause shared by contribution count and fetch queries.
 *
 * @param DoliDB $db Database handler
 * @param array<string,mixed> $filters List filters
 * @return string
 */
function inventaireplusBuildContributionsFilterSql($db, $filters)
{
	$sql = '';
	if (!empty($filters['date_start'])) $sql .= " AND c.datec >= '".$db->idate((int) $filters['date_start'])."'";
	if (!empty($filters['date_end'])) $sql .= " AND c.datec <= '".$db->idate((int) $filters['date_end'])."'";
	if (!empty($filters['user'])) $sql .= natural_search(array('u.login', 'u.firstname', 'u.lastname'), $filters['user']);
	if (!empty($filters['zone'])) $sql .= natural_search('c.zone', $filters['zone']);
	if (!empty($filters['product'])) $sql .= natural_search(array('p.ref', 'p.label', 'p.barcode'), $filters['product']);
	if (!empty($filters['batch'])) $sql .= natural_search('c.batch', $filters['batch']);
	if ((string) ($filters['qty'] ?? '') !== '') $sql .= natural_search('c.qty', $filters['qty'], 1);
	return $sql;
}

/**
 * Fetch one contribution belonging to a collaborative session.
 *
 * @param DoliDB $db Database handler
 * @param int $sessionId Session id
 * @param int $contributionId Contribution id
 * @return object|null
 */
function inventaireplusFetchContribution($db, $sessionId, $contributionId)
{
	$sql = 'SELECT c.rowid, c.fk_user_author, c.batch, c.zone, c.qty, c.active, c.datec, p.ref, p.label, u.login';
	$sql .= ' FROM '.MAIN_DB_PREFIX.'inventaireplus_count_contribution AS c';
	$sql .= ' LEFT JOIN '.MAIN_DB_PREFIX.'product AS p ON p.rowid = c.fk_product';
	$sql .= ' LEFT JOIN '.MAIN_DB_PREFIX.'user AS u ON u.rowid = c.fk_user_author';
	$sql .= ' WHERE c.rowid = '.((int) $contributionId).' AND c.fk_session = '.((int) $sessionId);
	$resql = $db->query($sql);
	return ($resql ? $db->fetch_object($resql) : null);
}

/**
 * Build pagination controls using Dolibarr list styles with dedicated parameter names.
 *
 * Native print_barre_liste() always uses "page" and "limit", so it cannot render two
 * independent pagers on the same page.
 *
 * @param string $baseUrl Page URL
 * @param array<string,int|string> $parameters Parameters preserved in navigation links
 * @param string $pageParameter Page parameter name
 * @param string $limitParameter Limit parameter name
 * @param int $page Current zero-based page
 * @param int $limit Number of rows per page
 * @param int $total Total number of rows
 * @param int $maxLimit Maximum selectable page size, 0 for unlimited
 * @return string
 */
function inventaireplusBuildListPager($baseUrl, $parameters, $pageParameter, $limitParameter, $page, $limit, $total, $maxLimit = 0)
{
	global $conf, $langs;

	$page = max(0, (int) $page);
	$limit = max(1, (int) $limit);
	$total = max(0, (int) $total);
	$pageCount = max(1, (int) ceil($total / $limit));
	$pagesizechoices = getDolGlobalString('MAIN_PAGESIZE_CHOICES', '10:10,15:15,20:20,25:25,50:50,100:100,250:250,500:500,1000:1000,5000:5000');
	$choices = array();
	foreach (explode(',', $pagesizechoices) as $choice) {
		$parts = explode(':', $choice, 2);
		if (count($parts) === 2 && (int) $parts[0] > 0 && ($maxLimit <= 0 || (int) $parts[0] <= $maxLimit)) $choices[(int) $parts[0]] = $parts[1];
	}
	$choices[$limit] = (string) $limit;
	if ((int) $conf->liste_limit > 0 && ($maxLimit <= 0 || (int) $conf->liste_limit <= $maxLimit)) $choices[(int) $conf->liste_limit] = (string) $conf->liste_limit;
	ksort($choices, SORT_NUMERIC);

	$buildUrl = static function ($targetPage) use ($baseUrl, $parameters, $pageParameter, $limitParameter, $limit) {
		$params = $parameters;
		$params[$pageParameter] = max(0, (int) $targetPage);
		$params[$limitParameter] = $limit;
		return $baseUrl.'?'.http_build_query($params, '', '&');
	};

	$out = '<span class="nowraponall inline-block valignmiddle">';
	$out .= '<select name="'.$limitParameter.'" class="flat nopadding maxwidth75 center" title="'.dol_escape_htmltag($langs->trans('MaxNbOfRecordPerPage')).'" onchange="this.form.submit()">';
	foreach ($choices as $value => $label) {
		$out .= '<option value="'.$value.'"'.($value === $limit ? ' selected="selected"' : '').'>'.dol_escape_htmltag($label).'</option>';
	}
	$out .= '</select>';
	if ($page > 0) {
		$out .= ' <a class="paginationprevious reposition" href="'.dol_escape_htmltag($buildUrl($page - 1)).'"><i class="fa fa-chevron-left" title="'.dol_escape_htmltag($langs->trans('Previous')).'"></i></a>';
	}
	$out .= ' <span class="pagination">'.($page + 1).' / '.$pageCount.'</span>';
	if ($page + 1 < $pageCount) {
		$out .= ' <a class="paginationnext reposition" href="'.dol_escape_htmltag($buildUrl($page + 1)).'"><i class="fa fa-chevron-right" title="'.dol_escape_htmltag($langs->trans('Next')).'"></i></a>';
	}
	$out .= '</span>';

	return $out;
}

/**
 * Check whether the control-sheet migration has been installed.
 *
 * @param DoliDB $db Database handler
 * @return bool
 */
function inventaireplusControlStorageAvailable($db)
{
	static $available = null;
	if ($available === null) {
		$resql = $db->DDLDescTable(MAIN_DB_PREFIX.'inventaireplus_count_control');
		$available = ($resql && $db->num_rows($resql) > 0);
	}
	return $available;
}

/**
 * Check whether verified-count storage is installed.
 *
 * @param DoliDB $db Database handler
 * @return bool
 */
function inventaireplusVerificationStorageAvailable($db)
{
	static $available = null;
	if ($available === null) {
		$lineTable = $db->DDLDescTable(MAIN_DB_PREFIX.'inventaireplus_count_verification');
		$reportTable = $db->DDLDescTable(MAIN_DB_PREFIX.'inventaireplus_count_verification_report');
		$available = ($lineTable && $db->num_rows($lineTable) > 0 && $reportTable && $db->num_rows($reportTable) > 0);
	}
	return $available;
}

/**
 * Insert verified-count snapshot lines from the dataset represented by a control PDF.
 * Caller must own the surrounding transaction.
 *
 * @param DoliDB $db Database handler
 * @param User $user Current user
 * @param object $control Control report
 * @param array<string,mixed> $dataset Control dataset
 * @return bool
 */
function inventaireplusInsertVerificationLines($db, $user, $control, $dataset)
{
	$lineOrder = 0;
	foreach ($dataset['lines'] as $line) {
		$lineOrder++;
		$sql = 'INSERT INTO '.MAIN_DB_PREFIX.'inventaireplus_count_verification';
		$sql .= ' (entity, fk_control, fk_session, fk_contribution, fk_inventorydet, fk_warehouse, fk_product, batch, zone, qty_first, qty_verified, line_order, version, datec, fk_user_author) VALUES (';
		$sql .= ((int) getEntity('inventory')).', '.((int) $control->rowid).', '.((int) $control->fk_session).', '.((int) $line['rowid']).', '.((int) $line['fk_inventorydet']).', ';
		$sql .= ((int) $line['fk_warehouse']).', '.((int) $line['fk_product']).', '.($line['batch'] === '' ? 'NULL' : '\''.$db->escape($line['batch']).'\'').', ';
		$sql .= '\''.$db->escape($line['zone']).'\', '.((float) $line['qty']).', NULL, '.$lineOrder.', 0, \''.$db->idate(dol_now()).'\', '.((int) $user->id).')';
		if (!$db->query($sql)) return false;
	}
	return true;
}

/**
 * Create missing verified-count snapshot lines for a current control report.
 *
 * @param DoliDB $db Database handler
 * @param User $user Current user
 * @param int $inventoryId Inventory id
 * @param int $controlId Control report id
 * @return array<string,mixed>
 */
function inventaireplusEnsureVerificationLines($db, $user, $inventoryId, $controlId)
{
	if (!inventaireplusVerificationStorageAvailable($db)) return array('ok' => false, 'error' => 'InventoryPlusCollaborativeVerificationStorageMissing');
	$db->begin();
	$sql = 'SELECT c.* FROM '.MAIN_DB_PREFIX.'inventaireplus_count_control AS c';
	$sql .= ' INNER JOIN '.MAIN_DB_PREFIX.'inventaireplus_count_session AS s ON s.rowid = c.fk_session';
	$sql .= ' WHERE c.rowid = '.((int) $controlId).' AND c.entity = '.((int) getEntity('inventory')).' AND s.fk_inventory = '.((int) $inventoryId).' FOR UPDATE';
	$resql = $db->query($sql);
	$control = ($resql ? $db->fetch_object($resql) : null);
	if (!$control || (int) $control->status === 2) {
		$db->rollback();
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeControlObsolete');
	}
	$dataset = inventaireplusBuildControlDataset($db, $inventoryId, (int) $control->fk_session);
	if (!$dataset || $dataset['content_hash'] !== (string) $control->content_hash || (int) $dataset['contribution_count'] !== (int) $control->contribution_count) {
		$db->query('UPDATE '.MAIN_DB_PREFIX.'inventaireplus_count_control SET status = 2 WHERE rowid = '.((int) $control->rowid));
		$db->commit();
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeControlObsolete');
	}
	$resql = $db->query('SELECT COUNT(rowid) AS nb FROM '.MAIN_DB_PREFIX.'inventaireplus_count_verification WHERE fk_control = '.((int) $control->rowid));
	$countRow = ($resql ? $db->fetch_object($resql) : null);
	$existing = ($countRow ? (int) $countRow->nb : -1);
	if ($existing === 0 && !inventaireplusInsertVerificationLines($db, $user, $control, $dataset)) {
		$db->rollback();
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeDatabaseError');
	}
	if ($existing > 0 && $existing !== (int) $control->contribution_count) {
		$db->rollback();
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeVerificationSnapshotInvalid');
	}
	$db->commit();
	return array('ok' => true, 'control' => $control, 'created' => ($existing === 0));
}

/**
 * Count verification lines for a control report.
 *
 * @param DoliDB $db Database handler
 * @param int $controlId Control report id
 * @param array<string,mixed> $filters List filters
 * @return int
 */
function inventaireplusCountVerificationLines($db, $controlId, $filters = array())
{
	$sql = 'SELECT COUNT(v.rowid) AS nb FROM '.MAIN_DB_PREFIX.'inventaireplus_count_verification AS v';
	$sql .= ' LEFT JOIN '.MAIN_DB_PREFIX.'product AS p ON p.rowid = v.fk_product';
	$sql .= ' LEFT JOIN '.MAIN_DB_PREFIX.'user AS u ON u.rowid = v.fk_user_modif';
	$sql .= ' WHERE v.fk_control = '.((int) $controlId);
	$sql .= inventaireplusBuildVerificationFilterSql($filters);
	$resql = $db->query($sql);
	$obj = ($resql ? $db->fetch_object($resql) : null);
	return ($obj ? (int) $obj->nb : 0);
}

/**
 * Fetch verification lines in the same order as the first-count PDF.
 *
 * @param DoliDB $db Database handler
 * @param int $controlId Control report id
 * @param int $limit Maximum rows
 * @param int $offset First row offset
 * @param array<string,mixed> $filters List filters
 * @return array<int,object>
 */
function inventaireplusFetchVerificationLines($db, $controlId, $limit = 0, $offset = 0, $filters = array())
{
	$rows = array();
	$sql = 'SELECT v.*, p.ref, p.label, u.login AS verifier_login, u.firstname AS verifier_firstname, u.lastname AS verifier_lastname';
	$sql .= ' FROM '.MAIN_DB_PREFIX.'inventaireplus_count_verification AS v';
	$sql .= ' LEFT JOIN '.MAIN_DB_PREFIX.'product AS p ON p.rowid = v.fk_product';
	$sql .= ' LEFT JOIN '.MAIN_DB_PREFIX.'user AS u ON u.rowid = v.fk_user_modif';
	$sql .= ' WHERE v.fk_control = '.((int) $controlId);
	$sql .= inventaireplusBuildVerificationFilterSql($filters);
	$sql .= ' ORDER BY v.line_order ASC, v.rowid ASC';
	if ($limit > 0) $sql .= $db->plimit(max(1, (int) $limit), max(0, (int) $offset));
	$resql = $db->query($sql);
	if ($resql) while ($obj = $db->fetch_object($resql)) $rows[] = $obj;
	return $rows;
}

/**
 * Build filters shared by verified-count list and count queries.
 *
 * @param array<string,mixed> $filters List filters
 * @return string
 */
function inventaireplusBuildVerificationFilterSql($filters)
{
	$sql = '';
	if ((string) ($filters['line_order'] ?? '') !== '') $sql .= inventaireplusBuildNumericFilterSql('v.line_order', $filters['line_order']);
	if (!empty($filters['zone'])) $sql .= natural_search('v.zone', $filters['zone']);
	if (!empty($filters['ref'])) $sql .= natural_search('p.ref', $filters['ref']);
	if (!empty($filters['label'])) $sql .= natural_search('p.label', $filters['label']);
	if (!empty($filters['batch'])) $sql .= natural_search('v.batch', $filters['batch']);
	if ((string) ($filters['qty_first'] ?? '') !== '') $sql .= inventaireplusBuildNumericFilterSql('v.qty_first', $filters['qty_first']);
	if ((string) ($filters['qty_verified'] ?? '') !== '') $sql .= inventaireplusBuildNumericFilterSql('v.qty_verified', $filters['qty_verified']);
	if ((string) ($filters['difference'] ?? '') !== '') $sql .= inventaireplusBuildNumericFilterSql('(v.qty_verified - v.qty_first)', $filters['difference']);
	if (!empty($filters['verifier'])) $sql .= natural_search(array('u.login', 'u.firstname', 'u.lastname'), $filters['verifier']);
	return $sql;
}

/**
 * Save one page of verified quantities atomically with optimistic concurrency checks.
 *
 * @param DoliDB $db Database handler
 * @param User $user Current user
 * @param int $inventoryId Inventory id
 * @param int $controlId Control report id
 * @param array<int,array{qty:string,version:int}> $updates Posted line updates
 * @return array<string,mixed>
 */
function inventaireplusSaveVerificationLines($db, $user, $inventoryId, $controlId, $updates)
{
	if (!inventaireplusVerificationStorageAvailable($db)) return array('ok' => false, 'error' => 'InventoryPlusCollaborativeVerificationStorageMissing');
	if (empty($updates)) return array('ok' => false, 'error' => 'InventoryPlusCollaborativeNoVerificationLine');
	$db->begin();
	$sql = 'SELECT c.*, s.status AS session_status FROM '.MAIN_DB_PREFIX.'inventaireplus_count_control AS c';
	$sql .= ' INNER JOIN '.MAIN_DB_PREFIX.'inventaireplus_count_session AS s ON s.rowid = c.fk_session';
	$sql .= ' INNER JOIN '.MAIN_DB_PREFIX.'inventory AS i ON i.rowid = s.fk_inventory';
	$sql .= ' WHERE c.rowid = '.((int) $controlId).' AND c.entity = '.((int) getEntity('inventory')).' AND i.rowid = '.((int) $inventoryId).' AND i.status = '.Inventory::STATUS_VALIDATED.' FOR UPDATE';
	$resql = $db->query($sql);
	$control = ($resql ? $db->fetch_object($resql) : null);
	if (!$control || (int) $control->status === 2 || (int) $control->session_status !== 0) {
		$db->rollback();
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeControlObsolete');
	}
	$dataset = inventaireplusBuildControlDataset($db, $inventoryId, (int) $control->fk_session);
	if (!$dataset || $dataset['content_hash'] !== (string) $control->content_hash) {
		$db->rollback();
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeControlObsolete');
	}
	foreach ($updates as $lineId => $update) {
		$resql = $db->query('SELECT rowid, version FROM '.MAIN_DB_PREFIX.'inventaireplus_count_verification WHERE rowid = '.((int) $lineId).' AND fk_control = '.((int) $controlId).' FOR UPDATE');
		$line = ($resql ? $db->fetch_object($resql) : null);
		if (!$line || (int) $line->version !== (int) $update['version']) {
			$db->rollback();
			return array('ok' => false, 'error' => 'InventoryPlusCollaborativeVerificationConcurrentUpdate');
		}
		$rawQty = trim((string) $update['qty']);
		$qtySql = 'NULL';
		$userModifSql = 'NULL';
		if ($rawQty !== '') {
			$qty = price2num($rawQty, 'MS');
			if (!is_numeric($qty) || (float) $qty < 0) {
				$db->rollback();
				return array('ok' => false, 'error' => 'InventoryPlusCollaborativeVerificationInvalidQty');
			}
			$qtySql = (string) ((float) $qty);
			$userModifSql = (string) ((int) $user->id);
		}
		$sql = 'UPDATE '.MAIN_DB_PREFIX.'inventaireplus_count_verification SET qty_verified = '.$qtySql.', version = version + 1, fk_user_modif = '.$userModifSql;
		$sql .= ' WHERE rowid = '.((int) $lineId).' AND fk_control = '.((int) $controlId).' AND version = '.((int) $update['version']);
		$resupdate = $db->query($sql);
		if (!$resupdate || $db->affected_rows($resupdate) !== 1) {
			$db->rollback();
			return array('ok' => false, 'error' => 'InventoryPlusCollaborativeVerificationConcurrentUpdate');
		}
	}
	if (!$db->query('UPDATE '.MAIN_DB_PREFIX.'inventaireplus_count_verification_report SET status = 2 WHERE fk_control = '.((int) $controlId).' AND status = 0')) {
		$db->rollback();
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeDatabaseError');
	}
	$db->commit();
	return array('ok' => true, 'lines' => count($updates));
}

/**
 * Build the immutable dataset for a verified second-count document.
 *
 * @param DoliDB $db Database handler
 * @param int $inventoryId Inventory id
 * @param int $controlId Control report id
 * @return array<string,mixed>|null
 */
function inventaireplusBuildVerificationDataset($db, $inventoryId, $controlId)
{
	$sql = 'SELECT c.rowid AS control_id, c.sequence AS control_sequence, c.content_hash AS control_hash, c.fk_session,';
	$sql .= ' i.rowid AS inventory_id, i.ref AS inventory_ref, i.title AS inventory_title, i.fk_warehouse, e.ref AS warehouse_ref';
	$sql .= ' FROM '.MAIN_DB_PREFIX.'inventaireplus_count_control AS c';
	$sql .= ' INNER JOIN '.MAIN_DB_PREFIX.'inventaireplus_count_session AS s ON s.rowid = c.fk_session';
	$sql .= ' INNER JOIN '.MAIN_DB_PREFIX.'inventory AS i ON i.rowid = s.fk_inventory';
	$sql .= ' LEFT JOIN '.MAIN_DB_PREFIX.'entrepot AS e ON e.rowid = i.fk_warehouse';
	$sql .= ' WHERE c.rowid = '.((int) $controlId).' AND i.rowid = '.((int) $inventoryId).' AND c.entity = '.((int) getEntity('inventory'));
	$resql = $db->query($sql);
	$context = ($resql ? $db->fetch_object($resql) : null);
	if (!$context) return null;

	$lines = array();
	$zones = array();
	$canonical = array();
	$complete = true;
	$sql = 'SELECT v.*, p.ref AS product_ref, p.barcode AS product_barcode, p.label AS product_label, c.datec AS contribution_date, uc.login AS contributor_login,';
	$sql .= ' uv.login AS verifier_login, uv.firstname AS verifier_firstname, uv.lastname AS verifier_lastname';
	$sql .= ' FROM '.MAIN_DB_PREFIX.'inventaireplus_count_verification AS v';
	$sql .= ' LEFT JOIN '.MAIN_DB_PREFIX.'product AS p ON p.rowid = v.fk_product';
	$sql .= ' LEFT JOIN '.MAIN_DB_PREFIX.'inventaireplus_count_contribution AS c ON c.rowid = v.fk_contribution';
	$sql .= ' LEFT JOIN '.MAIN_DB_PREFIX.'user AS uc ON uc.rowid = c.fk_user_author';
	$sql .= ' LEFT JOIN '.MAIN_DB_PREFIX.'user AS uv ON uv.rowid = v.fk_user_modif';
	$sql .= ' WHERE v.fk_control = '.((int) $controlId).' ORDER BY v.line_order ASC, v.rowid ASC';
	$resql = $db->query($sql);
	if (!$resql) return null;
	while ($obj = $db->fetch_object($resql)) {
		$verified = ($obj->qty_verified === null ? null : (float) price2num($obj->qty_verified, 'MS'));
		$line = array(
			'rowid' => (int) $obj->rowid,
			'fk_contribution' => (int) $obj->fk_contribution,
			'fk_inventorydet' => (int) $obj->fk_inventorydet,
			'fk_product' => (int) $obj->fk_product,
			'zone' => (string) $obj->zone,
			'batch' => (string) $obj->batch,
			'product_ref' => (string) $obj->product_ref,
			'product_barcode' => (string) $obj->product_barcode,
			'product_label' => (string) $obj->product_label,
			'qty_first' => (float) price2num($obj->qty_first, 'MS'),
			'qty_verified' => $verified,
			'difference' => ($verified === null ? null : $verified - (float) $obj->qty_first),
			'contribution_date' => (string) $obj->contribution_date,
			'contributor_login' => (string) $obj->contributor_login,
			'verifier_login' => (string) $obj->verifier_login,
			'verifier_name' => trim((string) $obj->verifier_firstname.' '.(string) $obj->verifier_lastname),
			'fk_user_modif' => (int) $obj->fk_user_modif,
			'line_order' => (int) $obj->line_order,
		);
		$lines[] = $line;
		if ($verified === null) $complete = false;
		$zoneKey = $line['zone'];
		if (!isset($zones[$zoneKey])) $zones[$zoneKey] = array('label' => $line['zone'], 'lines' => array(), 'total_first' => 0.0, 'total_verified' => 0.0);
		$zones[$zoneKey]['lines'][] = $line;
		$zones[$zoneKey]['total_first'] += $line['qty_first'];
		if ($verified !== null) $zones[$zoneKey]['total_verified'] += $verified;
		$canonical[] = array(
			'line' => $line['rowid'],
			'contribution' => $line['fk_contribution'],
			'inventory_line' => $line['fk_inventorydet'],
			'first' => number_format($line['qty_first'], 8, '.', ''),
			'verified' => ($verified === null ? null : number_format($verified, 8, '.', '')),
			'verifier' => $line['fk_user_modif'],
			'verifier_login' => $line['verifier_login'],
			'verifier_name' => $line['verifier_name'],
			'version_order' => $line['line_order'],
		);
	}
	$db->free($resql);
	$contextData = array(
		'inventory_id' => (int) $context->inventory_id,
		'inventory_ref' => (string) $context->inventory_ref,
		'inventory_title' => (string) $context->inventory_title,
		'warehouse_id' => (int) $context->fk_warehouse,
		'warehouse_ref' => (string) $context->warehouse_ref,
		'control_id' => (int) $context->control_id,
		'control_sequence' => (int) $context->control_sequence,
		'control_hash' => (string) $context->control_hash,
		'session_id' => (int) $context->fk_session,
	);
	$encoded = json_encode(array('context' => $contextData, 'lines' => $canonical), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	if ($encoded === false) return null;
	return array('context' => $contextData, 'lines' => $lines, 'zones' => array_values($zones), 'line_count' => count($lines), 'complete' => $complete, 'content_hash' => hash('sha256', $encoded));
}

/**
 * Fetch the latest verified-count report for a control report.
 *
 * @param DoliDB $db Database handler
 * @param int $controlId Control report id
 * @return object|null
 */
function inventaireplusFetchLatestVerificationReport($db, $controlId)
{
	if (!inventaireplusVerificationStorageAvailable($db)) return null;
	$sql = 'SELECT r.*, u.login AS author_login FROM '.MAIN_DB_PREFIX.'inventaireplus_count_verification_report AS r';
	$sql .= ' LEFT JOIN '.MAIN_DB_PREFIX.'user AS u ON u.rowid = r.fk_user_author';
	$sql .= ' WHERE r.fk_control = '.((int) $controlId).' ORDER BY r.sequence DESC'.$db->plimit(1, 0);
	$resql = $db->query($sql);
	return ($resql ? $db->fetch_object($resql) : null);
}

/**
 * Generate and register PDF/XLSX documents for a completed verified count.
 *
 * @param DoliDB $db Database handler
 * @param User $user Current user
 * @param int $inventoryId Inventory id
 * @param int $controlId Control report id
 * @param Translate $langs Output language
 * @return array<string,mixed>
 */
function inventaireplusCreateVerificationReport($db, $user, $inventoryId, $controlId, $langs)
{
	global $conf;
	if (!inventaireplusVerificationStorageAvailable($db)) return array('ok' => false, 'error' => 'InventoryPlusCollaborativeVerificationStorageMissing');
	$db->begin();
	$sql = 'SELECT c.*, s.status AS session_status FROM '.MAIN_DB_PREFIX.'inventaireplus_count_control AS c';
	$sql .= ' INNER JOIN '.MAIN_DB_PREFIX.'inventaireplus_count_session AS s ON s.rowid = c.fk_session';
	$sql .= ' INNER JOIN '.MAIN_DB_PREFIX.'inventory AS i ON i.rowid = s.fk_inventory';
	$sql .= ' WHERE c.rowid = '.((int) $controlId).' AND i.rowid = '.((int) $inventoryId).' AND c.entity = '.((int) getEntity('inventory')).' FOR UPDATE';
	$resql = $db->query($sql);
	$control = ($resql ? $db->fetch_object($resql) : null);
	if (!$control || (int) $control->status === 2 || (int) $control->session_status !== 0) {
		$db->rollback();
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeControlObsolete');
	}
	$currentControlDataset = inventaireplusBuildControlDataset($db, $inventoryId, (int) $control->fk_session);
	if (!$currentControlDataset || $currentControlDataset['content_hash'] !== (string) $control->content_hash) {
		$db->rollback();
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeControlObsolete');
	}
	$resql = $db->query('SELECT rowid FROM '.MAIN_DB_PREFIX.'inventaireplus_count_verification WHERE fk_control = '.((int) $controlId).' ORDER BY rowid FOR UPDATE');
	if (!$resql) {
		$db->rollback();
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeDatabaseError');
	}
	while ($db->fetch_object($resql)) {
		// Lock the complete second count while its immutable documents are built.
	}
	$dataset = inventaireplusBuildVerificationDataset($db, $inventoryId, $controlId);
	if (!$dataset || empty($dataset['lines'])) {
		$db->rollback();
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeNoVerificationLine');
	}
	if (empty($dataset['complete'])) {
		$db->rollback();
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeVerificationIncomplete');
	}
	$resql = $db->query('SELECT COALESCE(MAX(sequence), 0) + 1 AS next_sequence FROM '.MAIN_DB_PREFIX.'inventaireplus_count_verification_report WHERE fk_control = '.((int) $controlId));
	$sequenceRow = ($resql ? $db->fetch_object($resql) : null);
	$sequence = ($sequenceRow ? (int) $sequenceRow->next_sequence : 1);
	if (!$db->query('UPDATE '.MAIN_DB_PREFIX.'inventaireplus_count_verification_report SET status = 2 WHERE fk_control = '.((int) $controlId).' AND status = 0')) {
		$db->rollback();
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeDatabaseError');
	}
	$stockDirOutput = (!empty($conf->stock->multidir_output[$conf->entity]) ? $conf->stock->multidir_output[$conf->entity] : $conf->stock->dir_output);
	$inventoryRefSafe = ((int) $inventoryId).'_'.dol_sanitizeFileName(dol_trunc($dataset['context']['inventory_ref'], 64, 'right', 'UTF-8', 1));
	$dirOutput = $stockDirOutput.'/movement/inventaireplus/verification/'.$inventoryRefSafe;
	$pdfFullPath = '';
	$xlsxFullPath = '';
	try {
		require_once DOL_DOCUMENT_ROOT.'/custom/inventaireplus/core/modules/inventory/doc/pdf_comptageverifie.modules.php';
		require_once DOL_DOCUMENT_ROOT.'/custom/inventaireplus/lib/inventoryspreadsheet.lib.php';
		$pdfModel = new pdf_comptageverifie($db);
		$pdfResult = $pdfModel->write_file(array('dataset' => $dataset, 'sequence' => $sequence, 'diroutput' => $dirOutput), $langs);
		if ($pdfResult <= 0 || empty($pdfModel->result['fullpath'])) throw new RuntimeException('Verified-count PDF generation failed');
		$pdfFullPath = $pdfModel->result['fullpath'];
		$xlsxResult = inventaireplusWriteVerificationSpreadsheet($dataset, $sequence, $dirOutput, $langs);
		if (empty($xlsxResult['ok'])) throw new RuntimeException('Verified-count spreadsheet generation failed');
		$xlsxFullPath = $xlsxResult['fullpath'];
	} catch (Throwable $e) {
		$db->rollback();
		if ($pdfFullPath !== '') @unlink($pdfFullPath);
		if ($xlsxFullPath !== '') @unlink($xlsxFullPath);
		dol_syslog(__FUNCTION__.' document generation failed: '.$e->getMessage(), LOG_ERR);
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeVerificationDocumentFailed');
	}
	$sql = 'INSERT INTO '.MAIN_DB_PREFIX.'inventaireplus_count_verification_report';
	$sql .= ' (entity, fk_control, sequence, line_count, content_hash, file_path, status, datec, fk_user_author) VALUES (';
	$sql .= ((int) getEntity('inventory')).', '.((int) $controlId).', '.$sequence.', '.((int) $dataset['line_count']).', \''.$db->escape($dataset['content_hash']).'\', ';
	$sql .= '\''.$db->escape($pdfModel->result['relativefile']).'\', 0, \''.$db->idate(dol_now()).'\', '.((int) $user->id).')';
	if (!$db->query($sql)) {
		$db->rollback();
		@unlink($pdfFullPath);
		@unlink($xlsxFullPath);
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeDatabaseError');
	}
	$db->commit();
	return array('ok' => true, 'relativefile' => $pdfModel->result['relativefile'], 'xlsx_relativefile' => $xlsxResult['relativefile']);
}

/**
 * Invalidate generated or approved control sheets after a contribution change.
 *
 * @param DoliDB $db Database handler
 * @param int $sessionId Session id
 * @return bool
 */
function inventaireplusInvalidateControlReports($db, $sessionId)
{
	// Keep collaborative counting operational while a newly deployed module is awaiting reactivation.
	if (!inventaireplusControlStorageAvailable($db)) return true;
	if (inventaireplusVerificationStorageAvailable($db)) {
		$sql = 'UPDATE '.MAIN_DB_PREFIX.'inventaireplus_count_verification_report SET status = 2';
		$sql .= ' WHERE status = 0 AND fk_control IN (SELECT rowid FROM '.MAIN_DB_PREFIX.'inventaireplus_count_control WHERE fk_session = '.((int) $sessionId).')';
		if (!$db->query($sql)) return false;
	}
	$sql = 'UPDATE '.MAIN_DB_PREFIX.'inventaireplus_count_control SET status = 2';
	$sql .= ' WHERE fk_session = '.((int) $sessionId).' AND status IN (0, 1)';
	return (bool) $db->query($sql);
}

/**
 * Build the immutable data represented by a collaborative control sheet.
 *
 * @param DoliDB $db Database handler
 * @param int $inventoryId Inventory id
 * @param int $sessionId Session id
 * @return array<string,mixed>|null
 */
function inventaireplusBuildControlDataset($db, $inventoryId, $sessionId)
{
	$sql = 'SELECT i.rowid, i.ref, i.title, i.status, i.fk_warehouse, e.ref AS warehouse_ref';
	$sql .= ' FROM '.MAIN_DB_PREFIX.'inventory AS i';
	$sql .= ' LEFT JOIN '.MAIN_DB_PREFIX.'entrepot AS e ON e.rowid = i.fk_warehouse';
	$sql .= ' WHERE i.rowid = '.((int) $inventoryId).' AND i.entity = '.((int) getEntity('inventory'));
	$resql = $db->query($sql);
	$context = ($resql ? $db->fetch_object($resql) : null);
	if (!$context) return null;

	$rows = array();
	$zones = array();
	$canonical = array();
	$maxId = 0;
	$sql = 'SELECT c.rowid, c.fk_inventorydet, c.fk_product, c.fk_warehouse, c.batch, c.zone, c.qty, c.datec, c.fk_user_author,';
	$sql .= ' p.ref AS product_ref, p.barcode AS product_barcode, p.label AS product_label, u.login, u.firstname, u.lastname';
	$sql .= ' FROM '.MAIN_DB_PREFIX.'inventaireplus_count_contribution AS c';
	$sql .= ' INNER JOIN '.MAIN_DB_PREFIX.'product AS p ON p.rowid = c.fk_product';
	$sql .= ' LEFT JOIN '.MAIN_DB_PREFIX.'user AS u ON u.rowid = c.fk_user_author';
	$sql .= ' WHERE c.fk_session = '.((int) $sessionId).' AND c.fk_inventory = '.((int) $inventoryId).' AND c.active = 1';
	$sql .= ' ORDER BY c.rowid ASC';
	$resql = $db->query($sql);
	if (!$resql) return null;
	while ($obj = $db->fetch_object($resql)) {
		$row = array(
			'rowid' => (int) $obj->rowid,
			'fk_inventorydet' => (int) $obj->fk_inventorydet,
			'fk_product' => (int) $obj->fk_product,
			'fk_warehouse' => (int) $obj->fk_warehouse,
			'batch' => (string) $obj->batch,
			'zone' => (string) $obj->zone,
			'qty' => (float) price2num($obj->qty, 'MS'),
			'datec' => (string) $obj->datec,
			'fk_user_author' => (int) $obj->fk_user_author,
			'product_ref' => (string) $obj->product_ref,
			'product_barcode' => (string) $obj->product_barcode,
			'product_label' => (string) $obj->product_label,
			'user_login' => (string) $obj->login,
			'user_name' => trim((string) $obj->firstname.' '.(string) $obj->lastname),
		);
		$rows[] = $row;
		$zoneKey = $row['zone'];
		if (!isset($zones[$zoneKey])) {
			$zones[$zoneKey] = array('label' => $row['zone'], 'lines' => array(), 'total' => 0.0);
		}
		$zones[$zoneKey]['lines'][] = $row;
		$zones[$zoneKey]['total'] += $row['qty'];
		$maxId = max($maxId, $row['rowid']);
		$canonical[] = array(
			'id' => $row['rowid'],
			'line' => $row['fk_inventorydet'],
			'product' => $row['fk_product'],
			'warehouse' => $row['fk_warehouse'],
			'batch' => $row['batch'],
			'zone' => $row['zone'],
			'qty' => number_format($row['qty'], 8, '.', ''),
			'date' => $row['datec'],
			'user' => $row['fk_user_author'],
			'ref' => $row['product_ref'],
			'label' => $row['product_label'],
		);
	}
	$db->free($resql);

	$contextData = array(
		'inventory_id' => (int) $context->rowid,
		'inventory_ref' => (string) $context->ref,
		'inventory_title' => (string) $context->title,
		'inventory_status' => (int) $context->status,
		'warehouse_id' => (int) $context->fk_warehouse,
		'warehouse_ref' => (string) $context->warehouse_ref,
		'warehouse_label' => (string) $context->warehouse_ref,
	);
	$encodedSnapshot = json_encode(array('context' => $contextData, 'lines' => $canonical), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	if ($encodedSnapshot === false) return null;

	return array(
		'context' => $contextData,
		'lines' => $rows,
		'zones' => array_values($zones),
		'contribution_count' => count($rows),
		'contribution_max_id' => $maxId,
		'content_hash' => hash('sha256', $encodedSnapshot),
	);
}

/**
 * Fetch the latest control report of a session.
 *
 * @param DoliDB $db Database handler
 * @param int $sessionId Session id
 * @return object|null
 */
function inventaireplusFetchLatestControlReport($db, $sessionId)
{
	if (!inventaireplusControlStorageAvailable($db)) return null;
	$sql = 'SELECT c.*, ua.login AS author_login, uv.login AS approval_login';
	$sql .= ' FROM '.MAIN_DB_PREFIX.'inventaireplus_count_control AS c';
	$sql .= ' LEFT JOIN '.MAIN_DB_PREFIX.'user AS ua ON ua.rowid = c.fk_user_author';
	$sql .= ' LEFT JOIN '.MAIN_DB_PREFIX.'user AS uv ON uv.rowid = c.fk_user_approval';
	$sql .= ' WHERE c.fk_session = '.((int) $sessionId).' ORDER BY c.sequence DESC';
	$sql .= $db->plimit(1, 0);
	$resql = $db->query($sql);
	return ($resql ? $db->fetch_object($resql) : null);
}

/**
 * Generate and register a four-eyes control PDF under a session lock.
 *
 * @param DoliDB $db Database handler
 * @param User $user Current user
 * @param int $inventoryId Inventory id
 * @param Translate $langs Output language
 * @return array<string,mixed>
 */
function inventaireplusCreateControlReport($db, $user, $inventoryId, $langs)
{
	global $conf;
	if (!inventaireplusControlStorageAvailable($db)) {
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeControlStorageMissing');
	}
	$result = array('ok' => false, 'error' => 'InventoryPlusCollaborativeDatabaseError');
	$db->begin();
	$resql = $db->query('SELECT rowid, status FROM '.MAIN_DB_PREFIX.'inventory WHERE rowid = '.((int) $inventoryId).' AND entity = '.((int) getEntity('inventory')).' FOR UPDATE');
	$inventory = ($resql ? $db->fetch_object($resql) : null);
	if (!$inventory || (int) $inventory->status !== Inventory::STATUS_VALIDATED) {
		$db->rollback();
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeInventoryNotOpen');
	}
	$resql = $db->query('SELECT rowid, status FROM '.MAIN_DB_PREFIX.'inventaireplus_count_session WHERE entity = '.((int) getEntity('inventory')).' AND fk_inventory = '.((int) $inventoryId).' FOR UPDATE');
	$session = ($resql ? $db->fetch_object($resql) : null);
	if (!$session || (int) $session->status !== 0) {
		$db->rollback();
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeCampaignClosed');
	}
	$dataset = inventaireplusBuildControlDataset($db, $inventoryId, (int) $session->rowid);
	if (!$dataset || empty($dataset['lines'])) {
		$db->rollback();
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeNoContributionForControl');
	}
	$resql = $db->query('SELECT COALESCE(MAX(sequence), 0) + 1 AS next_sequence FROM '.MAIN_DB_PREFIX.'inventaireplus_count_control WHERE fk_session = '.((int) $session->rowid));
	if (!$resql) {
		$db->rollback();
		return $result;
	}
	$sequenceRow = ($resql ? $db->fetch_object($resql) : null);
	$sequence = ($sequenceRow ? (int) $sequenceRow->next_sequence : 1);
	if (!inventaireplusInvalidateControlReports($db, (int) $session->rowid)) {
		$db->rollback();
		return $result;
	}

	$stockDirOutput = (!empty($conf->stock->multidir_output[$conf->entity]) ? $conf->stock->multidir_output[$conf->entity] : $conf->stock->dir_output);
	$inventoryRefSafe = ((int) $dataset['context']['inventory_id']).'_'.dol_sanitizeFileName(dol_trunc($dataset['context']['inventory_ref'], 64, 'right', 'UTF-8', 1));
	$dirOutput = $stockDirOutput.'/movement/inventaireplus/control/'.$inventoryRefSafe;
	$pdfFullPath = '';
	$xlsxFullPath = '';
	$blindPdfFullPath = '';
	$blindXlsxFullPath = '';
	try {
		require_once DOL_DOCUMENT_ROOT.'/custom/inventaireplus/core/modules/inventory/doc/pdf_controlecontributions.modules.php';
		require_once DOL_DOCUMENT_ROOT.'/custom/inventaireplus/lib/inventoryspreadsheet.lib.php';
		$pdfModel = new pdf_controlecontributions($db);
		$pdfResult = $pdfModel->write_file(array('dataset' => $dataset, 'sequence' => $sequence, 'diroutput' => $dirOutput), $langs);
		if ($pdfResult <= 0 || empty($pdfModel->result['fullpath']) || empty($pdfModel->result['relativefile'])) throw new RuntimeException('Control PDF generation failed');
		$pdfFullPath = $pdfModel->result['fullpath'];
		$xlsxResult = inventaireplusWriteControlSpreadsheet($dataset, $sequence, $dirOutput, $langs);
		if (empty($xlsxResult['ok'])) throw new RuntimeException('Control spreadsheet generation failed');
		$xlsxFullPath = $xlsxResult['fullpath'];
		$blindPdfModel = new pdf_controlecontributions($db);
		$blindPdfResult = $blindPdfModel->write_file(array('dataset' => $dataset, 'sequence' => $sequence, 'diroutput' => $dirOutput, 'blind_count' => 1), $langs);
		if ($blindPdfResult <= 0 || empty($blindPdfModel->result['fullpath']) || empty($blindPdfModel->result['relativefile'])) throw new RuntimeException('Blind second-count PDF generation failed');
		$blindPdfFullPath = $blindPdfModel->result['fullpath'];
		$blindXlsxResult = inventaireplusWriteControlSpreadsheet($dataset, $sequence, $dirOutput, $langs, true);
		if (empty($blindXlsxResult['ok'])) throw new RuntimeException('Blind second-count spreadsheet generation failed');
		$blindXlsxFullPath = $blindXlsxResult['fullpath'];
	} catch (Throwable $e) {
		$db->rollback();
		if ($pdfFullPath !== '') @unlink($pdfFullPath);
		if ($xlsxFullPath !== '') @unlink($xlsxFullPath);
		if ($blindPdfFullPath !== '') @unlink($blindPdfFullPath);
		if ($blindXlsxFullPath !== '') @unlink($blindXlsxFullPath);
		dol_syslog(__FUNCTION__.' document generation failed: '.$e->getMessage(), LOG_ERR);
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeControlPdfFailed');
	}

	$sql = 'INSERT INTO '.MAIN_DB_PREFIX.'inventaireplus_count_control';
	$sql .= ' (entity, fk_session, sequence, contribution_max_id, contribution_count, content_hash, file_path, status, datec, fk_user_author) VALUES (';
	$sql .= ((int) getEntity('inventory')).', '.((int) $session->rowid).', '.$sequence.', '.((int) $dataset['contribution_max_id']).', '.((int) $dataset['contribution_count']).', ';
	$sql .= '\''.$db->escape($dataset['content_hash']).'\', \''.$db->escape($pdfModel->result['relativefile']).'\', 0, \''.$db->idate(dol_now()).'\', '.((int) $user->id).')';
	if (!$db->query($sql)) {
		$db->rollback();
		@unlink($pdfFullPath);
		@unlink($xlsxFullPath);
		@unlink($blindPdfFullPath);
		@unlink($blindXlsxFullPath);
		return $result;
	}
	$reportId = (int) $db->last_insert_id(MAIN_DB_PREFIX.'inventaireplus_count_control');
	if (inventaireplusVerificationStorageAvailable($db)) {
		$control = (object) array('rowid' => $reportId, 'fk_session' => (int) $session->rowid);
		if (!inventaireplusInsertVerificationLines($db, $user, $control, $dataset)) {
			$db->rollback();
			@unlink($pdfFullPath);
			@unlink($xlsxFullPath);
			@unlink($blindPdfFullPath);
			@unlink($blindXlsxFullPath);
			return $result;
		}
	}
	$db->commit();
	return array('ok' => true, 'report_id' => $reportId, 'relativefile' => $pdfModel->result['relativefile'], 'xlsx_relativefile' => $xlsxResult['relativefile'], 'blind_relativefile' => $blindPdfModel->result['relativefile'], 'blind_xlsx_relativefile' => $blindXlsxResult['relativefile'], 'content_hash' => $dataset['content_hash']);
}

/**
 * Approve a control report after ensuring it still represents current data.
 *
 * @param DoliDB $db Database handler
 * @param User $user Current user
 * @param int $inventoryId Inventory id
 * @param int $reportId Report id
 * @return array<string,mixed>
 */
function inventaireplusApproveControlReport($db, $user, $inventoryId, $reportId)
{
	if (!inventaireplusControlStorageAvailable($db)) {
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeControlStorageMissing');
	}
	$db->begin();
	$resql = $db->query('SELECT rowid, status FROM '.MAIN_DB_PREFIX.'inventory WHERE rowid = '.((int) $inventoryId).' AND entity = '.((int) getEntity('inventory')).' FOR UPDATE');
	$inventory = ($resql ? $db->fetch_object($resql) : null);
	if (!$inventory || (int) $inventory->status !== Inventory::STATUS_VALIDATED) {
		$db->rollback();
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeInventoryNotOpen');
	}
	$resql = $db->query('SELECT rowid, status FROM '.MAIN_DB_PREFIX.'inventaireplus_count_session WHERE entity = '.((int) getEntity('inventory')).' AND fk_inventory = '.((int) $inventoryId).' FOR UPDATE');
	$session = ($resql ? $db->fetch_object($resql) : null);
	if (!$session || (int) $session->status !== 0) {
		$db->rollback();
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeCampaignClosed');
	}
	$sql = 'SELECT * FROM '.MAIN_DB_PREFIX.'inventaireplus_count_control';
	$sql .= ' WHERE rowid = '.((int) $reportId).' AND fk_session = '.((int) $session->rowid).' FOR UPDATE';
	$resql = $db->query($sql);
	$report = ($resql ? $db->fetch_object($resql) : null);
	if (!$report || (int) $report->status !== 0) {
		$db->rollback();
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeControlObsolete');
	}
	$resql = $db->query('SELECT COUNT(rowid) AS nb FROM '.MAIN_DB_PREFIX.'inventaireplus_count_contribution WHERE fk_session = '.((int) $report->fk_session).' AND fk_user_author = '.((int) $user->id));
	if (!$resql) {
		$db->rollback();
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeDatabaseError');
	}
	$contributor = ($resql ? $db->fetch_object($resql) : null);
	if ($contributor && (int) $contributor->nb > 0) {
		$db->rollback();
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeControlReviewerContributed');
	}
	$dataset = inventaireplusBuildControlDataset($db, $inventoryId, (int) $report->fk_session);
	if (!$dataset || $dataset['content_hash'] !== (string) $report->content_hash || (int) $dataset['contribution_count'] !== (int) $report->contribution_count || (int) $dataset['contribution_max_id'] !== (int) $report->contribution_max_id) {
		$db->query('UPDATE '.MAIN_DB_PREFIX.'inventaireplus_count_control SET status = 2 WHERE rowid = '.((int) $reportId));
		$db->commit();
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeControlObsolete');
	}
	$sql = 'UPDATE '.MAIN_DB_PREFIX.'inventaireplus_count_control SET status = 1, date_approval = \''.$db->idate(dol_now()).'\', fk_user_approval = '.((int) $user->id).' WHERE rowid = '.((int) $reportId).' AND status = 0';
	if (!$db->query($sql)) {
		$db->rollback();
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeDatabaseError');
	}
	$db->commit();
	return array('ok' => true);
}

/**
 * Check the approved four-eyes snapshot while inventory/session locks are held.
 *
 * @param DoliDB $db Database handler
 * @param int $inventoryId Inventory id
 * @param int $sessionId Session id
 * @return array<string,mixed>
 */
function inventaireplusCheckApprovedControl($db, $inventoryId, $sessionId)
{
	if (!inventaireplusControlStorageAvailable($db)) {
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeControlStorageMissing');
	}
	$sql = 'SELECT * FROM '.MAIN_DB_PREFIX.'inventaireplus_count_control';
	$sql .= ' WHERE fk_session = '.((int) $sessionId).' AND status = 1 ORDER BY sequence DESC';
	$sql .= $db->plimit(1, 0);
	$sql .= ' FOR UPDATE';
	$resql = $db->query($sql);
	$report = ($resql ? $db->fetch_object($resql) : null);
	if (!$report || empty($report->fk_user_approval)) {
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeControlRequired');
	}
	$resql = $db->query('SELECT COUNT(rowid) AS nb FROM '.MAIN_DB_PREFIX.'inventaireplus_count_contribution WHERE fk_session = '.((int) $sessionId).' AND fk_user_author = '.((int) $report->fk_user_approval));
	$contributor = ($resql ? $db->fetch_object($resql) : null);
	if (!$resql || ($contributor && (int) $contributor->nb > 0)) {
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeControlReviewerContributed');
	}
	$dataset = inventaireplusBuildControlDataset($db, $inventoryId, $sessionId);
	if (!$dataset || $dataset['content_hash'] !== (string) $report->content_hash || (int) $dataset['contribution_count'] !== (int) $report->contribution_count || (int) $dataset['contribution_max_id'] !== (int) $report->contribution_max_id) {
		$db->query('UPDATE '.MAIN_DB_PREFIX.'inventaireplus_count_control SET status = 2 WHERE rowid = '.((int) $report->rowid));
		return array('ok' => false, 'error' => 'InventoryPlusCollaborativeControlObsolete');
	}
	return array('ok' => true, 'report' => $report);
}
