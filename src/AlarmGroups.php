<?php

namespace GlpiPlugin\Backupinfo;

/**
 * Repeated system alarms (0.6.0-rc8, user 2026-12-10: 46,782 alarm rows in one month, nearly all
 * "Failed to delete time point <time> ... Restore point is in use ... <job>"). Alarms whose text
 * differs only by times and numbers are one pattern: counted, with first and last time and the
 * newest status. A pattern still pending that has kept coming for REPEAT_DAYS and came again within
 * RECENT_DAYS is "repeating": a finding and a Needs attention reason for the jobs it names.
 * Pure: rows are the stored sysalarm events (Event::make shape).
 */
final class AlarmGroups
{
    public const REPEAT_DAYS = 7;
    public const RECENT_DAYS = 2;

    /** Alarm text with times, dates and numbers replaced, so repeats of one problem share it. */
    public static function pattern(string $message): string
    {
        $p = preg_replace('/\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2}(?::\d{2})?)?/', '<time>', $message) ?? $message;
        $p = preg_replace('/\b\d{2}:\d{2}(?::\d{2})?\b/', '<time>', $p) ?? $p;
        $p = preg_replace('/(?<![#\w])\d+(?:\.\d+)?(?!\w)/', '<n>', $p) ?? $p;
        return trim(preg_replace('/\s+/u', ' ', $p) ?? $p);
    }

    /** True for a status that is not solved (Pending, Unsolved); empty (not reported) is not pending. */
    public static function pending(string $status): bool
    {
        $s = trim($status);
        if ($s === '') {
            return false;
        }
        if (preg_match('/unsolv|unresolv|pending|open|未|待/iu', $s) === 1) {
            return true;
        }
        return preg_match('/solv|resolv|clear|closed|ignor|已|处理/iu', $s) !== 1;
    }

    /**
     * @param list<array<string, mixed>> $alarms stored sysalarm events (time, level, status, message)
     * @return list<array{pattern: string, level: string, count: int, pending: int, first: string, last: string, status: string, example: string}>
     *         most occurrences first
     */
    public static function group(array $alarms): array
    {
        $g = [];
        foreach ($alarms as $a) {
            $msg  = trim((string) ($a['message'] ?? ''));
            $time = (string) ($a['time'] ?? '');
            if ($msg === '' || $time === '') {
                continue;
            }
            $level = trim((string) ($a['level'] ?? ''));
            $key   = mb_strtolower($level) . '|' . self::pattern($msg);
            $st    = trim((string) ($a['status'] ?? ''));
            if (!isset($g[$key])) {
                $g[$key] = ['pattern' => self::pattern($msg), 'level' => $level, 'count' => 0, 'pending' => 0, 'first' => $time, 'last' => $time, 'status' => $st, 'example' => $msg];
            }
            $x = &$g[$key];
            $x['count']++;
            $x['pending'] += self::pending($st) ? 1 : 0;
            if ($time < $x['first']) {
                $x['first'] = $time;
            }
            if ($time >= $x['last']) {
                $x['last']    = $time;
                $x['status']  = $st;
                $x['example'] = $msg;
            }
            unset($x);
        }
        $out = array_values($g);
        usort($out, static fn(array $a, array $b): int => [$b['count'], $b['last']] <=> [$a['count'], $a['last']]);
        return $out;
    }

    /**
     * Patterns still pending at their newest alarm, coming for at least REPEAT_DAYS and again
     * within RECENT_DAYS of $nowS.
     *
     * @param list<array<string, mixed>> $groups group()
     * @return list<array<string, mixed>>
     */
    public static function repeating(array $groups, int $nowS): array
    {
        return array_values(array_filter($groups, static function (array $x) use ($nowS): bool {
            $first = strtotime($x['first']);
            $last  = strtotime($x['last']);
            return $first !== false && $last !== false && self::pending($x['status'])
                && $last - $first >= self::REPEAT_DAYS * 86400 && $nowS - $last <= self::RECENT_DAYS * 86400;
        }));
    }

    /**
     * True when $text names $job as a whole: not inside a longer name, so "BACKUP_VM-A" is not
     * found in "VM BACKUP_VM-A(DAILY)" nor in "BACKUP_VM-A2" (letters, digits, "_", "-" and a
     * following "(" continue a name).
     */
    public static function names(string $text, string $job): bool
    {
        return preg_match('/(?<![\p{L}\p{N}_-])' . preg_quote($job, '/') . '(?![\p{L}\p{N}_(-])/iu', $text) === 1;
    }

    /**
     * Job names (as stored on the backup objects) that a repeating pattern names, whole names only.
     *
     * @param list<array<string, mixed>> $groups repeating()
     * @param list<string> $jobNames object job_name values ("A, B" split here)
     * @return array<string, string> lowercased job => the pattern naming it
     */
    public static function jobsNamed(array $groups, array $jobNames): array
    {
        $jobs = [];
        foreach ($jobNames as $names) {
            foreach (explode(',', (string) $names) as $j) {
                $j = trim($j);
                if ($j !== '') {
                    $jobs[mb_strtolower($j)] = $j;
                }
            }
        }
        $out = [];
        foreach ($groups as $x) {
            foreach ($jobs as $low => $job) {
                if (!isset($out[$low]) && self::names((string) $x['example'], $job)) {
                    $out[$low] = (string) $x['pattern'];
                }
            }
        }
        return $out;
    }
}
