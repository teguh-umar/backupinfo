<?php

namespace GlpiPlugin\Backupinfo\Tickets;

/**
 * Which open plugin Incidents to close (0.6.0-rc11, user ruling 2026-12-10, on by default): one
 * whose job later succeeded on that Computer, after the Incident's last failure. Incidents opened
 * by 0.6.0-rc10 (one per failed run) are closed the same way. Problems are never closed. Success only:
 * a Warning run does not close it. Replaces the "Backup succeeded again" follow-up of 0.4.0-rc3.
 * Pure.
 */
final class ClosePlan
{
    /**
     * @param list<array{tickets_id: int, key: string, last_failure: string}> $open open plugin Incidents
     * @param list<array<string, mixed>> $rows resolved run x Computer rows (RunResolve)
     * @return list<array{tickets_id: int, content: string}>
     */
    public static function plan(array $open, array $rows): array
    {
        /** @var array<string, list<array<string, mixed>>> $ok key => successful rows */
        $ok = [];
        foreach ($rows as $r) {
            $c = (int) ($r['computers_id'] ?? 0);
            if ($c > 0 && strtolower((string) ($r['item_status'] ?? '')) === 'success') {
                $ok[IncidentPlan::key($c, (string) $r['job_name'])][] = $r;
            }
        }

        $out = [];
        foreach ($open as $i) {
            $best = null;
            foreach ($ok[$i['key']] ?? [] as $r) {
                if ((string) $r['start_time'] > $i['last_failure'] && ($best === null || (string) $r['start_time'] < (string) $best['start_time'])) {
                    $best = $r;
                }
            }
            if ($best !== null) {
                $out[] = [
                    'tickets_id' => $i['tickets_id'],
                    'content'    => '<p>' . htmlspecialchars(sprintf(
                        'Backup succeeded again at %s (job %s, VM %s). Closed automatically by Backup Info.',
                        ((string) ($best['finish_time'] ?? '')) ?: $best['start_time'],
                        $best['job_name'],
                        $best['vm_name'] ?? ''
                    ), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>',
                ];
            }
        }
        return $out;
    }
}
