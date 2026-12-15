<?php

require __DIR__ . '/bootstrap.php';

foreach ([
    'Source/BackupObject', 'Source/BackupSource', 'Source/ProbeableSource', 'Source/AuditProbeableSource', 'Source/RunHistorySource', 'Source/AuditSource',
    'Source/PartialFetch', 'Source/Registry', 'Source/VerifyingSource', 'Source/VerificationRunSource',
    'Vinchin/Signer', 'Http/Transport', 'Http/CurlTransport', 'Vinchin/Client',
    'Vinchin/ItemMapper', 'Vinchin/JobHistoryMapper', 'Vinchin/ScheduleMapper', 'Source/Event', 'Source/Target', 'Vinchin/EventMapper', 'Vinchin/VerifyReport', 'Vinchin/VinchinSource',
    'Matching/AssetLookup', 'Matching/Matcher', 'Rpo', 'Probe',
] as $f) {
    require BI_ROOT . "/src/$f.php";
}

use GlpiPlugin\Backupinfo\Probe;
use GlpiPlugin\Backupinfo\Source\AuditProbeableSource;
use GlpiPlugin\Backupinfo\Source\BackupSource;
use GlpiPlugin\Backupinfo\Vinchin\Client;
use GlpiPlugin\Backupinfo\Http\Transport;
use GlpiPlugin\Backupinfo\Vinchin\VinchinSource;

require __DIR__ . '/fakes.php';

$full = static function (): RouteT {
    $t = new RouteT();
    $t->routes = [
        'POST /backup_data/items/list' => [rows([['item_name' => 'VM-A', 'module_type_des' => 'Virtualization', 'timepoint_uuid' => 'tp-1', 'task_name' => 'J-A']])],
        'GET /jobs/history'            => [rows([['history_uuid' => 'uuid-1', 'job_name' => 'J-A', 'job_status' => 'Failure', 'job_status_value' => 4]]),
            rows([['history_uuid' => 'uuid-2', 'job_type' => 'Backup'], ['history_uuid' => 'vh-9', 'job_uuid' => 45, 'job_name' => 'VERIFY-A', 'job_type' => 'Data Verification']])],
        'GET /jobs/history/vh-9'       => [okd(['list' => [['vm_name' => 'VM-A', 'task_status' => 'Completed']]])],
        'GET /verification/job/task-a/object_list' => [rows([['object_name' => 'VM-A', 'screen_flag_des' => 'Completed', 'current_timepoint' => '2026-12-07 01:02:00']])],
        'GET /verification/job/report' => [okd(['report' => '<html><body><h1>Data Verification Job</h1><p>Status: success</p><img src="data:image/png;base64,QUJDRA=="></body></html>']),
            okd(['report' => '<html><body><p>Time: -- [Unknown]</p><p>Job Status: success</p><p>Total Objects: 0</p></body></html>'])],
        'GET /jobs/history/uuid-1'     => [okd(['list' => [['vm_name' => 'VM-A', 'task_status' => 'Failed']]])],
        'GET /alarm/job'               => [rows([['alarm_id' => 1, 'alarm_level' => 3, 'content' => 'backup failed']])],
        'GET /alarm/system'            => [rows([['alarm_id' => 2]])],
        'GET /logs/job'                => [rows([['id' => 3]])],
        'GET /logs/system'             => [rows([['id' => 4, 'create_user' => 'admin', 'password' => 'p']])],
        'GET /backupmanager/report/vm' => [rows([['vm_name' => 'VM-A', 'backup_status' => 1]])],
        'GET /industry/report'         => [rows([['report_uuid' => 'r1']])],
        'GET /backupmanager/report/storage' => [rows([['storage_name' => 'Local Disk 1', 'storage_type' => 'Local disk', 'total' => 100, 'used' => 90]])],
        'GET /storages'                => [rows([['name' => 'NAS-1']])],
        'GET /tapes/job'               => [rows([['job_name' => 'TAPE-1', 'target_tape_group' => 'G1']])],
        'GET /tapes'                   => [rows([['tape_name' => 'T001']])],
        'GET /backup_data/verify_history' => [rows([['timepoint' => '2026-11-01', 'integrity_check_status' => 1]])],
        'GET /backup_data/virus_history'  => [rows([['status' => 1, 'virus_file_num' => 0]])],
        'GET /jobs'                    => [rows([['job_name' => 'VERIFY-A1', 'job_uuid' => 'task-a1'], ['job_name' => 'VERIFY-A', 'job_uuid' => 'task-a']]),
            rows([['job_name' => 'J-A', 'job_uuid' => 'ua', 'job_type' => 'Backup'], ['job_name' => 'COPY-1', 'job_uuid' => 'uc', 'job_type' => 'Backup Copy']])],
        'GET /copy/job/history'        => [rows([['status' => 'ok']])],
    ];
    return $t;
};

// --- every audit endpoint is sampled once, read-only, one page
$t = $full();
$s = (new VinchinSource(new Client('h', $t, 'K'), false, fn () => []))->probeAudit(5, 'VM-A');
$expected = [
    'failed runs (/jobs/history, job_status 4)', '/jobs/history/{uuid}', '/alarm/job', '/alarm/system', 'alarm status filter (/alarm/system)', '/logs/job', '/logs/system',
    '/backupmanager/report/vm', '/industry/report',
    '/backupmanager/report/storage', '/storages', '/tapes/job', '/tapes', '/backup_data/verify_history', '/backup_data/virus_history',
    'verification run (/jobs/history, newest Data Verification)', '/jobs/history/{uuid} (verification run)', '/verification/job/{uuid}/object_list',
    '/verification/job/report (history_id = job_uuid, summarized)', '/verification/job/report (history_id = history_uuid, summarized)', '/copy/job/history',
];
check('audit: every endpoint has a raw sample', array_keys($s['raw']) === $expected, json_encode(array_keys($s['raw'])));
check('audit: no errors', $s['errors'] === [], json_encode($s['errors']));
check('audit: read-only (GET only, plus the items list POST)', array_filter($t->calls, static fn ($c) => $c['method'] !== 'GET'
    && !str_contains($c['url'], '/backup_data/items/list')) === []);

$failed = query($t->to('GET', '/jobs/history')[0]['url']);
check('failed runs: job_status 4, newest first, keyword, one page of 5',
    ($failed['job_status'] ?? '') === '4' && ($failed['sort'] ?? '') === 'start_time' && ($failed['order'] ?? '') === 'desc'
    && ($failed['search'] ?? '') === 'VM-A' && ($failed['limit'] ?? '') === '5' && ($failed['offset'] ?? '') === '0');
$alarm = query($t->to('GET', '/alarm/job')[0]['url']);
check('job alarms: sort alarm_time desc (required by the API)', ($alarm['sort'] ?? '') === 'alarm_time' && ($alarm['order'] ?? '') === 'desc');
$jl = query($t->to('GET', '/logs/job')[0]['url']);
check('job logs: sort op_time desc', ($jl['sort'] ?? '') === 'op_time' && ($jl['order'] ?? '') === 'desc');
check('verify history: timepoint of the sampled item', (query($t->to('GET', '/backup_data/verify_history')[0]['url'])['timepoint_uuid'] ?? '') === 'tp-1');
check('virus history: same timepoint', (query($t->to('GET', '/backup_data/virus_history')[0]['url'])['timepoint_uuid'] ?? '') === 'tp-1');
check('copy history: task_uuid of a copy/replica job from the job list', (query($t->to('GET', '/copy/job/history')[0]['url'])['task_uuid'] ?? '') === 'uc');
check('raw rows kept as returned', ($s['raw']['/alarm/job'][0]['content'] ?? '') === 'backup failed');

// Probe::runAudit masks credentials like the normal probe
$p = Probe::fromAuditSource((new VinchinSource(new Client('h', $full(), 'K'), false, fn () => [])), 5, '');
check('Probe audit: credential keys masked', ($p['raw']['/logs/system'][0]['password'] ?? '') === '***' && ($p['raw']['/logs/system'][0]['create_user'] ?? '') === 'admin');

// --- one refused endpoint is one error line; the others still run
$t = $full();
unset($t->routes['GET /alarm/system']);
$s = (new VinchinSource(new Client('h', $t, 'K'), false, fn () => []))->probeAudit(5, '');
check('refused endpoint: one error line naming it, others kept', count($s['errors']) === 1 && str_contains($s['errors'][0], '/alarm/system')
    && !isset($s['raw']['/alarm/system']) && isset($s['raw']['/logs/job']));
check('refused endpoint: error carries no key', !str_contains($s['errors'][0], 'K'));

// --- system log sort field is undocumented: second guess tried before giving up
$t = $full();
$t->routes['GET /logs/system'] = [['status' => 200, 'headers' => [], 'body' => json_encode(['success' => false, 'code' => 1, 'message' => 'bad sort'])], rows([['id' => 9]])];
$s = (new VinchinSource(new Client('h', $t, 'K'), false, fn () => []))->probeAudit(5, '');
$tries = array_map(static fn ($c) => query($c['url'])['sort'] ?? '', $t->to('GET', '/logs/system'));
check('system log: create_time, then op_time', $tries === ['create_time', 'op_time'] && ($s['raw']['/logs/system'][0]['id'] ?? 0) === 9);

// --- no timepoint, no copy job: said so, nothing called
$t = $full();
$t->routes['POST /backup_data/items/list'] = [rows([])];
$t->routes['GET /jobs'][1] = rows([['job_name' => 'J-A', 'job_uuid' => 'ua', 'job_type' => 'Backup']]);
$s = (new VinchinSource(new Client('h', $t, 'K'), false, fn () => []))->probeAudit(5, '');
check('no restore point in the sample: verify/virus skipped with a note', $t->to('GET', '/backup_data/verify_history') === []
    && in_array('/backup_data/verify_history: skipped, no restore point (timepoint_uuid) in the sample', $s['errors'], true));
check('no copy job: copy history skipped with a note', $t->to('GET', '/copy/job/history') === []
    && in_array('/copy/job/history: skipped, no copy or replica job in the job list', $s['errors'], true));

// --- login mode: a failed login stops everything, one line
$t = new RouteT();
$s = (new VinchinSource(new Client('h', $t, '', 'u', 'p'), true, fn () => []))->probeAudit(5, '');
check('failed login: one error, no samples', count($s['errors']) === 1 && str_starts_with($s['errors'][0], 'login') && $s['raw'] === []);

// --- verification report (0.6.0 restore evidence probe)
$t = $full();
$s = (new VinchinSource(new Client('h', $t, 'K'), false, fn () => []))->probeAudit(5, 'VM-A');
$rep = $s['raw']['/verification/job/report (history_id = job_uuid, summarized)'][0] ?? [];
check('verify report: newest Data Verification run picked, not the backup run', ($s['raw']['verification run (/jobs/history, newest Data Verification)'][0]['history_uuid'] ?? '') === 'vh-9');
$vq = query($t->to('GET', '/jobs/history')[1]['url']);
check('verify report: run search keeps the keyword, newest first', ($vq['search'] ?? '') === 'VM-A' && ($vq['sort'] ?? '') === 'start_time' && ($vq['order'] ?? '') === 'desc');
$rq = query($t->to('GET', '/verification/job/report')[0]['url']);
check('verify report: history_id = the numeric job_uuid of the run first, send_flag never sent', ($rq['history_id'] ?? '') === '45' && !array_key_exists('send_flag', $rq));
check('verify report: never POSTed (POST mails the report)', $t->to('POST', '/verification/job/report') === []);
check('verify report: summarized, image is embedded data', ($rep['images'] ?? 0) === 1 && ($rep['image_sources'][0]['kind'] ?? '') === 'data'
    && ($rep['image_sources'][0]['bytes'] ?? 0) === 4 && str_contains($rep['text_excerpt'] ?? '', 'Data Verification Job'));
check('verify report: the data URI is not echoed whole', !str_contains($rep['html_excerpt'] ?? '', 'QUJDRA=='));
check('verify report: object list of the verification job', ($s['raw']['/verification/job/{uuid}/object_list'][0]['object_name'] ?? '') === 'VM-A'
    && (query($t->to('GET', '/verification/job/task-a/object_list')[0]['url'])['sort'] ?? '') === 'object_name');
check('verify report: object list task uuid looked up by the exact job name, never the run number',
    (query($t->to('GET', '/jobs')[0]['url'])['search'] ?? '') === 'VERIFY-A' && $t->to('GET', '/verification/job/45/object_list') === []);
$empty = $s['raw']['/verification/job/report (history_id = history_uuid, summarized)'][0] ?? [];
check('verify report: every id candidate gets its own card', array_map(static fn ($c) => query($c['url'])['history_id'] ?? '', $t->to('GET', '/verification/job/report')) === ['45', 'vh-9']);
check('verify report: blank template flagged empty, the real one not', ($empty['empty'] ?? null) === true && ($rep['empty'] ?? null) === false);

// job_uuid refused, history_uuid answers
$t = $full();
$t->routes['GET /jobs/history'][1] = rows([['history_uuid' => 'vh-9', 'id' => 77, 'job_uuid' => 'vj-1', 'job_type' => 'Data Verification']]);
$t->routes['GET /verification/job/report'] = [['status' => 200, 'headers' => [], 'body' => json_encode(['success' => false, 'code' => 400, 'message' => 'bad id'])], okd(['report' => '<p>ok</p>']), okd(['report' => '<p>ok</p>'])];
$s = (new VinchinSource(new Client('h', $t, 'K'), false, fn () => []))->probeAudit(5, '');
check('verify report: a refused id is an error line, the next ids still tried, label says which', isset($s['raw']['/verification/job/report (history_id = history_uuid, summarized)'])
    && isset($s['raw']['/verification/job/report (history_id = id, summarized)']) && !isset($s['raw']['/verification/job/report (history_id = job_uuid, summarized)'])
    && in_array('/verification/job/report: history_id = job_uuid: /verification/job/report: code 400 bad id', $s['errors'], true)
    && array_map(static fn ($c) => query($c['url'])['history_id'] ?? '', $t->to('GET', '/verification/job/report')) === ['vj-1', 'vh-9', '77']);

// verification run older than the newest runs: found through the job list, then its job_name history
$t = $full();
$t->routes['GET /jobs/history'][1] = rows([['history_uuid' => 'uuid-2', 'job_type' => ' Backup']]);
$t->routes['GET /jobs/history'][] = rows([['job_uuid' => 46, 'history_uuid' => 'vh-b', 'job_name' => 'VERIFY-B', 'job_type' => ' Backup']]);
$t->routes['GET /jobs'] = [
    rows([['job_name' => 'J-A', 'job_uuid' => 'ua', 'job_type' => ' Backup'], ['job_name' => 'VERIFY-B', 'job_uuid' => 'task-b', 'job_type' => '', 'business_type' => ['value' => 9, 'text' => 'Data Verification']]]),
    rows([['job_name' => 'COPY-1', 'job_uuid' => 'uc', 'job_type' => 'Backup Copy']]),
];
$t->routes['GET /jobs/history/vh-b'] = [okd(['list' => []])];
$t->routes['GET /verification/job/task-b/object_list'] = [rows([['object_name' => 'VM-B']])];
$s = (new VinchinSource(new Client('h', $t, 'K'), false, fn () => []))->probeAudit(5, '');
$jq = query($t->to('GET', '/jobs/history')[2]['url'] ?? '');
check('verify report: job list finds the verification job (business_type text)', ($s['raw']['verification jobs (/jobs)'][0]['job_name'] ?? '') === 'VERIFY-B');
check('verify report: its newest run via job_name, newest first', ($jq['job_name'] ?? '') === 'VERIFY-B' && ($jq['order'] ?? '') === 'desc'
    && ($s['raw']['verification run (/jobs/history, newest Data Verification)'][0]['history_uuid'] ?? '') === 'vh-b');
check('verify report: object list uses the job list task uuid', ($s['raw']['/verification/job/{uuid}/object_list'][0]['object_name'] ?? '') === 'VM-B');
check('verify report: report asked with the run numeric job_uuid', (query($t->to('GET', '/verification/job/report')[0]['url'] ?? '')['history_id'] ?? '') === '46');

// no verification run: one note, report never called
$t = $full();
$t->routes['GET /jobs/history'][1] = rows([['history_uuid' => 'uuid-2', 'job_type' => 'Backup']]);
$s = (new VinchinSource(new Client('h', $t, 'K'), false, fn () => []))->probeAudit(5, 'X');
check('verify report: no verification run -> skipped with a note', $t->to('GET', '/verification/job/report') === []
    && in_array('/verification/job/report: skipped, no Data Verification run in the newest 1 runs matching "X", and none found through the job list', $s['errors'], true));

// --- alarm status filter (0.6.0-rc8): one page per guess, totals and statuses, refusals noted
$t = $full();
$al = static fn (int $total, array $st): array => okd(['total' => $total, 'rows' => array_map(static fn ($s) => ['alarm_id' => 1, 'solved_des' => $s], $st)]);
$t->routes['GET /alarm/system'] = [rows([['alarm_id' => 2]]), $al(900, ['Pending', 'Solved']), $al(700, ['Pending', 'Pending']),
    ['status' => 200, 'headers' => [], 'body' => json_encode(['success' => false, 'code' => 400, 'message' => 'bad param'])]];
$s = (new VinchinSource(new Client('h', $t, 'K'), false, fn () => []))->probeAudit(5, '');
$card = $s['raw']['alarm status filter (/alarm/system)'] ?? [];
check('alarm filter: baseline then every guess, GET only', array_column($card, 'filter') === ['(none)', 'solved=0', 'solved=1', 'is_solved=0', 'solved_status=0', 'status=0']
    && $t->to('POST', '/alarm/system') === []);
check('alarm filter: totals and statuses per guess', ($card[0]['total'] ?? 0) === 900 && ($card[0]['statuses_in_first_50'] ?? []) === ['Pending' => 1, 'Solved' => 1]
    && ($card[1]['total'] ?? 0) === 700 && ($card[1]['statuses_in_first_50'] ?? []) === ['Pending' => 2]);
check('alarm filter: refused guess noted on the card, not an error line', isset($card[2]['refused']) && !array_filter($s['errors'], static fn ($e) => str_contains($e, 'bad param')));
$fq = query($t->to('GET', '/alarm/system')[2]['url'] ?? '');
check('alarm filter: newest first, one page of 50', ($fq['solved'] ?? '') === '0' && ($fq['sort'] ?? '') === 'alarm_time' && ($fq['limit'] ?? '') === '50');

// VerifyReport alone
use GlpiPlugin\Backupinfo\Vinchin\VerifyReport;
check('VerifyReport::html: string or {report}', VerifyReport::html('<p>a</p>') === '<p>a</p>' && VerifyReport::html(['report' => 'b']) === 'b' && VerifyReport::html(null) === '');
$sum = VerifyReport::summarize('<style>.x{}</style><img src=\'https://backup.example/img/shot.png?t=1\'><div style="background:url(data:image/jpeg;base64,AAAA)">T&amp;C</div>');
check('VerifyReport: url image without query, css data image', ($sum['image_sources'][0] ?? []) === ['kind' => 'url', 'scheme' => 'https', 'host' => 'backup.example', 'path' => '/img/shot.png']
    && ($sum['image_sources'][1]['kind'] ?? '') === 'data' && ($sum['image_sources'][1]['in'] ?? '') === 'css' && $sum['images'] === 2);
check('VerifyReport: text excerpt drops style, decodes entities', $sum['text_excerpt'] === 'T&C');
check('VerifyReport::isEmpty: blank template (no objects, unknown time)', VerifyReport::isEmpty('Time: -- [Unknown] Job Status: success Total Objects: 0 Success: 0')
    && VerifyReport::isEmpty('Total Objects 0') && VerifyReport::isEmpty('Time: -- [ Unknown ]'));
check('VerifyReport::isEmpty: a real report is not empty', !VerifyReport::isEmpty('Time: 2026-12-04 14:26:26 Total Objects: 1 Success: 1')
    && !VerifyReport::isEmpty('Total Objects: 10') && !VerifyReport::isEmpty(''));

// --- page wiring
$page = (string) file_get_contents(BI_ROOT . '/front/probe.php');
check('page: audit button', str_contains($page, "'name' => 'probe_audit'"));
check('page: audit runs Probe::runAudit', str_contains($page, 'Probe::runAudit('));
check('page: still writes nothing', !preg_match('/->(add|update|delete)\(|setConfigurationValues|FieldsBridge|ObjectStore|doQuery/', $page));
check('interface: a source without audit probe says so', !(new \ReflectionClass(BackupSource::class))->implementsInterface(AuditProbeableSource::class));

done();
