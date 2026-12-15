<?php

// 0.6.0-rc7: Data Verification runs -> restore tests with a PDF of the report. Fake data only.

require __DIR__ . '/bootstrap.php';

foreach ([
    'Text', 'Source/BackupObject', 'Source/Run', 'Source/BackupSource', 'Source/ProbeableSource',
    'Source/AuditProbeableSource', 'Source/RunHistorySource', 'Source/AuditSource', 'Source/PartialFetch',
    'Vinchin/Signer', 'Http/Transport', 'Vinchin/Client', 'Vinchin/ItemMapper', 'Vinchin/JobHistoryMapper',
    'Source/VerifyingSource', 'Source/VerificationRunSource',
    'Vinchin/ScheduleMapper', 'Vinchin/RunMapper', 'Source/Event', 'Source/Target', 'Vinchin/EventMapper', 'Vinchin/VinchinSource',
    'Sync/VerifyImport', 'Vinchin/VerifyMapper', 'Vinchin/VerifyReport', 'Vinchin/VerifyRunMapper', 'RestoreEvidencePdf',
] as $f) {
    require_once BI_ROOT . "/src/$f.php";
}

use GlpiPlugin\Backupinfo\RestoreEvidencePdf;
use GlpiPlugin\Backupinfo\Source\VerificationRunSource;
use GlpiPlugin\Backupinfo\Sync\VerifyImport;
use GlpiPlugin\Backupinfo\Vinchin\Client;
use GlpiPlugin\Backupinfo\Vinchin\VerifyReport;
use GlpiPlugin\Backupinfo\Vinchin\VerifyRunMapper;
use GlpiPlugin\Backupinfo\Vinchin\VinchinSource;

require __DIR__ . '/fakes.php';

$read = static fn (string $rel): string => (string) @file_get_contents(BI_ROOT . '/' . $rel);

$jpeg = "\xFF\xD8\xFF\xE0" . str_repeat('J', 40);
$png  = "\x89PNG\r\n\x1A\n" . str_repeat('P', 20);
$pair = static fn (string $l, string $v): string => '<p><span>' . $l . '</span><span>' . $v . '</span></p>';
// Shaped like the VM report of 2026-12-10 (labels and order), names and values made up.
$report = '<html><head><style>.content-list p {margin:8px 0}</style></head><body><div class="vinbox">'
    . '<img src="https://vendor.example/res/img/email/logo-mini.png">'
    . '<h1>Data Verification Job</h1><p>Report generation Time: 2026-11-20 10:30:00</p>'
    . '<div>VERIFY-JOB-A[Verification]</div>'
    . $pair('Job Status:', 'success') . $pair('Total Objects:', '2') . $pair('Successful Count:', '1')
    . $pair('Start Time:', '2026-11-20 10:00:00') . $pair('End Time:', '2026-11-20 10:30:00') . $pair('Running Time:', '00:30:00')
    . '<h2>Verification List</h2>'
    . '<div class="content-list">' . $pair('Verification Object:', 'VM-ALPHA') . $pair('Job Name :', 'BACKUP JOB-A(DAILY&amp;WEEKLY)')
    . $pair('Job Type :', 'Virtualization Backup') . $pair('Status:', 'Completed') . $pair('Integrity Check:', 'Skip') . $pair('Virus Scan:', 'Skip')
    . $pair('Time Point :', '2026-11-20 01:00:00(Incremental Backup)') . $pair('Screenshot:', 'Completed') . $pair('Start Time:', '2026-11-20 10:02:00')
    . $pair('Network Verification:', 'Completed') . $pair('End Time:', '2026-11-20 10:12:00') . $pair('Heartbeat Test:', 'Completed')
    . $pair('Number of Infected Files:', '0') . '</div>'
    . '<div class="content-list">' . $pair('Verification Object:', 'VM-BETA') . $pair('Status:', 'Failed') . $pair('Screenshot:', 'Failed')
    . $pair('Network Verification:', 'Completed') . $pair('End Time:', '2026-11-20 10:28:00') . '</div>'
    . '<div class="content-list">' . $pair('Verification Object:', 'VM-OTHER') . $pair('Status:', 'Completed') . '</div>'
    . '<h2>Verification Screenshots</h2>'
    . '<img src="data:image/jpeg;base64,' . base64_encode($jpeg) . '"><img src="data:image/png;base64,' . base64_encode($png) . '">'
    . '<img src="data:image/jpeg;base64,' . base64_encode('not an image') . '">'
    . '<p>Footer: please click here：https://backup.example</p></div></body></html>';

// --- VerifyReport::parse
$p = VerifyReport::parse($report);
check('parse: not empty', $p['empty'] === false);
check('parse: run summary by label', ($p['summary']['Job Status'] ?? '') === 'success' && ($p['summary']['Total Objects'] ?? '') === '2'
    && ($p['summary']['End Time'] ?? '') === '2026-11-20 10:30:00' && ($p['summary']['Report Generation Time'] ?? '') === '2026-11-20 10:30:00', json_encode($p['summary']));
check('parse: three objects, in order', array_column($p['objects'], 'name') === ['VM-ALPHA', 'VM-BETA', 'VM-OTHER'], json_encode($p['objects']));
$a = $p['objects'][0]['fields'] ?? [];
check('parse: object fields, "Job Name :" label, entity decoded', ($a['Job Name'] ?? '') === 'BACKUP JOB-A(DAILY&WEEKLY)' && ($a['Screenshot'] ?? '') === 'Completed'
    && ($a['Time Point'] ?? '') === '2026-11-20 01:00:00(Incremental Backup)' && ($a['End Time'] ?? '') === '2026-11-20 10:12:00', json_encode($a));
check('parse: object start/end not mixed into the summary', ($p['summary']['Start Time'] ?? '') === '2026-11-20 10:00:00');
check('parse: footer text and unknown labels ignored', !isset($p['summary']['Footer']) && !isset($a['Footer']));
check('parse: JPEG and PNG screenshots decoded, a fake image and the linked logo dropped', count($p['screenshots']) === 2
    && $p['screenshots'][0] === ['type' => 'image/jpeg', 'data' => $jpeg] && $p['screenshots'][1]['type'] === 'image/png');
$inline = VerifyReport::parse('<p>Job Status: success</p><p>Verification List</p><p>Verification Object: VM-X</p><p>Status: Completed</p>');
check('parse: label and value in one element', ($inline['summary']['Job Status'] ?? '') === 'success' && ($inline['objects'][0]['fields']['Status'] ?? '') === 'Completed');
$blank = VerifyReport::parse('<p>Time: -- [Unknown]</p><p>Total Objects: 0</p><p>Verification List</p><p>Verification Screenshots</p>');
check('parse: blank template is empty with no objects', $blank['empty'] === true && $blank['objects'] === []);
$sum = VerifyReport::summarize($report);
check('summarize: shows what the import reads (probe)', ($sum['parsed']['objects'][0]['name'] ?? '') === 'VM-ALPHA' && ($sum['parsed']['screenshots'] ?? 0) === 2);

// --- VerifyRunMapper
$run = ['id' => '4510', 'job_name' => 'VERIFY-JOB-A', 'start' => '2026-11-20 10:00:00', 'end' => '2026-11-20 10:30:00'];
$in  = VerifyRunMapper::inputs($run, $p, ['vm-alpha' => 11, 'vm-beta' => 12]);
check('map: one input per object that is a Computer (VM-OTHER unmatched, skipped)', array_column($in, 'computers_id') === [11, 12]);
$i0 = $in[0] ?? [];
check('map: completed checks pass, Skip not counted', ($i0['result'] ?? '') === 'pass' && !str_contains($i0['comment'] ?? '', 'Integrity'));
check('map: date of the object end, method, source, ref per run and object', ($i0['date'] ?? '') === '2026-11-20' && ($i0['method'] ?? '') === 'vinchin_verify'
    && ($i0['source'] ?? '') === 'vinchin' && ($i0['source_ref'] ?? '') === 'vrun:4510:vm-alpha');
check('map: comment names job, run, checks and restore point', str_contains($i0['comment'] ?? '', 'VERIFY-JOB-A, run 4510')
    && str_contains($i0['comment'] ?? '', 'Screenshot: Completed') && str_contains($i0['comment'] ?? '', 'Time Point: 2026-11-20 01:00:00'));
check('map: failed status and screenshot with a completed network check -> partial', ($in[1]['result'] ?? '') === 'partial');
$onlyBad = ['objects' => [['name' => 'VM-ALPHA', 'fields' => ['Status' => 'Failed', 'Screenshot' => 'Failed']]], 'summary' => []];
check('map: every check failed -> fail', (VerifyRunMapper::inputs($run, $onlyBad, ['vm-alpha' => 11])[0]['result'] ?? '') === 'fail');
$noCheck = ['objects' => [['name' => 'VM-ALPHA', 'fields' => ['Status' => '--', 'Screenshot' => 'Skip']]], 'summary' => []];
check('map: no readable check -> no input', VerifyRunMapper::inputs($run, $noCheck, ['vm-alpha' => 11]) === []);
$noDate = ['objects' => [['name' => 'VM-ALPHA', 'fields' => ['Status' => 'Completed']]], 'summary' => []];
check('map: no object time -> run end date', (VerifyRunMapper::inputs($run, $noDate, ['vm-alpha' => 11])[0]['date'] ?? '') === '2026-11-20');

// --- VinchinSource: finished runs of the verification jobs
check('VinchinSource is a VerificationRunSource', (new \ReflectionClass(VinchinSource::class))->implementsInterface(VerificationRunSource::class));
$t = new RouteT();
$t->routes = [
    'GET /jobs' => [rows([['job_name' => 'BACKUP-A', 'job_uuid' => 'ta', 'job_type' => 'Backup'], ['job_name' => 'VERIFY-JOB-A', 'job_uuid' => 'tv', 'job_type' => 'Verification']])],
    'GET /jobs/history' => [rows([
        ['job_uuid' => 4600, 'job_name' => 'VERIFY-JOB-A', 'start_time' => '2026-11-21 10:00:00', 'finish_time' => '--'],
        ['job_uuid' => 4510, 'job_name' => 'VERIFY-JOB-A', 'start_time' => '2026-11-20 10:00:00', 'finish_time' => '2026-11-20 10:30:00'],
        ['job_uuid' => 'uuid-x', 'job_name' => 'VERIFY-JOB-A', 'start_time' => '2026-11-19 10:00:00', 'finish_time' => '2026-11-19 10:30:00'],
        ['job_uuid' => 4400, 'job_name' => 'VERIFY-JOB-AB', 'start_time' => '2026-11-18 10:00:00', 'finish_time' => '2026-11-18 10:30:00'],
    ])],
];
$src  = new VinchinSource(new Client('h', $t, 'K'), false, fn () => []);
$runs = $src->verificationRuns();
check('runs: only finished runs with a run number, of the exact job name', $runs['error'] === '' && array_column($runs['runs'], 'id') === ['4510'], json_encode($runs));
$hq = query($t->to('GET', '/jobs/history')[0]['url'] ?? '');
check('runs: history asked per verification job, newest first', ($hq['job_name'] ?? '') === 'VERIFY-JOB-A' && ($hq['order'] ?? '') === 'desc' && count($t->to('GET', '/jobs/history')) === 1);

$t->routes['GET /verification/job/report'] = [okd(['report' => $report])];
$ev = $src->verificationRunEvidence($runs['runs'][0], ['vm-alpha' => 11]);
$rq = query($t->to('GET', '/verification/job/report')[0]['url'] ?? '');
check('evidence: report asked with the run number, GET only, never mailed', ($rq['history_id'] ?? '') === '4510' && !array_key_exists('send_flag', $rq)
    && $t->to('POST', '/verification/job/report') === []);
check('evidence: inputs and report for the PDF', $ev['error'] === '' && $ev['empty'] === false && count($ev['inputs']) === 1
    && ($ev['report']['run_id'] ?? '') === '4510' && ($ev['report']['job_name'] ?? '') === 'VERIFY-JOB-A' && count($ev['report']['screenshots'] ?? []) === 2);
$t->routes['GET /verification/job/report'] = [okd(['report' => '<p>Time: -- [Unknown]</p><p>Total Objects: 0</p>'])];
$ev = $src->verificationRunEvidence($runs['runs'][0], ['vm-alpha' => 11]);
check('evidence: blank template -> empty, no inputs, no error', $ev['empty'] === true && $ev['inputs'] === [] && $ev['error'] === '');
$ev = $src->verificationRunEvidence($runs['runs'][0], ['vm-alpha' => 11]);
check('evidence: refused read -> error line, no throw', $ev['error'] !== '' && $ev['inputs'] === [] && !str_contains($ev['error'], 'K'));

// --- PDF text part (pure)
$html = RestoreEvidencePdf::html(['title' => 'T', 'job_name' => 'J<b>', 'run_id' => '1', 'summary' => ['Job Status' => 'success'],
    'objects' => [['name' => 'VM-<x>', 'fields' => ['Status' => 'Completed', 'Empty' => '']]], 'screenshots' => []], '2026-12-10 10:00:00');
check('pdf html: values escaped', str_contains($html, 'J&lt;b&gt;') && str_contains($html, 'VM-&lt;x&gt;') && !str_contains($html, '<b>'));
check('pdf html: summary, object fields, no empty rows, no-screenshot note', str_contains($html, 'Job Status') && str_contains($html, 'Completed')
    && !str_contains($html, '>Empty<') && str_contains($html, 'no embedded screenshot'));

// --- read-once list
$seen = VerifyImport::seen('["1:10","1:11"]');
check('seen: stored list read; bad JSON is none', $seen === ['1:10' => true, '1:11' => true] && VerifyImport::seen('{bad') === [] && VerifyImport::seen(null) === []);
$many = array_fill_keys(array_map(static fn ($i) => '1:' . $i, range(1, VerifyImport::SEEN_MAX + 5)), true);
$kept = json_decode(VerifyImport::seenValue($many), true);
check('seen: newest SEEN_MAX kept', count($kept) === VerifyImport::SEEN_MAX && $kept[0] === '1:6' && end($kept) === '1:' . (VerifyImport::SEEN_MAX + 5));

// --- cron wiring
$cron = $read('src/Cron.php');
check('cron: verification runs imported after the restore-point import', (bool) preg_match('/importVerifications\([^\n]*\n\s*self::importVerificationRuns\(/', $cron));
check('cron: mandatory Computers only', str_contains($cron, 'Policy::fromConfig()->mandatoryIds()') && str_contains($cron, 'instanceof VerificationRunSource'));
check('cron: report read once, capped per run', str_contains($cron, 'VerifyImport::REPORTS_PER_RUN') && str_contains($cron, "'verify_runs_read'"));
check('cron: PDF Document created without an item link, then linked through RestoreTest::attachDocument',
    str_contains($cron, 'RestoreEvidencePdf::write(') && str_contains($cron, "'_filename'") && !preg_match("/new \\\\Document\(\)\)->add\(\[[^\]]*'itemtype'/s", $cron)
    && str_contains($cron, 'RestoreTest::attachDocument('));
check('cron: temp file removed', str_contains($cron, '@unlink($tmp)'));
check('restore test: duplicate of another import gets the PDF instead', str_contains($cron, 'RestoreTest::findImported('));
check('cron: always logs what each step found (rc10)', str_contains($cron, "'verification runs: %d found, %d not read yet,")
    && str_contains($cron, "'verification runs: skipped, no Computer must be backed up'"));
check('cron: a run with an object not in scope yet is read again for a while (rc10)', str_contains($cron, 'VerifyImport::UNMATCHED_RETRY_S')
    && (bool) preg_match('/if \(\$unmatched === 0 \|\| \$age > VerifyImport::UNMATCHED_RETRY_S\)\s*\{\s*\$seen\[\$key\] = true;/', $cron));

done();
