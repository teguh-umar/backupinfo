<?php

// 0.6.0-rc8: repeated system alarms grouped, status followed, finding and Needs attention. Fake data only.

require __DIR__ . '/bootstrap.php';

foreach (['Vinchin/JobHistoryMapper', 'AlarmGroups', 'Source/Registry', 'AuditPage', 'Sync/EventStore', 'Sync/EventSync', 'Tickets/FindingPlan'] as $f) {
    require_once BI_ROOT . "/src/$f.php";
}

use GlpiPlugin\Backupinfo\AlarmGroups;
use GlpiPlugin\Backupinfo\AuditPage;
use GlpiPlugin\Backupinfo\Sync\EventSync;
use GlpiPlugin\Backupinfo\Tickets\FindingPlan;

$read = static fn (string $rel): string => (string) @file_get_contents(BI_ROOT . '/' . $rel);
$msg  = static fn (string $tp): string => "Failed to delete time point $tp [VirtualizationIncremental backup point],[#54]Restore point is in use, please stop corresponding job then try again.VM BACKUP_VM-ALPHA(DAILY&WEEKLY)";
$a    = static fn (string $time, string $m, string $status = 'Pending', string $level = 'Failed'): array => ['time' => $time, 'ref' => uniqid(), 'level' => $level, 'status' => $status, 'message' => $m];

// --- pattern and pending
check('pattern: times, dates and numbers replaced; #codes and names kept',
    AlarmGroups::pattern($msg('2026-11-16 15:35:27')) === 'Failed to delete time point <time> [VirtualizationIncremental backup point],[#54]Restore point is in use, please stop corresponding job then try again.VM BACKUP_VM-ALPHA(DAILY&WEEKLY)');
check('pattern: two time points are one pattern', AlarmGroups::pattern($msg('2026-11-16 15:35:27')) === AlarmGroups::pattern($msg('2026-11-12 13:28:43')));
check('pattern: sizes and counts become <n>, names with digits kept', AlarmGroups::pattern('Storage NAS2 used 91.5% of 40 TB') === 'Storage NAS2 used <n>% of <n> TB');
check('pending: Pending, Unsolved, Chinese unsolved', AlarmGroups::pending('Pending') && AlarmGroups::pending('Unsolved') && AlarmGroups::pending('未处理'));
check('pending: Solved, Resolved, Ignored, empty are not', !AlarmGroups::pending('Solved') && !AlarmGroups::pending('Resolved') && !AlarmGroups::pending('ignored') && !AlarmGroups::pending(''));

// --- group
$alarms = [
    $a('2026-11-01 01:00:00', $msg('2026-10-20 01:00:00')),
    $a('2026-11-20 21:56:18', $msg('2026-11-16 15:35:27')),
    $a('2026-11-30 21:56:18', $msg('2026-11-16 17:40:09')),
    $a('2026-11-29 10:00:00', 'Storage NAS2 used 91.5% of 40 TB', 'Solved', 'Warning'),
    $a('2026-11-29 11:00:00', 'Storage NAS2 used 92.0% of 40 TB', 'Pending', 'Warning'),
    $a('2026-11-30 10:00:00', $msg('2026-11-16 17:40:09'), 'Pending', 'Info'),
    $a('', 'no time'),
];
$g = AlarmGroups::group($alarms);
check('group: same text but times -> one row; level kept apart; no-time skipped', count($g) === 3 && $g[0]['count'] === 3, json_encode($g));
check('group: first, last, newest status and example', $g[0]['first'] === '2026-11-01 01:00:00' && $g[0]['last'] === '2026-11-30 21:56:18'
    && $g[0]['status'] === 'Pending' && str_contains($g[0]['example'], '2026-11-16 17:40:09') && $g[0]['pending'] === 3);
$nas = array_values(array_filter($g, static fn ($x) => $x['level'] === 'Warning'))[0];
check('group: newest status wins, pending counted per alarm', $nas['count'] === 2 && $nas['status'] === 'Pending' && $nas['pending'] === 1);

// --- repeating
$now = strtotime('2026-12-01 08:00:00');
$rep = AlarmGroups::repeating($g, $now);
check('repeating: pending, >= 7 days, seen in the last 2 days', count($rep) === 1 && $rep[0]['level'] === 'Failed');
check('repeating: not when the newest alarm is solved', AlarmGroups::repeating(AlarmGroups::group([$a('2026-11-01 01:00:00', 'X'), $a('2026-11-30 01:00:00', 'X', 'Solved')]), $now) === []);
check('repeating: not when it stopped coming', AlarmGroups::repeating($g, strtotime('2026-12-05 08:00:00')) === []);
check('repeating: not for one day of alarms', AlarmGroups::repeating(AlarmGroups::group([$a('2026-11-30 01:00:00', 'X'), $a('2026-11-30 23:00:00', 'X')]), $now) === []);
check('jobsNamed: whole job names only, "A, B" split',
    AlarmGroups::jobsNamed($rep, ['VM BACKUP_VM-ALPHA(DAILY&WEEKLY), WEEKLY COPY BACKUP_VM-ALPHA', 'VM BACKUP_VM-ALPHA2(DAILY&WEEKLY)', 'BACKUP_VM-ALPHA'])
    === ['vm backup_vm-alpha(daily&weekly)' => $rep[0]['pattern']]);

// --- section 8
$s = AuditPage::alarms($g, $now);
check('section 8: one row per pattern, most first, repeating flagged', count($s['rows']) === 3 && $s['rows'][0][2] === 3 && $s['rows'][0][7] === 'yes' && $s['rows'][1][7] === '');
check('section 8: note counts the section 7 alarms', str_contains($s['note'], 'The 6 system alarms of section 7'));
check('section 8: in the sections, after section 7', array_slice(AuditPage::SECTIONS, -2) === ['activity', 'alarms'] && str_starts_with(AuditPage::titles()['alarms'], '8.'));

// --- status follows the backup system
$stored = ['time' => 't', 'status' => 'Pending', 'message' => 'm'];
$m1 = EventSync::mergeStatus($stored, 'Solved', '2026-12-01 08:00:00');
check('mergeStatus: new status, first one kept, when read', $m1 === ['time' => 't', 'status' => 'Solved', 'message' => 'm', 'status_was' => 'Pending', 'status_at' => '2026-12-01 08:00:00']);
check('mergeStatus: unchanged or empty -> null', EventSync::mergeStatus($stored, 'Pending', 'x') === null && EventSync::mergeStatus($stored, ' ', 'x') === null);
check('mergeStatus: status_was set once', (EventSync::mergeStatus($m1, 'Pending', 'y')['status_was'] ?? '') === 'Pending');
check('EventSync: only alarm status follows', EventSync::STATUS_KINDS === ['sysalarm']);

// --- finding, Needs attention, cron, probe
check('finding: BCKP-ALARM defined', isset(FindingPlan::CODES['BCKP-ALARM']) && FindingPlan::CODES['BCKP-ALARM'][2] === 'Medium');
check('finding: planned like the others', FindingPlan::plan(['BCKP-ALARM' => [7]], [7 => 1], []) === [['entities_id' => 1, 'code' => 'BCKP-ALARM', 'computers' => [7], 'cleared' => false]]);
$fs = $read('src/Tickets/FindingService.php');
check('finding service: Computers whose job a repeating alarm names', str_contains($fs, "'BCKP-ALARM' => []") && str_contains($fs, 'Cron::alarmJobs()'));
$cron = $read('src/Cron.php');
check('cron: repeating alarms marked after the snapshots, before findings', (bool) preg_match('/storeSnapshots\([^\n]*\n\s*self::markRepeatingAlarms\(/', $cron)
    && strpos($cron, 'self::markRepeatingAlarms(') < strpos($cron, 'self::raiseFindings('));
check('cron: saved as alarm_jobs, read by alarmJobs()', str_contains($cron, "'alarm_jobs' => json_encode(") && str_contains($cron, 'public static function alarmJobs()'));
check('cron: logs status changes', str_contains($cron, "'; status changed '"));
check('objects page: Needs attention gets the alarm jobs', str_contains($read('front/objects.php'), 'Cron::alarmJobs()'));
$src = $read('src/Vinchin/VinchinSource.php');
check('probe: alarm status filter card, GET only', str_contains($src, "'alarm status filter (/alarm/system)'") && str_contains($src, "\$this->client->get('/alarm/system'"));

done();
