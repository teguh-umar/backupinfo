<?php

require __DIR__ . '/bootstrap.php';
require BI_ROOT . '/src/Tickets/IncidentPlan.php';
require BI_ROOT . '/src/Tickets/ProblemPlan.php';
require BI_ROOT . '/src/Tickets/TicketInput.php';
require BI_ROOT . '/src/Tickets/FindingPlan.php';
require BI_ROOT . '/src/Tickets/ClosePlan.php';

use GlpiPlugin\Backupinfo\Tickets\IncidentPlan;
use GlpiPlugin\Backupinfo\Tickets\ProblemPlan;
use GlpiPlugin\Backupinfo\Tickets\TicketInput;
use GlpiPlugin\Backupinfo\Tickets\FindingPlan;
use GlpiPlugin\Backupinfo\Tickets\ClosePlan;

$row = static fn (int $run, int $c, string $item = 'failed', string $start = '2026-11-10 01:00:00', string $reason = 'Disk full'): array => [
    'runs_id' => $run, 'computers_id' => $c, 'vm_name' => 'VM-' . $c, 'item_status' => $item, 'status' => 'failed',
    'job_name' => 'JOB-1', 'start_time' => $start, 'finish_time' => '2026-11-10 01:30:00', 'reason' => $reason,
    'history_uuid' => 'u' . $run, 'connection' => 'Conn A',
];
$scope = [11 => 'SRV-A', 12 => 'SRV-B'];
$since = '2026-11-05 00:00:00';

// --- Incidents: one per Computer and job, after 3 failures within 24 hours (user ruling 2026-12-10)
$fail = static fn (int $run, int $c, string $start, string $job = 'JOB-1'): array => ['job_name' => $job] + $row($run, $c, 'failed', $start);
$plan = static fn (array $rows, array $linked = [], array $open = []): array => IncidentPlan::plan($rows, $linked, $since, $scope, $open, 3, 24);
$runs = static fn (array $p): array => array_map(static fn ($i) => [$i['computers_id'], $i['runs']], $p['open']);

$p = $plan([$fail(1, 11, '2026-11-10 01:00:00'), $fail(2, 11, '2026-11-10 09:00:00')]);
check('incident: 2 failures in a day open nothing', $p['open'] === [] && $p['followup'] === [], json_encode($p));
$p = $plan([$fail(1, 11, '2026-11-10 01:00:00'), $fail(2, 11, '2026-11-10 09:00:00'), $fail(3, 11, '2026-11-11 00:59:00')]);
check('incident: 3 failures within 24 hours open one Incident listing them', $runs($p) === [[11, [1, 2, 3]]], json_encode($runs($p)));
check('incident: title names the count, Computer, job and first failure', $p['open'][0]['name'] === 'Backup failed 3 times: SRV-A (JOB-1, from 2026-11-10 01:00:00)', $p['open'][0]['name']);
check('incident: content lists each failure with reason, VM and run reference', substr_count($p['open'][0]['content'], '<li>') === 3 && str_contains($p['open'][0]['content'], 'Disk full') && str_contains($p['open'][0]['content'], 'VM-11') && str_contains($p['open'][0]['content'], 'u2') && str_contains($p['open'][0]['content'], 'Conn A'));
check('incident: content says follow-ups, closing on success and the Problem', str_contains($p['open'][0]['content'], 'added as follow-ups') && str_contains($p['open'][0]['content'], 'the Incident is closed when a later backup of this job succeeds') && str_contains($p['open'][0]['content'], 'raise a Problem'));
$p = $plan([$fail(1, 11, '2026-11-10 01:00:00'), $fail(2, 11, '2026-11-10 09:00:00'), $fail(3, 11, '2026-11-11 01:00:01')]);
check('incident: 3 failures over more than 24 hours open nothing', $p['open'] === []);
$p = $plan([$fail(1, 11, '2026-11-06 01:00:00'), $fail(2, 11, '2026-11-10 01:00:00'), $fail(3, 11, '2026-11-10 02:00:00'), $fail(4, 11, '2026-11-10 03:00:00'), $fail(5, 11, '2026-11-12 03:00:00')]);
check('incident: from the window on; an isolated older failure stays out, later ones go in', $runs($p) === [[11, [2, 3, 4, 5]]], json_encode($runs($p)));
check('incident: the opening failures are the first 3 of the window', $p['open'][0]['opening'] === [2, 3, 4], json_encode($p['open'][0]['opening']));
$p = $plan([$fail(1, 11, '2026-11-10 01:00:00'), $fail(2, 11, '2026-11-10 02:00:00', 'JOB-2'), $fail(3, 11, '2026-11-10 03:00:00'), $fail(4, 12, '2026-11-10 04:00:00')]);
check('incident: counted per Computer and job, never across them', $p['open'] === []);
$p = $plan([$fail(1, 11, '2026-11-10 01:00:00'), $fail(2, 11, '2026-11-10 02:00:00', 'job-1 '), $fail(3, 11, '2026-11-10 03:00:00'), $fail(3, 11, '2026-11-10 03:00:00')]);
check('incident: job name case and spaces ignored; a duplicate row counts once', $runs($p) === [[11, [1, 2, 3]]], json_encode($runs($p)));
check('incident: already ticketed failures never counted again', $plan([$fail(1, 11, '2026-11-10 01:00:00'), $fail(2, 11, '2026-11-10 02:00:00'), $fail(3, 11, '2026-11-10 03:00:00')], ['1|11' => true])['open'] === []);
check('incident: runs before the start time never count', $plan([$fail(1, 11, '2026-11-04 22:00:00'), $fail(2, 11, '2026-11-05 01:00:00'), $fail(3, 11, '2026-11-05 02:00:00')])['open'] === []);
check('incident: out of scope and unmatched (0) skipped', $plan([$fail(1, 99, '2026-11-10 01:00:00'), $fail(2, 99, '2026-11-10 02:00:00'), $fail(3, 99, '2026-11-10 03:00:00'), $fail(4, 0, '2026-11-10 03:00:00')])['open'] === []);
check('incident: warning items never count (Failed only)', $plan([$row(1, 11, 'warning'), $row(2, 11, 'warning'), $row(3, 11, 'warning')])['open'] === []);
check('incident: threshold and window from Setup', count(IncidentPlan::plan([$fail(1, 11, '2026-11-10 01:00:00')], [], $since, $scope, [], 1, 24)['open']) === 1
    && IncidentPlan::plan([$fail(1, 11, '2026-11-10 01:00:00'), $fail(2, 11, '2026-11-10 05:00:00')], [], $since, $scope, [], 2, 3)['open'] === []);
$p = $plan([$row(6, 11, 'failed', '2026-11-10 01:00:00', ''), $row(7, 11, 'failed', '2026-11-10 02:00:00', '<b>x</b>'), $row(8, 11, 'failed', '2026-11-10 03:00:00')]);
check('incident: no reason says so, never guessed; source HTML never reaches the ticket', str_contains($p['open'][0]['content'], 'not given by the backup system') && !str_contains($p['open'][0]['content'], '<b>x</b>'));

// --- open Incident: new failures of its job become one follow-up
$open = [IncidentPlan::key(11, 'JOB-1') => ['tickets_id' => 900, 'start_time' => '2026-11-10 01:00:00']];
$p = $plan([$fail(1, 11, '2026-11-09 23:00:00'), $fail(4, 11, '2026-11-12 01:00:00'), $fail(5, 11, '2026-11-12 02:00:00'), $fail(6, 11, '2026-11-12 03:00:00', 'JOB-2')], [], $open);
check('follow-up: new failures of the open Incident\'s job, one follow-up, none older than it', $p['open'] === [] && count($p['followup']) === 1 && $p['followup'][0]['tickets_id'] === 900 && $p['followup'][0]['runs'] === [4, 5], json_encode($p));
check('follow-up: says how many and lists them', str_contains($p['followup'][0]['content'], 'Backup failed again (2 time(s))') && substr_count($p['followup'][0]['content'], '<li>') === 2);
check('follow-up: one failure is enough on an open Incident', count($plan([$fail(4, 11, '2026-11-12 01:00:00')], [], $open)['followup']) === 1);

// --- Problem: 2 more failures within 24 hours after the one that opened the Incident (user ruling 2026-12-10)
$inc = static fn (int $t, string $opened, array $later, int $c = 11, int $prob = 0): array => ['tickets_id' => $t, 'computers_id' => $c, 'opened' => $opened, 'later' => $later, 'problems_id' => $prob];
$r = ProblemPlan::plan([$inc(101, '2026-11-10 03:00:00', ['2026-11-10 09:00:00', '2026-11-11 03:00:00'])], [], 2, 24);
check('problem: 2 more failures within 24 hours of the opening one raise a Problem', $r['open'] === [11 => [101]] && $r['link'] === [], json_encode($r));
check('problem: one more failure is not enough', ProblemPlan::plan([$inc(101, '2026-11-10 03:00:00', ['2026-11-10 09:00:00'])], [], 2, 24)['open'] === []);
check('problem: a failure later than 24 hours does not count', ProblemPlan::plan([$inc(101, '2026-11-10 03:00:00', ['2026-11-10 09:00:00', '2026-11-11 03:00:01'])], [], 2, 24)['open'] === []);
check('problem: an Incident of 0.6.0-rc10 (no opening failure) never raises one', ProblemPlan::plan([$inc(101, '', ['2026-11-10 09:00:00', '2026-11-10 10:00:00'])], [], 2, 24)['open'] === []);
check('problem: an Incident already in a Problem is left alone', ProblemPlan::plan([$inc(101, '2026-11-10 03:00:00', ['2026-11-10 09:00:00', '2026-11-10 10:00:00'], 11, 500)], [], 2, 24) === ['open' => [], 'link' => []]);
$r = ProblemPlan::plan([$inc(101, '2026-11-10 03:00:00', ['2026-11-10 09:00:00', '2026-11-10 10:00:00'])], [11 => 500], 2, 24);
check('problem: the Computer has an open Problem: the Incident is linked to it', $r['open'] === [] && $r['link'] === [[500, 101]], json_encode($r));
$r = ProblemPlan::plan([$inc(101, '2026-11-10 03:00:00', ['2026-11-10 09:00:00', '2026-11-10 10:00:00']), $inc(102, '2026-11-10 04:00:00', ['2026-11-10 05:00:00', '2026-11-10 06:00:00']), $inc(103, '2026-11-10 04:00:00', ['2026-11-10 05:00:00', '2026-11-10 06:00:00'], 12)], [], 2, 24);
check('problem: Incidents of one Computer share one new Problem; per Computer', $r['open'] === [11 => [101, 102], 12 => [103]], json_encode($r));
check('problem: thresholds from Setup', ProblemPlan::plan([$inc(101, '2026-11-10 03:00:00', ['2026-11-10 05:00:00'])], [], 1, 1)['open'] === [] && ProblemPlan::plan([$inc(101, '2026-11-10 03:00:00', ['2026-11-10 04:00:00'])], [], 1, 1)['open'] === [11 => [101]]);

// --- template merge: GLPI 11 does not apply predefined fields on a code add
$pre = ['_users_id_requester' => '7', '_groups_id_assign' => ['3', '4'], '_suppliers_id_assign' => ['2'], 'itilcategories_id' => '9', 'urgency' => '4', 'name' => 'T', 'items_id' => ['Computer' => [1 => 1]], 'status' => '5'];
$in  = TicketInput::build($pre, ['name' => 'Backup failed: SRV-A', 'type' => 1, 'entities_id' => 3, 'items_id' => ['Computer' => [11]]]);
check('template: actors, category and urgency copied', $in['_groups_id_assign'] === ['3', '4'] && $in['_suppliers_id_assign'] === ['2'] && $in['_users_id_requester'] === '7' && $in['itilcategories_id'] === '9' && $in['urgency'] === '4');
check('template: own name, entity and Computer win; template status and items never copied', $in['name'] === 'Backup failed: SRV-A' && $in['entities_id'] === 3 && $in['items_id'] === ['Computer' => [11]] && !isset($in['status']));
check('template warnings: nobody assigned, no requester, no category', count(TicketInput::warnings([], 'X')) === 3);
check('template warnings: $pre has 2 assign groups -> one group warning', count(TicketInput::warnings($pre, 'X')) === 1 && str_contains(TicketInput::warnings($pre, 'X')[0], 'assigns 2 groups'));
check('template warnings: none selected', count(TicketInput::warnings([], '')) === 1);

// --- split: technicians go out of the add input, rules skipped
$in = ['_users_id_assign' => [5, 0, 7], '_groups_id_assign' => ['3'], 'itilcategories_id' => '9', 'name' => 'T'];
$sp = TicketInput::split($in);
check('split: technicians [5, 7], 0 dropped', $sp['technicians'] === [5, 7], json_encode($sp['technicians']));
check('split: add keeps groups and category', $sp['add']['_groups_id_assign'] === ['3'] && $sp['add']['itilcategories_id'] === '9');
check('split: add has no _users_id_assign', !isset($sp['add']['_users_id_assign']));
check('split: add skips rules', $sp['add']['_skip_rules'] === true);

$sp = TicketInput::split(['name' => 'T']);
check('split: no technician gives []', $sp['technicians'] === [] && $sp['add']['_skip_rules'] === true);

// --- warnings: missing category and multiple assign groups
$w = TicketInput::warnings(['_users_id_requester' => '7', '_groups_id_assign' => ['3'], 'itilcategories_id' => ''], 'X');
check('warning: template without a category warns', str_contains(implode('|', $w), 'sets no category'));
$w = TicketInput::warnings(['_users_id_requester' => '7', '_groups_id_assign' => ['3', '4'], 'itilcategories_id' => '9'], 'X');
check('warning: template with 2 assign groups warns', str_contains(implode('|', $w), 'assigns 2 groups'));
$w = TicketInput::warnings(['_users_id_requester' => '7', '_groups_id_assign' => ['3'], 'itilcategories_id' => '9'], 'X');
check('warning: template with 1 assign group does not warn about groups', $w === []);

// --- wiring
$read = static fn (string $rel): string => (string) @file_get_contents(BI_ROOT . '/' . $rel);

// --- wiring: service links technicians without rule re-routing
$svc = $read('src/Tickets/TicketService.php');
check('service: splits the input before adding', str_contains($svc, 'TicketInput::split('));
// split() returns named keys; list($a, $b) gave null to Ticket::add() (VM log 2026-12-10: "must be of type array, null given")
check('service: split() result read by its keys, never positionally', substr_count($svc, "['add' => \$add, 'technicians' => \$technicians] = TicketInput::split(") === 2
    && !str_contains($svc, 'list($add'));
check('service: links Ticket_User as ASSIGN', str_contains($svc, 'Ticket_User') && str_contains($svc, 'CommonITILActor::ASSIGN'));
check('service: links Problem_User as ASSIGN', str_contains($svc, 'Problem_User') && str_contains($svc, 'CommonITILActor::ASSIGN'));
check('service: off until enabled, dry run writes nothing', str_contains($svc, "if (!\$dry && empty(\$cfg['tickets_enabled']))") && substr_count($svc, 'if ($dry) {') === 4);
check('service: the only ticket update is the close; nothing deleted', substr_count($svc, '$ticket->update(') === 1 && str_contains($svc, "\$ticket->update(['id' => \$ticketId, 'status' => CommonITILObject::CLOSED])") && !str_contains($svc, '->delete('));
check('service: rows written only after the add or follow-up succeeded', strpos($svc, 'if ($id <= 0) {') < strpos($svc, 'self::record($i[') && strpos($svc, 'if (self::followup($f[') < strpos($svc, 'self::record($f['));
check('service: templates created once, root entity, recursive', str_contains($svc, "'entities_id' => 0, 'is_recursive' => 1") && str_contains($read('install/install.php'), 'TicketService::ensureTemplates()'));
check('cron: tickets after the stores, never failing the sync', str_contains($read('src/Cron.php'), 'self::raiseTickets($now, $log);') && str_contains($read('src/Cron.php'), 'TicketService::run(false, $now)'));
$conf = $read('front/config.php');
check('setup: enabling stores the start time; dry run behind config UPDATE', str_contains($conf, 'SuiteConfig::withTicketsSince(') && str_contains($conf, 'TicketService::run(true, time())'));

// --- findings
$plan = FindingPlan::plan(['BCKP-COVERAGE' => [11, 12, 11], 'BCKP-RESTORE' => [13], 'BCKP-X' => [11]], [11 => 1, 12 => 2, 13 => 1], ['1|BCKP-REPEAT' => true, '1|BCKP-COVERAGE' => true]);
$key  = static fn (array $f): string => $f['entities_id'] . '|' . $f['code'] . '|' . implode(',', $f['computers']) . '|' . ($f['cleared'] ? 'c' : '');
check('findings: one per entity and code, never recursive across entities, unknown codes ignored', array_map($key, $plan) === ['1|BCKP-COVERAGE|11|', '2|BCKP-COVERAGE|12|', '1|BCKP-RESTORE|13|', '1|BCKP-REPEAT||c'], json_encode(array_map($key, $plan)));
check('findings: Computer without an entity skipped', FindingPlan::plan(['BCKP-RESTORE' => [99]], [], []) === []);
check('findings: content lists names, escaped', str_contains(FindingPlan::content('BCKP-RESTORE', ['<SRV>']), '&lt;SRV&gt;'));
$fs = $read('src/Tickets/FindingService.php');
check('findings service: guarded, never sets status, never recursive, A.8.13 linked', str_contains($fs, "isPluginActive('riskregister')") && !str_contains($fs, "'status'") && str_contains($fs, "'is_recursive'   => 0") && str_contains($fs, "'A.8.13'"));
check('cron: findings after tickets', strpos($read('src/Cron.php'), 'self::raiseTickets($now, $log);') < strpos($read('src/Cron.php'), 'self::raiseFindings($now, $log);'));

check('findings: rc1 BI-* codes renamed to BCKP-* once', str_contains($fs, "self::REF . 'BI-%'") && str_contains($fs, "'BCKP-' . substr("));
check('findings: codes are BCKP-*', array_keys(FindingPlan::CODES) === ['BCKP-COVERAGE', 'BCKP-RESTORE', 'BCKP-REPEAT', 'BCKP-ALARM']);

// --- close on success (user ruling 2026-12-10)
$okRow = static fn (int $run, int $c, string $start, string $job = 'JOB-1', string $item = 'success'): array => ['job_name' => $job, 'finish_time' => ''] + $row($run, $c, $item, $start);
$open  = [['tickets_id' => 501, 'key' => IncidentPlan::key(11, 'JOB-1'), 'last_failure' => '2026-11-10 01:00:00'],
          ['tickets_id' => 502, 'key' => IncidentPlan::key(12, 'JOB-1'), 'last_failure' => '2026-11-10 01:00:00']];
$rows  = [$okRow(8, 11, '2026-11-12 01:00:00'), $okRow(9, 11, '2026-11-11 01:00:00'), $okRow(10, 12, '2026-11-09 01:00:00'), $okRow(11, 12, '2026-11-12 01:00:00', 'JOB-2'), $okRow(12, 12, '2026-11-12 02:00:00', 'JOB-1', 'warning')];
$cl    = ClosePlan::plan($open, $rows);
check('close: first later success of the same Computer and job', count($cl) === 1 && $cl[0]['tickets_id'] === 501 && str_contains($cl[0]['content'], '2026-11-11 01:00:00') && str_contains($cl[0]['content'], 'Closed automatically'), json_encode($cl));
check('close: an older success, another job or a Warning never closes', ClosePlan::plan([$open[1]], $rows) === []);
check('close: a success at the same time as the last failure does not close', ClosePlan::plan([$open[0]], [$okRow(8, 11, '2026-11-10 01:00:00')]) === []);

// --- writer: the template's requester user, whoever runs the sync (VM 2026-12-10: "created by" the Execute user)
check('writer: first requester user of the template', TicketInput::writer(['_users_id_requester' => ['0', '7', '9']]) === 7 && TicketInput::writer(['_users_id_requester' => '5']) === 5);
check('writer: none without a requester user', TicketInput::writer([]) === 0 && TicketInput::writerInput(0) === []);
check('writer: set as users_id_recipient', TicketInput::writerInput(7) === ['users_id_recipient' => 7]);

$svc = $read('src/Tickets/TicketService.php');
check('service: writer on Incident, Problem, follow-up and solution', substr_count($svc, 'TicketInput::writerInput($writer)') === 2
    && preg_match("/ITILFollowup\(\)\)->add\(.*?'users_id' => \\\$writer/s", $svc) === 1 && preg_match("/ITILSolution\(\)\)->add\(.*?'users_id' => \\\$writer/s", $svc) === 1);
check('service: follow-up never reopens, never makes the writer a technician', str_contains($svc, "'_no_reopen' => 1") && str_contains($svc, "\$_SESSION['glpiset_followup_tech'] = 0;"));
check('service: closing on by default and switchable; solved, then closed', str_contains($svc, "if (!empty(\$cfg['close_on_success']))") && str_contains($read('install/install.php'), "'close_on_success'       => 1")
    && strpos($svc, 'new ITILSolution()') < strpos($svc, "'status' => CommonITILObject::CLOSED"));
check('service: thresholds from Setup: Incident 3 in 24 hours, Problem 2 more in 24 hours', str_contains($svc, "(int) (\$cfg['incident_count'] ?? 3)") && str_contains($svc, "(int) (\$cfg['incident_hours'] ?? 24)")
    && str_contains($svc, "(int) (\$cfg['problem_failures'] ?? 2)") && str_contains($svc, "(int) (\$cfg['problem_hours'] ?? 24)")
    && str_contains($read('install/install.php'), "'incident_count'         => 3") && str_contains($read('install/install.php'), "'problem_failures'       => 2") && str_contains($read('install/install.php'), "'problem_hours'          => 24"));
check('service: opening failures stored as opens = 1, later ones 0', str_contains($svc, "'opens' => isset(\$opening[(int) \$runId]) ? 1 : 0") && str_contains($svc, 'self::record($f[\'runs\'], [],'));
check('service: rc10 Incidents (no opening failure) take no follow-up', str_contains($svc, "if (!\$q['closed'] && \$q['opened'] !== ''"));
check('service: Problems decided before closing, Problems never closed', strpos($svc, 'ProblemPlan::plan(') < strpos($svc, 'ClosePlan::plan(') && substr_count($svc, 'self::close(') === 1 && !str_contains($svc, '(new Problem())->update('));
check('cron: closed count logged', str_contains($read('src/Cron.php'), "tickets: %d incident(s), %d problem(s), %d link(s), %d follow-up(s), %d closed"));

done();
