<?php

require __DIR__ . '/bootstrap.php';

require BI_ROOT . '/src/Source/BackupObject.php';
require BI_ROOT . '/src/Source/BackupSource.php';
require BI_ROOT . '/src/Source/ProbeableSource.php';
require BI_ROOT . '/src/Source/AuditProbeableSource.php';
require BI_ROOT . '/src/Source/RunHistorySource.php';
require BI_ROOT . '/src/Source/AuditSource.php';
require BI_ROOT . '/src/Source/PartialFetch.php';
require BI_ROOT . '/src/Source/Registry.php';
require BI_ROOT . '/src/Source/VerifyingSource.php';
require BI_ROOT . '/src/Source/VerificationRunSource.php';
require BI_ROOT . '/src/Vinchin/Signer.php';
require BI_ROOT . '/src/Http/Transport.php';
require BI_ROOT . '/src/Http/CurlTransport.php';
require BI_ROOT . '/src/Vinchin/Client.php';
require BI_ROOT . '/src/Vinchin/ItemMapper.php';
require BI_ROOT . '/src/Vinchin/JobHistoryMapper.php';
require BI_ROOT . '/src/Vinchin/ScheduleMapper.php';
require BI_ROOT . '/src/Vinchin/VinchinSource.php';

use GlpiPlugin\Backupinfo\Source\Registry;
use GlpiPlugin\Backupinfo\Vinchin\Client;
use GlpiPlugin\Backupinfo\Vinchin\ItemMapper;
use GlpiPlugin\Backupinfo\Vinchin\JobHistoryMapper;
use GlpiPlugin\Backupinfo\Http\Transport;
use GlpiPlugin\Backupinfo\Vinchin\VinchinSource;

// parseTime
check('parseTime seconds', ItemMapper::parseTime(1761600000) === 1761600000);
check('parseTime millis', ItemMapper::parseTime(1761600000000) === 1761600000);
check('parseTime numeric string ms', ItemMapper::parseTime('1761600000000') === 1761600000);
check('parseTime local string is Asia/Jakarta', ItemMapper::parseTime('2025-10-28 04:20:00') === 1761600000);
check('parseTime garbage', ItemMapper::parseTime('x') === null);
check('parseTime null', ItemMapper::parseTime(null) === null);

// VM merge
$rows = [
    ['item_name' => 'VM-A(10.1.2.3)', 'module_type_des' => 'Virtualization', 'vcenter_name' => '10.0.12.61',
     'last_time' => 1761600000, 'point_num' => 3, 'task_name' => 'DAILY', 'data_size' => '10 GB',
     'abnormal_chain_flag' => false, 'src_data_deleted_flag' => false],
    ['item_name' => 'VM-A(10.1.2.3)', 'module_type_des' => 'Virtualization', 'vcenter_name' => '10.0.12.61',
     'last_time' => 1761700000000, 'point_num' => 4, 'task_name' => 'WEEKLY', 'data_size' => '12 GB',
     'abnormal_chain_flag' => true, 'src_data_deleted_flag' => false],
    ['item_name' => 'VM-B', 'module_type_des' => 'Virtualization', 'vcenter_name' => '10.0.12.61', 'ip' => '10.9.9.9',
     'last_time' => 'never', 'point_num' => 1, 'task_name' => 'DAILY', 'src_data_deleted_flag' => true],
    ['title' => 'VM-C', 'module_type_des' => 'Virtualization', 'vcenter_name' => '10.0.12.61'],
];
$out = ItemMapper::map($rows);
check('three VMs after merge', count($out) === 3);
$a = $out[0];
check('VM key is name', $a->sourceKey === 'VM-A');
check('VM name stripped of ip', $a->name === 'VM-A');
check('ip from item_name', $a->ip === '10.1.2.3');
check('kind vm', $a->kind === 'vm');
check('latest last_time', $a->lastBackup === 1761700000);
check('restore points summed', $a->restorePoints === 7);
check('job names joined', $a->jobName === 'DAILY, WEEKLY');
check('abnormal flag OR-ed', $a->abnormalChain === true && $a->sourceDeleted === false);
check('data size from latest row', $a->dataSize === '12 GB');
check('ip field used, bad time null, deleted flag', $out[1]->ip === '10.9.9.9' && $out[1]->lastBackup === null && $out[1]->sourceDeleted === true);
check('vcenter_name never becomes ip', $out[2]->ip === '' && $out[2]->name === 'VM-C');

// non-VM
$o = ItemMapper::map([
    ['item_name' => 'ERPDB', 'item_uuid' => 'u-1', 'module_type_des' => 'Database', 'sub_type_des' => 'SQL Server',
     'instance_name' => 'HQMSSQL14', 'ip' => '10.0.0.8', 'last_time' => '2025-10-28 04:20:00', 'point_num' => 5, 'task_name' => 'T'],
    ['item_name' => 'ERPDB', 'item_uuid' => 'u-2', 'module_type_des' => 'Database', 'instance_name' => 'OTHER'],
    ['item_name' => 'files1', 'item_uuid' => 'u-3', 'module_type_des' => 'File Backup', 'instance_name' => 'srv'],
    ['item_name' => 'host1', 'item_uuid' => 'u-4', 'module_type_des' => 'Physical Server Agent'],
    ['item_name' => 'weird', 'item_uuid' => 'u-5', 'module_type_des' => 'Something'],
]);
check('non-VM rows not merged', count($o) === 5);
check('non-VM key is uuid', $o[0]->sourceKey === 'u-1' && $o[1]->sourceKey === 'u-2');
check('non-VM name', $o[0]->name === 'ERPDB @ HQMSSQL14');
check('kind database', $o[0]->kind === 'database');
check('kind file', $o[2]->kind === 'file');
check('kind agent', $o[3]->kind === 'agent');
check('unknown kind other', $o[4]->kind === 'other');
check('non-VM time and ip', $o[0]->lastBackup === 1761600000 && $o[0]->ip === '10.0.0.8');

// job history
$now = 1761638400;
$hist = [
    ['job_name' => 'WEEKLY COPY_VM-SERVER-04', 'job_type' => 'Backup', 'job_status' => 'Successful', 'start_time' => ($now - 7200) * 1000, 'finish_time' => ($now - 3600) * 1000],
    ['job_name' => 'WEEKLY COPY_VM-SERVER-04', 'job_type' => 'Backup', 'job_status' => 'Successful', 'start_time' => ($now - 90000) * 1000, 'finish_time' => ($now - 86400) * 1000],
    ['job_name' => 'WEEKLY COPY_VM-SERVER-04', 'job_type' => 'Backup', 'job_status' => 'Failed', 'start_time' => ($now - 100) * 1000],
    ['job_name' => 'restore VM-SERVER-04', 'job_type' => 'Restore', 'job_status' => 'Successful', 'start_time' => ($now - 50) * 1000],
    ['job_name' => 'VM-OLD', 'job_type' => 'Backup', 'job_status' => 'Successful', 'start_time' => ($now - 30 * 86400) * 1000],
    ['job_name' => 'unrelated', 'job_type' => 'Backup', 'job_status' => 'Successful', 'start_time' => ($now - 10) * 1000],
    ['job_name' => 'VM-X', 'job_type' => 'Backup', 'job_status' => '成功', 'start_time' => ($now - 20) * 1000],
];
$h = JobHistoryMapper::map($hist, ['VM-SERVER-04', 'VM-OLD', 'VM-X', 'VM-NEVER'], $now);
check('job history: two VMs', count($h) === 2, (string) count($h));
$byName = [];
foreach ($h as $x) {
    $byName[$x->name] = $x;
}
$s = $byName['VM-SERVER-04'] ?? null;
check('job history: VM matched from job_name', $s !== null && $s->kind === 'vm' && $s->sourceKey === 'VM-SERVER-04');
check('job history: last success finish time', $s !== null && $s->lastBackup === $now - 3600);
check('job history: success count', $s !== null && $s->restorePoints === 2);
check('job history: job name', $s !== null && $s->jobName === 'WEEKLY COPY_VM-SERVER-04');
check('job history: CJK success', isset($byName['VM-X']));
check('job history: lookback drops old', !isset($byName['VM-OLD']));

// source with fake transport
final class FakeT implements Transport
{
    public array $calls = [];
    public array $queue = [];

    public function send(string $method, string $url, array $headers, ?string $body, bool $verifyTls): array
    {
        $this->calls[] = compact('method', 'url', 'body');
        return array_shift($this->queue) ?? ['status' => 500, 'headers' => [], 'body' => ''];
    }
}
function okr($data): array
{
    return ['status' => 200, 'headers' => [], 'body' => json_encode(['success' => true, 'data' => $data])];
}
function bad(): array
{
    return ['status' => 200, 'headers' => [], 'body' => json_encode(['success' => false, 'code' => 5, 'message' => 'nope'])];
}

$t = new FakeT();
$t->queue = [okr(['total' => 1, 'rows' => [['item_name' => 'VM-A', 'module_type_des' => 'Virtualization', 'last_time' => 1761600000]]])];
$src = new VinchinSource(new Client('h', $t, 'K'), false, fn() => ['ignored']);
$r = $src->fetch();
check('source: items path used', count($r) === 1 && $r[0]->name === 'VM-A' && str_contains($t->calls[0]['url'], '/backup_data/items/list') && $t->calls[0]['method'] === 'POST');
check('source: empty filter body', (json_decode((string) $t->calls[0]['body'], true)['sort'] ?? '') === 'item_name' && (json_decode((string) $t->calls[0]['body'], true)['module_type'] ?? null) === []);

$t = new FakeT();
$t->queue = [bad(), okr(['total' => 1, 'rows' => [['job_name' => 'nightly VM-Q', 'job_type' => 'Backup', 'job_status' => 'Successful', 'start_time' => (time() - 60) * 1000]]])];
$src = new VinchinSource(new Client('h', $t, 'K'), false, fn() => ['VM-Q']);
$r = $src->fetch();
check('source: falls back to job history', count($r) === 1 && $r[0]->name === 'VM-Q' && str_contains($t->calls[1]['url'], '/jobs/history'));
check('source: history sorted first', str_contains($t->calls[1]['url'], 'sort=start_time'));

$t = new FakeT();
$t->queue = [bad(), bad(), okr(['total' => 0, 'rows' => []])];
$src = new VinchinSource(new Client('h', $t, 'K'), false, fn() => ['VM-Q']);
$src->fetch();
check('source: retries history without sort', str_contains($t->calls[2]['url'], '/jobs/history') && !str_contains($t->calls[2]['url'], 'sort='));

$t = new FakeT();
$t->queue = [okr(['access_token' => 'TK']), okr(['total' => 0, 'rows' => []])];
$src = new VinchinSource(new Client('h', $t, '', 'u', 'p'), true, fn() => []);
$src->fetch();
check('source: login mode logs in first', str_contains($t->calls[0]['url'], '/login'));

// review round 1
$h = JobHistoryMapper::map([
    ['job_name' => 'DAILY_VM-AB', 'job_type' => 'Backup', 'job_status' => 'Successful', 'start_time' => ($now - 10) * 1000],
    ['job_name' => 'mount-server', 'job_type' => 'Backup', 'job_status' => 'Successful', 'start_time' => ($now - 10) * 1000],
    ['job_name' => 'VM-N1', 'job_type' => 'Backup', 'job_status' => 'Unsuccessful', 'start_time' => ($now - 10) * 1000],
    ['job_name' => 'VM-N2', 'job_type' => 'Backup', 'job_status' => 'Incomplete', 'start_time' => ($now - 10) * 1000],
], ['VM-A', 'VM-AB', 'mount-server', 'VM-N1', 'VM-N2'], $now);
$names = array_map(fn($x) => $x->name, $h);
sort($names);
check('longest name wins', in_array('VM-AB', $names, true) && !in_array('VM-A', $names, true));
check('job named mount-server not skipped', in_array('mount-server', $names, true));
check('Unsuccessful/Incomplete rejected', !in_array('VM-N1', $names, true) && !in_array('VM-N2', $names, true));

// 0.6.0-rc3: a Computer name matches only as a whole name, never inside a longer one
// (probe 2026-12-10: a two-letter Computer name was found inside "...WEBSITE", a short one inside "VM-<x>-HUB")
$h = JobHistoryMapper::map([
    ['job_name' => 'VM BACKUP_VM-SHOP-WEBSITE (DAILY&WEEKLY)', 'job_type' => ' Backup', 'job_status' => 'Completed', 'start_time' => ($now - 10) * 1000],
    ['job_name' => 'VM BACKUP_VM-PLANT-HUB (DAILY&WEEKLY)', 'job_type' => ' Backup', 'job_status' => 'Completed', 'start_time' => ($now - 10) * 1000],
], ['IT', 'PLANT', 'vm-plant-hub'], $now);
$names = array_map(fn($x) => $x->name, $h);
check('whole name only: no short name inside a longer word or name', $names === ['vm-plant-hub'], json_encode($names));
check('contains: separators', JobHistoryMapper::contains('BACKUP_VM-A (DAILY)', 'vm-a') && JobHistoryMapper::contains('nightly VM-Q', 'VM-Q')
    && JobHistoryMapper::contains('VM-Q', 'VM-Q') && !JobHistoryMapper::contains('VM-QA', 'VM-Q') && !JobHistoryMapper::contains('X-VM-Q', 'VM-Q'));
check('contains: name with regex characters is literal', JobHistoryMapper::contains('COPY_SRV.01', 'SRV.01') && !JobHistoryMapper::contains('COPY_SRVX01', 'SRV.01'));
$m = ItemMapper::map([
    ['item_name' => 'Vm-Case', 'module_type_des' => 'Virtualization', 'point_num' => 1],
    ['item_name' => 'VM-CASE', 'module_type_des' => 'Virtualization', 'point_num' => 2],
]);
check('VM names differing in case merge', count($m) === 1 && $m[0]->restorePoints === 3);

$t = new FakeT();
$t->queue = [bad(), okr(['total' => 1, 'rows' => [['job_name' => 'VM-Q', 'job_type' => 'Backup', 'job_status' => 'Successful', 'start_time' => (time() - 60) * 1000]]])];
$r = (new VinchinSource(new Client('h', $t, 'K'), false, fn() => ['VM-Q']))->fetch();
check('items auth error falls back to history', count($r) === 1);

$t = new FakeT();
$t->queue = [bad(), bad(), bad()];
$e = null;
try {
    (new VinchinSource(new Client('h', $t, 'K'), false, fn() => ['VM-Q']))->fetch();
} catch (\RuntimeException $x) {
    $e = $x;
}
check('both fail throws with previous', $e !== null && $e->getPrevious() instanceof \RuntimeException && str_contains($e->getMessage(), 'job history also failed'));

$t = new FakeT();
$t->queue = [bad()];
$e = null;
try {
    (new VinchinSource(new Client('h', $t, 'K'), false, fn() => []))->fetch();
} catch (\RuntimeException $x) {
    $e = $x;
}
check('empty vmNames after items failure throws', $e !== null && str_contains($e->getMessage(), 'Computer names') && count($t->calls) === 1);

// registry
$conn = ['type' => 'vinchin', 'host' => 'h', 'auth_mode' => 'api_key', 'api_key' => 'ENC', 'username' => '', 'password' => '', 'verify_tls' => 1];
check('registry builds VinchinSource', Registry::create($conn, fn(string $s): string => $s) instanceof VinchinSource);
check('registry accepts vm-name provider', Registry::create($conn, fn(string $s): string => $s, fn() => []) instanceof VinchinSource);

// final review I3/M1: fallback marks the fetch partial; joined job names are sorted
$t = new FakeT();
$t->queue = [okr(['total' => 1, 'rows' => [['item_name' => 'VM-A', 'module_type_des' => 'Virtualization', 'last_time' => 1, 'task_name' => 'Zeta'],
    ['item_name' => 'VM-A', 'module_type_des' => 'Virtualization', 'last_time' => 2, 'task_name' => 'Alpha']]])];
$src = new VinchinSource(new Client('h', $t, 'K'), false, fn() => ['VM-A']);
$r = $src->fetch();
check('items fetch is not partial', $src->lastFetchWasPartial() === false);
check('merged job names sorted', $r[0]->jobName === 'Alpha, Zeta');
$t = new FakeT();
$t->queue = [bad(), okr(['total' => 1, 'rows' => [['job_name' => 'nightly VM-Q', 'job_type' => 'Backup', 'job_status' => 'Successful', 'start_time' => (time() - 60) * 1000]]])];
$src = new VinchinSource(new Client('h', $t, 'K'), false, fn() => ['VM-Q']);
$src->fetch();
check('history fallback marks the fetch partial', $src->lastFetchWasPartial() === true);

// VM sample 2026-11-02: Vinchin sends "ip": "--" when it has no address
$r = ItemMapper::map([['item_name' => 'VM-TEST-02', 'module_type_des' => 'Virtualization', 'ip' => '--', 'last_time' => '2026-10-23 00:06:06']]);
check('ip "--" is treated as empty', $r[0]->ip === '');
$r = ItemMapper::map([['item_name' => 'x', 'item_uuid' => 'u1', 'module_type_des' => 'Database', 'ip' => ' - ']]);
check('ip "-" is treated as empty (non-VM too)', $r[0]->ip === '');
$r = ItemMapper::map([['item_name' => 'VM-B', 'module_type_des' => 'Virtualization', 'ip' => '10.0.0.9']]);
check('a real ip is kept', $r[0]->ip === '10.0.0.9');

// schedules (rc6): fetch reads each job's time_strategy; job names are not trusted
$t = new FakeT();
$t->queue = [
    okr(['total' => 2, 'rows' => [
        ['item_name' => 'VM-A', 'module_type_des' => 'Virtualization', 'last_time' => 1761600000, 'task_name' => 'VM BACKUP_A (WEEKLY)'],
        ['item_name' => 'VM-B', 'module_type_des' => 'Virtualization', 'last_time' => 1761600000, 'task_name' => 'JOB-B'],
    ]]),
    okr(['total' => 3, 'rows' => [
        ['job_name' => 'VM BACKUP_A (WEEKLY)', 'job_uuid' => 'ua'],
        ['job_name' => 'UNRELATED RESTORE', 'job_uuid' => 'ux'],
        ['job_name' => 'JOB-B', 'job_uuid' => 'ub'],
    ]]),
    okr(['time_strategy' => [['mode' => 1, 'type' => 2, 'frequency' => 2, 'days' => [5]]]]),
    okr(['time_strategy' => [['type' => 9]]]),
];
$src = new VinchinSource(new Client('h', $t, 'K'), false, fn() => []);
$r = $src->fetch();
$byName = [];
foreach ($r as $o) {
    $byName[$o->name] = $o;
}
check('schedules: two-week job gives 336 h', ($byName['VM-A']->scheduleHours ?? null) === 336);
check('schedules: unreadable strategy stays unknown', array_key_exists('VM-B', $byName) && $byName['VM-B']->scheduleHours === null);
check('schedules: job list is GET /jobs', $t->calls[1]['method'] === 'GET' && str_contains($t->calls[1]['url'], '/api/v1/jobs?'));
check('schedules: details only for jobs the objects name', count(array_filter($t->calls, static fn(array $c): bool => str_contains($c['url'], '/api/v1/jobs/'))) === 2
    &&str_contains($t->calls[2]['url'], '/jobs/ua?') && str_contains($t->calls[3]['url'], '/jobs/ub?'));
check('schedules: the unreadable one is reported, naming the job', count($src->scheduleErrors()) === 1 && str_contains($src->scheduleErrors()[0], 'JOB-B'));

$t = new FakeT();
$t->queue = [okr(['total' => 1, 'rows' => [['item_name' => 'VM-A', 'module_type_des' => 'Virtualization', 'last_time' => 1761600000, 'task_name' => 'J']]]), bad()];
$src = new VinchinSource(new Client('h', $t, 'K'), false, fn() => []);
$r = $src->fetch();
check('schedules: refused job list keeps the objects, schedule unknown', count($r) === 1 && $r[0]->scheduleHours === null);
check('schedules: refused job list is one error line, no key', count($src->scheduleErrors()) === 1 && !str_contains($src->scheduleErrors()[0], 'K'));

// 0.5.1-rc2 (VM 2026-11-12): a database/file item and its tape copy share item_uuid; each is its own row.
$pair = ItemMapper::map([
    ['item_name' => 'DB-X(192.0.2.10)', 'item_uuid' => 'u1', 'module_type_des' => 'File', 'task_type' => 17, 'task_type_des' => 'Copy',
        'task_name' => 'WEEKLY COPY X', 'last_time' => '2026-05-22 01:00:15', 'point_num' => 249, 'data_size' => '688.52GB'],
    ['item_name' => 'DB-X(192.0.2.10)', 'item_uuid' => 'u1', 'module_type_des' => 'File', 'task_type' => 1, 'task_type_des' => ' Backup',
        'task_name' => 'FILE BACKUP X', 'last_time' => '2026-05-22 01:00:15', 'point_num' => 168, 'data_size' => '295.2GB'],
    ['item_name' => 'DB-Y', 'item_uuid' => 'u2', 'module_type_des' => 'Database', 'task_type' => 1, 'task_type_des' => 'Backup', 'task_name' => 'JOB-1'],
    ['item_name' => 'DB-Y', 'item_uuid' => 'u2', 'module_type_des' => 'Database', 'task_type' => 1, 'task_type_des' => 'Backup', 'task_name' => 'JOB-2'],
]);
$byKey = [];
foreach ($pair as $o) {
    $byKey[$o->sourceKey] = $o;
}
check('pair: backup keeps the bare item uuid (pins and stored rows stay)', isset($byKey['u1']) && $byKey['u1']->jobName === 'FILE BACKUP X' && $byKey['u1']->restorePoints === 168);
check('pair: copy gets its own key with the job', isset($byKey['u1|WEEKLY COPY X']) && $byKey['u1|WEEKLY COPY X']->restorePoints === 249);
check('pair: job type Backup / Copy', $byKey['u1']->jobType === 'Backup' && $byKey['u1|WEEKLY COPY X']->jobType === 'Copy');
check('pair: a second backup job of the same item never overwrites the first', count($pair) === 4 && isset($byKey['u2'], $byKey['u2|JOB-2']));
$vmTypes = ItemMapper::map([
    ['item_name' => 'VM-T', 'module_type_des' => 'Virtualization', 'task_type_des' => 'Copy', 'task_name' => 'C'],
    ['item_name' => 'VM-T', 'module_type_des' => 'Virtualization', 'task_type_des' => 'Backup', 'task_name' => 'B'],
]);
check('vm: job types merged, sorted', count($vmTypes) === 1 && $vmTypes[0]->jobType === 'Backup, Copy');
check('job type label from the code when the text is missing', ItemMapper::map([['item_name' => 'Z', 'item_uuid' => 'z', 'module_type_des' => 'Database', 'task_type' => 17]])[0]->jobType === 'Copy');

// Storage per row (0.5.1-rc2): GET /storages, then items/list filtered by each storage_uuid.
$items = [
    ['item_name' => 'DB-X', 'item_uuid' => 'u1', 'module_type_des' => 'Database', 'task_type' => 1, 'task_type_des' => 'Backup', 'task_name' => 'B1', 'last_time' => 1761600000],
    ['item_name' => 'DB-X', 'item_uuid' => 'u1', 'module_type_des' => 'Database', 'task_type' => 17, 'task_type_des' => 'Copy', 'task_name' => 'C1', 'last_time' => 1761600000],
    ['item_name' => 'VM-S', 'module_type_des' => 'Virtualization', 'task_type' => 1, 'task_type_des' => 'Backup', 'task_name' => 'B2', 'last_time' => 1761600000],
    ['item_name' => 'DB-Z', 'item_uuid' => 'u9', 'module_type_des' => 'Database', 'task_type' => 17, 'task_type_des' => 'Copy', 'task_name' => 'C9', 'last_time' => 1761600000],
];
$t = new FakeT();
$t->queue = [
    okr(['total' => 4, 'rows' => $items]),
    okr(['total' => 0, 'rows' => []]),
    okr(['total' => 3, 'rows' => [
        ['storage_uuid' => 's1', 'storage_nickname' => 'NFS-ONE', 'storage_type' => 6],
        ['storage_uuid' => 's2', 'storage_nickname' => 'TAPE-ONE', 'storage_type' => 10],
        ['storage_uuid' => 's3', 'storage_nickname' => 'ODD', 'storage_type' => 99],
    ]]),
    okr(['total' => 2, 'rows' => [$items[0], $items[2]]]),
    okr(['total' => 1, 'rows' => [$items[1]]]),
    okr(['total' => 1, 'rows' => [$items[2]]]),
    okr(['total' => 1, 'rows' => [['group_name' => 'TAPE-GROUP', 'job_name' => 'C9']]]),
];
$src = new VinchinSource(new Client('h', $t, 'K'), false, fn() => []);
$st = [];
foreach ($src->fetch() as $o) {
    $st[$o->sourceKey] = $o->storage;
}
check('storage: backup row on its NFS storage', ($st['u1'] ?? null) === 'NFS-ONE (NFS)');
check('storage: copy row on its tape', ($st['u1|C1'] ?? null) === 'TAPE-ONE (Tape)');
check('storage: VM on several storages lists each, sorted', ($st['VM-S'] ?? null) === 'NFS-ONE (NFS), ODD (Storage type 99)');
check('storage: copy job found only in the tape job list gets its tape group', ($st['u9|C9'] ?? null) === 'TAPE-GROUP (Tape)');
$storageCalls = array_values(array_filter($t->calls, static fn(array $c): bool => str_contains($c['url'], '/backup_data/items/list')));
check('storage: items/list asked once per storage, filtered by its uuid', count($storageCalls) === 4
    && (json_decode((string) $storageCalls[1]['body'], true)['storage_uuid'] ?? null) === ['s1']);
check('storage: no error when all reads worked', $src->storageErrors() === []);

$t = new FakeT();
$t->queue = [okr(['total' => 1, 'rows' => [$items[0]]]), okr(['total' => 0, 'rows' => []]), bad()];
$src = new VinchinSource(new Client('h', $t, 'K'), false, fn() => []);
$r = $src->fetch();
check('storage: refused storage list keeps the objects, storage empty', count($r) === 1 && $r[0]->storage === '');
check('storage: refused storage list is reported, no key', count($src->storageErrors()) === 1 && !str_contains($src->storageErrors()[0], 'K'));

done();
