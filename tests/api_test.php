<?php

require __DIR__ . '/bootstrap.php';
require BI_ROOT . '/src/AuditTable.php';
require BI_ROOT . '/src/ObjectsView.php';
require BI_ROOT . '/src/Api.php';

use GlpiPlugin\Backupinfo\Api;
use GlpiPlugin\Backupinfo\ObjectsView;

$read = static fn (string $rel): string => (string) @file_get_contents(BI_ROOT . '/' . $rel);

// --- contract
check('REVISION 1', Api::REVISION === 1);
$src = $read('src/Api.php');
check('public methods never throw (catch Throwable in both)', substr_count($src, 'catch (\Throwable $e)') === 2);
check('session-free: no Session, no entity restriction from the session', !str_contains($src, 'Session::') && !str_contains($src, 'getEntitiesRestrictCriteria'));
check('read-only: no write to any table', !preg_match('/->(insert|update|delete|doQuery)\(/', $src));
check('envelopes carry ok, error, synced_at, sync_ok', str_contains($src, "'ok' => false, 'error' => ''") && substr_count($src, "'synced_at' => null, 'sync_ok' => false") >= 2);

// --- result: explicit strings, never 0/1 or bools
check('result: no run -> unknown', Api::result(null, false) === 'unknown');
check('result: success', Api::result(['status' => 'success'], false) === 'success');
check('result: abnormal -> warning', Api::result(['status' => 'abnormal'], false) === 'warning');
check('result: failed and aborted -> failed', Api::result(['status' => 'failed'], false) === 'failed' && Api::result(['status' => 'aborted'], false) === 'failed');
check('result: the VM status wins over the run', Api::result(['status' => 'success', 'item_status' => 'Failed'], false) === 'failed');
check('result: broken chain lifts success to warning', Api::result(['status' => 'success'], true) === 'warning');
check('result: broken chain never lowers failed', Api::result(['status' => 'failed'], true) === 'failed');
check('result: unknown text -> unknown', Api::result(['status' => '???'], false) === 'unknown');
check('result: never a bool or number', is_string(Api::result(['status' => '0'], false)) && Api::result(['status' => '0'], false) === 'unknown');

// --- freshness: oldest sync, all ok
check('freshness: no connection', Api::freshness([]) === ['synced_at' => null, 'sync_ok' => false]);
check('freshness: oldest, all ok', Api::freshness([1 => ['last_sync' => '2026-12-10 06:00:00', 'last_status' => 'ok'], 2 => ['last_sync' => '2026-12-09 06:00:00', 'last_status' => 'ok']])
    === ['synced_at' => '2026-12-09 06:00:00', 'sync_ok' => true]);
check('freshness: one error -> not ok', Api::freshness([1 => ['last_sync' => '2026-12-10 06:00:00', 'last_status' => 'ok'], 2 => ['last_sync' => '2026-12-10 06:00:00', 'last_status' => 'error']])['sync_ok'] === false);
check('freshness: one never synced -> null, not ok', Api::freshness([1 => ['last_sync' => '2026-12-10 06:00:00', 'last_status' => 'ok'], 2 => ['last_sync' => null, 'last_status' => null]])
    === ['synced_at' => null, 'sync_ok' => false]);

// --- copies left out
check('isCopy: Copy, Backup Copy, replica', Api::isCopy('Copy') && Api::isCopy('Backup Copy') && Api::isCopy('Replication') && !Api::isCopy('Backup') && !Api::isCopy(''));
check('copies filtered before the rows are built', str_contains($src, 'self::isCopy(') && str_contains($src, "'source_deleted' => 0"));

// --- rows
$objects = [
    ['id' => 1, 'connections_id' => 7, 'name' => 'VM-A', 'ip' => '192.0.2.1', 'job_name' => 'DAILY', 'last_backup' => '2026-12-10 01:00:00', 'abnormal_chain' => 0, 'itemtype' => 'Computer', 'items_id' => 11],
    ['id' => 2, 'connections_id' => 7, 'name' => 'VM-B', 'ip' => '', 'job_name' => 'DAILY', 'last_backup' => null, 'abnormal_chain' => '1', 'itemtype' => 'Computer', 'items_id' => 12],
    ['id' => 3, 'connections_id' => 7, 'name' => 'VM-X', 'ip' => '192.0.2.9', 'job_name' => 'DAILY', 'last_backup' => '2026-12-09 01:00:00', 'abnormal_chain' => 0, 'itemtype' => null, 'items_id' => 0],
    ['id' => 4, 'connections_id' => 7, 'name' => 'VM-T', 'ip' => '', 'job_name' => 'DAILY', 'last_backup' => null, 'abnormal_chain' => 0, 'itemtype' => 'Computer', 'items_id' => 99],
];
$runs = [
    ['connections_id' => 7, 'vm_name' => 'VM-A', 'job_name' => 'DAILY', 'start_time' => '2026-12-10 01:00:00', 'status' => 'success', 'item_status' => ''],
    ['connections_id' => 7, 'vm_name' => 'VM-B', 'job_name' => 'DAILY', 'start_time' => '2026-12-10 01:00:00', 'status' => 'failed', 'item_status' => 'failed'],
];
$last     = ObjectsView::lastRuns($runs, $objects);
$entities = [11 => 0, 12 => 3]; // 99 is deleted or a template: not in the live list
$all      = Api::rows($objects, $last, $entities, [7 => 'vinchin'], null);
check('rows: one per object and job, all entities', count($all) === 4);
check('rows: matched row fields', $all[0] === [
    'name' => 'VM-A', 'ip' => '192.0.2.1', 'job_name' => 'DAILY', 'computers_id' => 11, 'entities_id' => 0, 'source_type' => 'vinchin',
    'last_success' => '2026-12-10 01:00:00', 'last_attempt' => '2026-12-10 01:00:00', 'last_result' => 'success', 'failed' => false,
], json_encode($all[0]));
check('rows: failed run, broken chain flag, no backup time', $all[1]['last_result'] === 'failed' && $all[1]['failed'] === true && $all[1]['last_success'] === null);
check('rows: unmatched -> computers_id 0, entities_id null, no run -> unknown', $all[2]['computers_id'] === 0 && $all[2]['entities_id'] === null
    && $all[2]['last_result'] === 'unknown' && $all[2]['last_attempt'] === null);
check('rows: a deleted or template Computer counts as unmatched', $all[3]['computers_id'] === 0 && $all[3]['entities_id'] === null);
$e3 = Api::rows($objects, $last, $entities, [7 => 'vinchin'], [3]);
check('rows: entity list -> only Computers in it, never unmatched', count($e3) === 1 && $e3[0]['name'] === 'VM-B');
check('rows: empty entity list -> none', Api::rows($objects, $last, $entities, [7 => 'vinchin'], []) === []);

// --- the classes grcbridge reads today stay as they are
$policy = $read('src/Policy.php');
check('unchanged for grcbridge: Policy::fromConfig, countCoverage, groupByItem', str_contains($policy, 'public static function fromConfig(): self')
    && str_contains($policy, 'public static function countCoverage(array $mandatoryIds, array $objectsByItem, int|Rpo $rpoHours, int $nowS): array')
    && str_contains($policy, 'public static function groupByItem(array $rows): array'));
check('unchanged for grcbridge: DbObjectStore::matched', str_contains($read('src/Sync/DbObjectStore.php'), 'public function matched(): array'));

done();
