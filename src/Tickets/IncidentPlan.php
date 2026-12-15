<?php

namespace GlpiPlugin\Backupinfo\Tickets;

/**
 * Which Incidents to open and which failures to add to an open one (0.6.0-rc13, user ruling
 * 2026-12-10). One Incident per Computer and job:
 *  - no open plugin Incident for that Computer and job: an Incident opens once $count failures
 *    fall within $hours; it lists those failures (its "opening" failures) and every later one
 *    not ticketed yet. Isolated failures (fewer than $count in any window) open nothing;
 *  - an open plugin Incident: the new failures since its first one become one follow-up per sync.
 * Failures after the opening ones may raise a Problem (ProblemPlan). Rows are the resolved runs
 * of the audit page (RunResolve), so every brand is covered. Only Failed items count, never
 * Warning, and only runs that started after tickets were enabled. Pure.
 */
final class IncidentPlan
{
    public static function key(int $computerId, string $job): string
    {
        return $computerId . '|' . mb_strtolower(trim($job));
    }

    /**
     * @param list<array<string, mixed>> $rows   resolved run x Computer rows
     * @param array<string, true>        $linked "runs_id|computers_id" already ticketed
     * @param array<int, string>         $scope  in-scope Computers, id => name
     * @param array<string, array{tickets_id: int, start_time: string}> $open key() => open plugin
     *        Incident to add to, and the start of its first failure
     * @return array{open: list<array{computers_id: int, runs: list<int>, opening: list<int>, name: string, content: string}>,
     *               followup: list<array{tickets_id: int, computers_id: int, runs: list<int>, content: string}>}
     */
    public static function plan(array $rows, array $linked, string $since, array $scope, array $open, int $count, int $hours): array
    {
        $count = max(1, $count);
        $span  = max(1, $hours) * 3600;

        /** @var array<string, array<string, array<string, mixed>>> $fails key => "runs|computer" => row */
        $fails = [];
        foreach ($rows as $r) {
            $c   = (int) ($r['computers_id'] ?? 0);
            $ref = (int) $r['runs_id'] . '|' . $c;
            if ($c <= 0 || !isset($scope[$c]) || isset($linked[$ref])
                || strtolower((string) ($r['item_status'] ?? '')) !== 'failed'
                || (string) $r['start_time'] < $since) {
                continue;
            }
            $fails[self::key($c, (string) $r['job_name'])][$ref] ??= $r;
        }

        $out = ['open' => [], 'followup' => []];
        foreach ($fails as $key => $list) {
            $list = array_values($list);
            usort($list, static fn(array $a, array $b): int => [(string) $a['start_time'], (int) $a['runs_id']] <=> [(string) $b['start_time'], (int) $b['runs_id']]);
            $c = (int) $list[0]['computers_id'];

            if (isset($open[$key])) {
                $new = array_values(array_filter($list, static fn(array $r): bool => (string) $r['start_time'] >= $open[$key]['start_time']));
                if ($new !== []) {
                    $out['followup'][] = [
                        'tickets_id'   => (int) $open[$key]['tickets_id'],
                        'computers_id' => $c,
                        'runs'         => array_map(static fn(array $r): int => (int) $r['runs_id'], $new),
                        'content'      => '<p>' . htmlspecialchars(sprintf('Backup failed again (%d time(s)):', count($new)), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>' . self::failures($new),
                    ];
                }
                continue;
            }

            $from = self::window($list, $count, $span);
            if ($from === null) {
                continue;
            }
            $run = array_slice($list, $from);
            $out['open'][] = [
                'computers_id' => $c,
                'runs'         => array_map(static fn(array $r): int => (int) $r['runs_id'], $run),
                'opening'      => array_map(static fn(array $r): int => (int) $r['runs_id'], array_slice($run, 0, $count)),
                'name'         => sprintf('Backup failed %d times: %s (%s, from %s)', count($run), $scope[$c], $run[0]['job_name'], $run[0]['start_time']),
                'content'      => self::content($run, $scope[$c], $count, (int) ($span / 3600)),
            ];
        }
        return $out;
    }

    /** Index of the first failure of the earliest $count failures within $span seconds, or null. */
    private static function window(array $list, int $count, int $span): ?int
    {
        for ($j = $count - 1, $n = count($list); $j < $n; $j++) {
            $first = strtotime((string) $list[$j - $count + 1]['start_time']);
            $last  = strtotime((string) $list[$j]['start_time']);
            if ($first !== false && $last !== false && $last - $first <= $span) {
                return $j - $count + 1;
            }
        }
        return null;
    }

    private static function content(array $run, string $computer, int $count, int $hours): string
    {
        $head = [
            'Computer'   => $computer,
            'Job'        => (string) $run[0]['job_name'],
            'Connection' => (string) ($run[0]['connection'] ?? ''),
            'Rule'       => sprintf('%d failures within %d hour(s)', $count, $hours),
        ];
        $html = '';
        foreach ($head as $k => $v) {
            $html .= '<p><b>' . $k . ':</b> ' . htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>';
        }
        return $html . self::failures($run)
            . '<p>Opened automatically by Backup Info from the stored backup runs. Later failures of this job are added as follow-ups; the Incident is closed when a later backup of this job succeeds. Further failures soon after these raise a Problem.</p>';
    }

    /** One list item per failure: start, end, VM, reason, run reference. */
    private static function failures(array $run): string
    {
        $e    = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<ul>';
        foreach ($run as $r) {
            $reason = trim(strip_tags((string) ($r['reason'] ?? '')));
            $html  .= '<li><b>' . $e((string) $r['start_time']) . '</b>'
                . ((string) ($r['finish_time'] ?? '') !== '' ? ' to ' . $e((string) $r['finish_time']) : '')
                . ', VM ' . $e((string) ($r['vm_name'] ?? ''))
                . '<br>Reason: ' . $e($reason !== '' ? $reason : 'not given by the backup system')
                . '<br>Run reference: ' . $e((string) ($r['history_uuid'] ?? '')) . '</li>';
        }
        return $html . '</ul>';
    }
}
