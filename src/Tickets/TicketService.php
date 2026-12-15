<?php

namespace GlpiPlugin\Backupinfo\Tickets;

use CommonITILActor;
use CommonITILObject;
use Config;
use GlpiPlugin\Backupinfo\AuditData;
use GlpiPlugin\Backupinfo\Policy;
use GlpiPlugin\Backupinfo\SuiteConfig;
use Item_Problem;
use ITILFollowup;
use ITILSolution;
use Problem;
use Problem_Ticket;
use Problem_User;
use ProblemTemplatePredefinedField;
use Ticket;
use TicketTemplatePredefinedField;
use Ticket_User;

/**
 * The plugin's Incidents and Problems (0.4.0; rules of 0.6.0-rc13, user ruling 2026-12-10), per
 * Computer and job, thresholds in Setup:
 *  - Incident: after 3 failures within 24 hours. Later failures are follow-ups on it. It is solved
 *    and closed when a later backup of that job succeeds (switchable, on by default).
 *  - Problem: when the Incident's job fails 2 more times within 24 hours after the failure that
 *    opened it. The Incident is linked to its Computer's open plugin Problem, or to a new one. The
 *    plugin never closes a Problem.
 * It never edits anything else on a ticket. Off until "tickets_enabled"; runs that started before
 * it was enabled never open a ticket. The template's requester user is the writer of every
 * ticket, follow-up and solution, whoever runs the sync. A dry run writes nothing and says what
 * would be done.
 */
final class TicketService
{
    public const TABLE = 'glpi_plugin_backupinfo_tickets';
    public const TICKET_TEMPLATE = 'Backup Info - Backup failed';
    public const PROBLEM_TEMPLATE = 'Backup Info - Repeated backup failure';

    /**
     * @return array{incidents: list<string>, problems: list<string>, links: int, followups: int, closed: int, warnings: list<string>, errors: list<string>}
     */
    public static function run(bool $dry, int $nowS): array
    {
        global $DB;

        $out = ['incidents' => [], 'problems' => [], 'links' => 0, 'followups' => 0, 'closed' => 0, 'warnings' => [], 'errors' => []];
        $cfg = Config::getConfigurationValues(SuiteConfig::CONTEXT, ['tickets_enabled', 'tickets_since', 'ticket_template', 'problem_template',
            'incident_count', 'incident_hours', 'close_on_success', 'problem_failures', 'problem_hours']);
        if (!$dry && empty($cfg['tickets_enabled'])) {
            return $out;
        }
        $since = (string) ($cfg['tickets_since'] ?? '');
        if ($since === '') {
            $since = date('Y-m-d H:i:s', $nowS); // dry run before enabling: as if enabled now
        }

        $computers = self::computers(Policy::fromConfig()->mandatoryIds());
        $names     = array_map(static fn(array $c): string => $c['name'], $computers);

        $tt     = (int) ($cfg['ticket_template'] ?? 0);
        $pt     = (int) ($cfg['problem_template'] ?? 0);
        $tPre   = $tt > 0 ? (new TicketTemplatePredefinedField())->getPredefinedFields($tt, true) : [];
        $pPre   = $pt > 0 ? (new ProblemTemplatePredefinedField())->getPredefinedFields($pt, true) : [];
        $writer = TicketInput::writer($tPre);
        $out['warnings'] = array_merge(
            TicketInput::warnings($tPre, $tt > 0 ? self::templateName('glpi_tickettemplates', $tt) : ''),
            TicketInput::warnings($pPre, $pt > 0 ? self::templateName('glpi_problemtemplates', $pt) : '')
        );

        // 1. Incidents: open one per Computer and job, or add the new failures to the open one
        $linked = [];
        foreach ($DB->request(['SELECT' => ['runs_id', 'computers_id'], 'FROM' => self::TABLE]) as $l) {
            $linked[$l['runs_id'] . '|' . $l['computers_id']] = true;
        }
        $rows    = AuditData::runRows(array_keys($names), $since, date('Y-m-d H:i:s', $nowS));
        $targets = [];
        foreach (self::incidentRows() as $tid => $q) {
            // rc10's Incidents (no opening failures) take no follow-up: a new Incident opens instead
            if (!$q['closed'] && $q['opened'] !== '' && (!isset($targets[$q['key']]) || $tid > $targets[$q['key']]['tickets_id'])) {
                $targets[$q['key']] = ['tickets_id' => $tid, 'start_time' => $q['first']];
            }
        }
        $plan = IncidentPlan::plan($rows, $linked, $since, $names, $targets, max(1, (int) ($cfg['incident_count'] ?? 3)), max(1, (int) ($cfg['incident_hours'] ?? 24)));
        foreach ($plan['open'] as $i) {
            $out['incidents'][] = $i['name'];
            if ($dry) {
                continue;
            }
            ['add' => $add, 'technicians' => $technicians] = TicketInput::split(TicketInput::build($tPre, [
                'name'               => $i['name'],
                'content'            => $i['content'],
                'type'               => Ticket::INCIDENT_TYPE,
                'entities_id'        => $computers[$i['computers_id']]['entities_id'],
                'tickettemplates_id' => $tt,
                'items_id'           => ['Computer' => [$i['computers_id']]],
            ] + TicketInput::writerInput($writer)));
            $id = (int) (new Ticket())->add($add);
            if ($id <= 0) {
                $out['errors'][] = 'Ticket not created: ' . $i['name'];
                continue;
            }
            foreach ($technicians as $u) {
                if (!(new Ticket_User())->add(['tickets_id' => $id, 'users_id' => $u, 'type' => CommonITILActor::ASSIGN])) {
                    $out['errors'][] = 'Technician not added to ticket #' . $id;
                }
            }
            self::record($i['runs'], $i['opening'], $i['computers_id'], $id, $nowS);
        }
        foreach ($plan['followup'] as $f) {
            $out['followups']++;
            if ($dry) {
                continue;
            }
            if (self::followup($f['tickets_id'], $f['content'], $writer)) {
                self::record($f['runs'], [], $f['computers_id'], $f['tickets_id'], $nowS);
            } else {
                $out['errors'][] = 'Follow-up not added to ticket #' . $f['tickets_id'];
            }
        }

        // 2. Problems: more failures soon after the one that opened the Incident. Before closing,
        // so an Incident whose job failed again and then succeeded still raises its Problem.
        $incidents = [];
        foreach (self::incidentRows() as $tid => $q) {
            $incidents[] = ['tickets_id' => $tid, 'computers_id' => $q['computers_id'], 'opened' => $q['opened'], 'later' => $q['later'], 'problems_id' => $q['problems_id'], 'key' => $q['key']];
        }
        $plan = ProblemPlan::plan($incidents, self::openProblems(), max(1, (int) ($cfg['problem_failures'] ?? 2)), max(1, (int) ($cfg['problem_hours'] ?? 24)));
        $out['links'] = count($plan['link']);
        foreach ($plan['open'] as $c => $ticketIds) {
            $name = sprintf('Repeated backup failure: %s (%s)', $names[$c] ?? ('#' . $c), implode(', ', array_unique(array_map(static fn(int $t): string => self::jobOf($t), $ticketIds))));
            $out['problems'][] = $name;
            if ($dry) {
                continue;
            }
            ['add' => $add, 'technicians' => $technicians] = TicketInput::split(TicketInput::build($pPre, [
                'name'                => $name,
                'content'             => '<p>' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '. The backup kept failing after its Incident was opened. Opened automatically by Backup Info; the Incident is linked. Backup Info never closes a Problem.</p>',
                'entities_id'         => $computers[$c]['entities_id'] ?? 0,
                'problemtemplates_id' => $pt,
            ] + TicketInput::writerInput($writer)));
            $pid = (int) (new Problem())->add($add);
            if ($pid <= 0) {
                $out['errors'][] = 'Problem not created: ' . $name;
                continue;
            }
            (new Item_Problem())->add(['problems_id' => $pid, 'itemtype' => 'Computer', 'items_id' => $c]);
            foreach ($ticketIds as $tid) {
                self::link($pid, $tid);
            }
            foreach ($technicians as $u) {
                if (!(new Problem_User())->add(['problems_id' => $pid, 'users_id' => $u, 'type' => CommonITILActor::ASSIGN])) {
                    $out['errors'][] = 'Technician not added to problem #' . $pid;
                }
            }
        }
        if (!$dry) {
            foreach ($plan['link'] as [$pid, $tid]) {
                self::link($pid, $tid);
            }
        }

        // 3. Close an open Incident when a later backup of its job succeeded (rc10's included)
        if (!empty($cfg['close_on_success'])) {
            $open = [];
            foreach (self::incidentRows() as $tid => $q) {
                if (!$q['closed']) {
                    $open[] = ['tickets_id' => $tid, 'key' => $q['key'], 'last_failure' => $q['last']];
                }
            }
            foreach (ClosePlan::plan($open, $rows) as $c) {
                $out['closed']++;
                if ($dry) {
                    continue;
                }
                if (self::close($c['tickets_id'], $c['content'], $writer)) {
                    $DB->update(self::TABLE, ['followup_done' => 1], ['tickets_id' => $c['tickets_id']]);
                } else {
                    $out['errors'][] = 'Ticket #' . $c['tickets_id'] . ' not closed';
                }
            }
        }
        return $out;
    }

    /** One row per failure the Incident lists; `opens` marks the failures that opened it. */
    private static function record(array $runs, array $opening, int $computerId, int $ticketId, int $nowS): void
    {
        global $DB;

        $problem = 0;
        foreach ($DB->request(['SELECT' => ['problems_id'], 'FROM' => self::TABLE, 'WHERE' => ['tickets_id' => $ticketId, 'problems_id' => ['>', 0]], 'LIMIT' => 1]) as $r) {
            $problem = (int) $r['problems_id'];
        }
        $opening = array_flip(array_map('intval', $opening));
        foreach ($runs as $runId) {
            $DB->insert(self::TABLE, ['runs_id' => (int) $runId, 'computers_id' => $computerId, 'tickets_id' => $ticketId,
                'problems_id' => $problem, 'opens' => isset($opening[(int) $runId]) ? 1 : 0, 'date_creation' => date('Y-m-d H:i:s', $nowS)]);
        }
    }

    /**
     * The plugin's Incidents (not deleted), with the Computer, job and failures they list.
     * `opened` is the start of the last opening failure, '' for the Incidents of 0.6.0-rc10 (one
     * per failed run, no opening failures): those are closed on success but take no follow-up and
     * never raise a Problem. `later` are the other failures' starts after it.
     *
     * @return array<int, array{key: string, computers_id: int, job: string, first: string, last: string, opened: string, later: list<string>, closed: bool, problems_id: int}>
     */
    private static function incidentRows(): array
    {
        global $DB;

        $out = [];
        $all = [];
        foreach ($DB->request([
            'SELECT'     => ['t.tickets_id', 't.computers_id', 't.problems_id', 't.opens', 'r.job_name', 'r.start_time', 'k.status'],
            'FROM'       => self::TABLE . ' AS t',
            'INNER JOIN' => [
                'glpi_plugin_backupinfo_runs AS r' => ['ON' => ['t' => 'runs_id', 'r' => 'id']],
                'glpi_tickets AS k'                => ['ON' => ['t' => 'tickets_id', 'k' => 'id']],
            ],
            'WHERE'      => ['k.is_deleted' => 0],
        ]) as $r) {
            $tid   = (int) $r['tickets_id'];
            $start = (string) $r['start_time'];
            if (!isset($out[$tid])) {
                $out[$tid] = [
                    'key'          => IncidentPlan::key((int) $r['computers_id'], (string) $r['job_name']),
                    'computers_id' => (int) $r['computers_id'],
                    'job'          => (string) $r['job_name'],
                    'first'        => $start,
                    'last'         => $start,
                    'opened'       => '',
                    'later'        => [],
                    'closed'       => in_array((int) $r['status'], [CommonITILObject::SOLVED, CommonITILObject::CLOSED], true),
                    'problems_id'  => 0,
                ];
            }
            $out[$tid]['first']       = min($out[$tid]['first'], $start);
            $out[$tid]['last']        = max($out[$tid]['last'], $start);
            $out[$tid]['problems_id'] = max($out[$tid]['problems_id'], (int) $r['problems_id']);
            if ((int) $r['opens'] === 1) {
                $out[$tid]['opened'] = max($out[$tid]['opened'], $start);
            }
            $all[$tid][] = $start;
        }
        foreach ($out as $tid => &$q) {
            $opened     = $q['opened'];
            $q['later'] = $opened === '' ? [] : array_values(array_filter($all[$tid], static fn(string $t): bool => $t > $opened));
        }
        unset($q);
        self::$jobs = array_map(static fn(array $q): string => $q['job'], $out);
        return $out;
    }

    /** @var array<int, string> ticket id => job name, from the last incidentRows() */
    private static array $jobs = [];

    private static function jobOf(int $ticketId): string
    {
        return self::$jobs[$ticketId] ?? ('#' . $ticketId);
    }

    /**
     * A follow-up written by the plugin's writer. glpiset_followup_tech is off around it, or the
     * writer would become the ticket's technician (ITILFollowup.php:495, suite patterns).
     */
    private static function followup(int $ticketId, string $content, int $writer): bool
    {
        $had  = array_key_exists('glpiset_followup_tech', $_SESSION ?? []);
        $prev = $_SESSION['glpiset_followup_tech'] ?? null;
        $_SESSION['glpiset_followup_tech'] = 0;
        try {
            return (bool) (new ITILFollowup())->add(['itemtype' => 'Ticket', 'items_id' => $ticketId, 'content' => $content,
                'is_private' => 0, '_no_reopen' => 1] + ($writer > 0 ? ['users_id' => $writer] : []));
        } finally {
            if ($had) {
                $_SESSION['glpiset_followup_tech'] = $prev;
            } else {
                unset($_SESSION['glpiset_followup_tech']);
            }
        }
    }

    /**
     * Solves the Incident with the success as its solution, then closes it (the entity's
     * auto-close delay may already have). Changes nothing but the solution and the status.
     */
    private static function close(int $ticketId, string $content, int $writer): bool
    {
        $ticket = new Ticket();
        if (!$ticket->getFromDB($ticketId)) {
            return false;
        }
        if (!in_array((int) $ticket->fields['status'], [CommonITILObject::SOLVED, CommonITILObject::CLOSED], true)) {
            if (!(new ITILSolution())->add(['itemtype' => 'Ticket', 'items_id' => $ticketId, 'content' => $content]
                + ($writer > 0 ? ['users_id' => $writer] : []))) {
                return false;
            }
            $ticket->getFromDB($ticketId);
        }
        if ((int) $ticket->fields['status'] === CommonITILObject::CLOSED) {
            return true;
        }
        return (bool) $ticket->update(['id' => $ticketId, 'status' => CommonITILObject::CLOSED]);
    }

    private static function link(int $problemId, int $ticketId): void
    {
        global $DB;

        (new Problem_Ticket())->add(['problems_id' => $problemId, 'tickets_id' => $ticketId]);
        $DB->update(self::TABLE, ['problems_id' => $problemId], ['tickets_id' => $ticketId]);
    }

    /** @return array<int, int> Computer => open plugin Problem (not solved or closed) */
    public static function openProblems(): array
    {
        global $DB;

        $out = [];
        foreach ($DB->request([
            'SELECT'     => ['t.computers_id', 't.problems_id'],
            'FROM'       => self::TABLE . ' AS t',
            'INNER JOIN' => ['glpi_problems AS p' => ['ON' => ['t' => 'problems_id', 'p' => 'id']]],
            'WHERE'      => ['p.is_deleted' => 0, ['NOT' => ['p.status' => [CommonITILObject::SOLVED, CommonITILObject::CLOSED]]]],
        ]) as $r) {
            $out[(int) $r['computers_id']] = (int) $r['problems_id'];
        }
        return $out;
    }

    /** @return array<int, array{name: string, entities_id: int}> mandatory Computers, all entities (cron) */
    private static function computers(array $ids): array
    {
        global $DB;

        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($DB->request(['SELECT' => ['id', 'name', 'entities_id'], 'FROM' => 'glpi_computers',
                'WHERE' => ['id' => $chunk, 'is_deleted' => 0, 'is_template' => 0]]) as $c) {
                $out[(int) $c['id']] = ['name' => (string) $c['name'], 'entities_id' => (int) $c['entities_id']];
            }
        }
        return $out;
    }

    private static function templateName(string $table, int $id): string
    {
        global $DB;

        foreach ($DB->request(['SELECT' => ['name'], 'FROM' => $table, 'WHERE' => ['id' => $id]]) as $r) {
            return (string) $r['name'];
        }
        return '#' . $id;
    }

    /** Creates the two templates once (install/upgrade) and selects them when nothing is selected. */
    public static function ensureTemplates(): void
    {
        global $DB;

        $cfg = Config::getConfigurationValues(SuiteConfig::CONTEXT, ['ticket_template', 'problem_template']);
        foreach ([
            'ticket_template'  => ['glpi_tickettemplates', \TicketTemplate::class, self::TICKET_TEMPLATE],
            'problem_template' => ['glpi_problemtemplates', \ProblemTemplate::class, self::PROBLEM_TEMPLATE],
        ] as $key => [$table, $class, $name]) {
            if (!empty($cfg[$key])) {
                continue;
            }
            $id = 0;
            foreach ($DB->request(['SELECT' => ['id'], 'FROM' => $table, 'WHERE' => ['name' => $name]]) as $r) {
                $id = (int) $r['id'];
            }
            if ($id === 0) {
                $id = (int) (new $class())->add(['name' => $name, 'entities_id' => 0, 'is_recursive' => 1,
                    'comment' => 'Used by Backup Info for its automatic tickets: set the requester, groups, supplier and category here.']);
            }
            if ($id > 0) {
                Config::setConfigurationValues(SuiteConfig::CONTEXT, [$key => $id]);
            }
        }
    }
}
