<?php

namespace GlpiPlugin\Backupinfo\Sync;

/**
 * Stored audit events (copy runs, job and system logs, system alarms). Append-only: an event is
 * stored once, as first seen. The one exception (0.6.0-rc8) is a system alarm's status, which the
 * backup system changes when the alarm is solved: refreshStatus() follows it and keeps the first
 * status as status_was (EventSync::mergeStatus).
 */
interface EventStore
{
    /** Newest stored event time of this kind for the connection, or null when none. */
    public function latest(int $connectionId, string $kind): ?string;

    /** Stores the event unless its fingerprint is already there (then false). */
    public function insert(int $connectionId, string $kind, string $time, string $fingerprint, array $data): bool;

    /** Updates a stored event's status when it changed (then true); everything else stays as first seen. */
    public function refreshStatus(int $connectionId, string $kind, string $fingerprint, string $status, string $at): bool;

    /** Deletes events older than $months months before $nowS; 0 = keep all. */
    public function purgeOlderThan(int $months, int $nowS): int;
}
