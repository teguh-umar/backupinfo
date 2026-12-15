<?php

namespace GlpiPlugin\Backupinfo;

/**
 * Backup targets page (0.6.0-rc8, user 2026-12-10: its own tab next to Backup objects, with a
 * diagram like the backup summary). Where backups are written (disk, NAS, tape), from the daily
 * target snapshots the sync stores: capacity cards, one usage bar per target, and growth over
 * GROWTH_DAYS. Pure: the page passes the snapshots; every name is escaped.
 */
final class TargetsView
{
    public const GROWTH_DAYS = 30;
    /** Usage at or above these percents is a warning / critical. */
    public const WARN_PCT = 80;
    public const CRIT_PCT = 90;
    /** Expected full within this many days (at the measured growth) also counts as near full. */
    public const FULL_SOON_DAYS = 60;

    /**
     * @param array<int, array{taken_at: string, rows: list<array<string, string>>}> $latest newest snapshot per connection
     * @param array<int, array{taken_at: string, rows: list<array<string, string>>}> $first  oldest snapshot of the growth window per connection
     * @param array<int, string> $connections id => name
     * @return array{targets: list<array<string, mixed>>, count: int, kinds: array<string, int>, total: int, used: int, free: int,
     *               usedPct: ?float, offline: int, nearFull: int, asOf: list<string>}
     */
    public static function model(array $latest, array $first, array $connections): array
    {
        $targets = [];
        $asOf    = [];
        foreach ($latest as $c => $snap) {
            $asOf[] = ($connections[$c] ?? '#' . $c) . ' ' . $snap['taken_at'];
            $start  = [];
            foreach ($first[$c]['rows'] ?? [] as $t) {
                $start[($t['kind'] ?? '') . '|' . ($t['name'] ?? '')] = (string) ($t['used'] ?? '');
            }
            $span = isset($first[$c]) ? max(0, (int) round((strtotime($snap['taken_at']) - strtotime($first[$c]['taken_at'])) / 86400)) : 0;
            foreach ($snap['rows'] as $t) {
                $total = Summary::bytes((string) ($t['total'] ?? ''));
                $used  = Summary::bytes((string) ($t['used'] ?? ''));
                $free  = Summary::bytes((string) ($t['free'] ?? ''));
                if ($free === 0 && $total > 0 && $used > 0) {
                    $free = max(0, $total - $used);
                }
                $pct  = $total > 0 && ($used > 0 || $free > 0) ? round(100 * ($used > 0 ? $used : $total - $free) / $total, 1) : null;
                $was  = $start[($t['kind'] ?? '') . '|' . ($t['name'] ?? '')] ?? null;
                $grow = $was === null || $span === 0 || $total === 0 ? null : $used - Summary::bytes($was);
                $perDay   = $grow === null ? null : $grow / $span;
                $fullDays = $perDay !== null && $perDay > 0 && $free > 0 ? (int) floor($free / $perDay) : null;
                $targets[] = [
                    'connection' => $connections[$c] ?? '#' . $c,
                    'kind'       => (string) ($t['kind'] ?? ''),
                    'name'       => (string) ($t['name'] ?? ''),
                    'type'       => (string) ($t['type'] ?? ''),
                    'node'       => (string) ($t['node'] ?? ''),
                    'online'     => (string) ($t['online'] ?? ''),
                    'jobs'       => (string) ($t['jobs'] ?? ''),
                    'total'      => $total,
                    'used'       => $used,
                    'free'       => $free,
                    'pct'        => $pct,
                    'growth'     => $grow,
                    'span'       => $span,
                    'fullDays'   => $fullDays,
                    'level'      => self::level($pct, $fullDays),
                ];
            }
        }
        // Fullest first; targets without a capacity last, by name.
        usort($targets, static fn(array $a, array $b): int => [$b['pct'] === null ? -1 : $b['pct'], $a['name']] <=> [$a['pct'] === null ? -1 : $a['pct'], $b['name']]);

        $total = array_sum(array_column($targets, 'total'));
        $used  = array_sum(array_map(static fn(array $t): int => $t['total'] > 0 ? $t['used'] : 0, $targets));
        $free  = array_sum(array_map(static fn(array $t): int => $t['total'] > 0 ? $t['free'] : 0, $targets));
        $kinds = array_count_values(array_map(static fn(array $t): string => $t['kind'] === '' ? 'other' : $t['kind'], $targets));
        arsort($kinds);
        return [
            'targets'  => $targets,
            'count'    => count($targets),
            'kinds'    => $kinds,
            'total'    => $total,
            'used'     => $used,
            'free'     => $free,
            'usedPct'  => $total > 0 ? round(100 * $used / $total, 1) : null,
            'offline'  => count(array_filter($targets, static fn(array $t): bool => $t['online'] === 'no')),
            'nearFull' => count(array_filter($targets, static fn(array $t): bool => $t['level'] !== 'ok')),
            'asOf'     => $asOf,
        ];
    }

    /** ok | warning | critical, from the usage and the expected days until full. */
    public static function level(?float $pct, ?int $fullDays): string
    {
        if (($pct !== null && $pct >= self::CRIT_PCT) || ($fullDays !== null && $fullDays <= self::FULL_SOON_DAYS / 2)) {
            return 'critical';
        }
        if (($pct !== null && $pct >= self::WARN_PCT) || ($fullDays !== null && $fullDays <= self::FULL_SOON_DAYS)) {
            return 'warning';
        }
        return 'ok';
    }

    /** KPI cards and the capacity bars. */
    public static function render(array $m): string
    {
        $e    = static fn(mixed $s): string => htmlescape((string) $s);
        $size = static fn(int $b): string => $b > 0 ? Summary::human($b) : '—';
        $kinds = [];
        foreach ($m['kinds'] as $kind => $n) {
            $kinds[] = $n . ' ' . $kind;
        }

        $h = '<div id="backupinfo-targets-summary" class="mb-4">';
        $h .= '<div class="text-muted small mb-2">' . $e($m['asOf'] === [] ? __('No snapshot of the backup targets yet. The sync stores one a day.', 'backupinfo')
            : sprintf(__('As stored by the daily sync: %s', 'backupinfo'), implode(', ', $m['asOf']))) . '</div>';

        $kpis = [
            [__('Backup targets', 'backupinfo'), (string) $m['count'], implode(' · ', $kinds), 'ti-server-2', 'text-primary'],
            [__('Total capacity', 'backupinfo'), $size($m['total']), __('targets that report a capacity', 'backupinfo'), 'ti-database', 'text-azure'],
            [__('Used', 'backupinfo'), $m['usedPct'] === null ? '—' : sprintf('%.1f%%', $m['usedPct']), sprintf(__('%1$s used · %2$s free', 'backupinfo'), $size($m['used']), $size($m['free'])), 'ti-chart-pie', 'text-purple'],
            [__('Near full', 'backupinfo'), (string) $m['nearFull'], sprintf(__('≥ %1$d%% used, or full within %2$d days', 'backupinfo'), self::WARN_PCT, self::FULL_SOON_DAYS), 'ti-alert-triangle', $m['nearFull'] > 0 ? 'text-warning' : 'text-success'],
            [__('Offline', 'backupinfo'), (string) $m['offline'], __('targets the backup system reports offline', 'backupinfo'), 'ti-plug-connected-x', $m['offline'] > 0 ? 'text-danger' : 'text-success'],
        ];
        $h .= '<div class="row row-cards mb-3">';
        foreach ($kpis as [$title, $value, $sub, $icon, $color]) {
            $h .= '<div class="col-sm-6 col-lg"><div class="card card-sm h-100"><div class="card-body"><div class="d-flex align-items-center gap-3">'
                . '<i class="ti ' . $icon . ' fs-1 ' . $color . '"></i><div>'
                . '<div class="text-uppercase text-muted small">' . $e($title) . '</div>'
                . '<div class="h2 m-0 ' . $color . '">' . $e($value) . '</div>'
                . '<div class="text-muted small">' . $e($sub) . '</div></div></div></div></div></div>';
        }
        $h .= '</div>';

        if ($m['targets'] !== []) {
            $h .= '<div class="card"><div class="card-header"><h3 class="card-title">' . $e(__('Capacity by target', 'backupinfo')) . '</h3></div><div class="card-body">';
            foreach ($m['targets'] as $t) {
                $color = ['ok' => 'bg-success', 'warning' => 'bg-warning', 'critical' => 'bg-danger'][$t['level']];
                $h .= '<div class="mb-3"><div class="d-flex flex-wrap justify-content-between gap-2 mb-1"><div>'
                    . '<strong>' . $e($t['name']) . '</strong> <span class="badge bg-secondary-lt">' . $e($t['kind']) . '</span>'
                    . ($t['online'] === 'no' ? ' <span class="badge bg-danger-lt">' . $e(__('Offline', 'backupinfo')) . '</span>' : '')
                    . ' <span class="text-muted small">' . $e(trim($t['type'] . ($t['node'] !== '' ? ' · ' . $t['node'] : '') . ' · ' . $t['connection'], ' ·')) . '</span></div>'
                    . '<div class="text-muted small">' . $e(self::line($t)) . '</div></div>';
                if ($t['pct'] !== null) {
                    $h .= '<div class="progress progress-lg" style="height:1.5rem" role="progressbar" aria-valuenow="' . $e($t['pct']) . '" aria-valuemin="0" aria-valuemax="100" aria-label="' . $e($t['name']) . '">'
                        . '<div class="progress-bar ' . $color . '" style="width: ' . $e(min(100, max(0, $t['pct']))) . '%; font-size:.8rem; font-weight:600">' . $e(sprintf('%.1f%%', $t['pct'])) . '</div></div>';
                } else {
                    $h .= '<div class="text-muted small">' . $e(__('Capacity not reported by the backup system', 'backupinfo')) . '</div>';
                }
                if ($t['jobs'] !== '') {
                    $h .= '<div class="text-muted small mt-1">' . $e(sprintf(__('Jobs writing to it: %s', 'backupinfo'), $t['jobs'])) . '</div>';
                }
                $h .= '</div>';
            }
            $h .= '</div></div>';
        }
        return $h . '</div>';
    }

    /** "35.2 TB of 43.7 TB · +1.2 TB in 30 days · full in about 120 days" */
    public static function line(array $t): string
    {
        if ($t['total'] <= 0) {
            return '';
        }
        $parts = [sprintf('%s of %s', Summary::human($t['used']), Summary::human($t['total']))];
        if ($t['growth'] !== null) {
            $parts[] = sprintf('%s%s in %d days', $t['growth'] >= 0 ? '+' : '-', Summary::human(abs($t['growth'])), $t['span']);
        }
        if ($t['fullDays'] !== null) {
            $parts[] = sprintf('full in about %d days', $t['fullDays']);
        }
        return implode(' · ', $parts);
    }
}
