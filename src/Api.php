<?php

namespace GlpiPlugin\Backupinfo;

use GlpiPlugin\Backupinfo\Sync\DbObjectStore;

/**
 * Public, versioned read API of Backup Info for other plugins (grcbridge, which feeds grcmanager).
 *
 * Contract (agreed with grcbridge and grcmanager, user approval 2026-12-10):
 * - REVISION only goes up. Keys are only added, never removed or renamed. A caller checks
 *   `class_exists(Api::class) && Api::REVISION >= n`.
 * - Session-free: callable from cron. $entityIds null = every entity; a list = those entities only.
 *   No right check. The caller decides who sees what it passes on.
 * - Never throws: on any error the empty shape comes back with ok=false and a short error.
 * - Freshness: synced_at is the OLDEST last_sync of the active connections (null when one never
 *   synced). sync_ok is true only when every active connection's last sync ended ok.
 * - Dates are 'Y-m-d H:i:s' strings, as GLPI stores them, or null.
 *
 * The internal classes (Policy, Rpo, Sync\DbObjectStore) are not part of this contract.
 */
final class Api
{
    public const REVISION = 1;

    public const RESULT_SUCCESS = 'success';
    public const RESULT_WARNING = 'warning';
    public const RESULT_FAILED  = 'failed';
    public const RESULT_UNKNOWN = 'unknown';

    private const OBJECTS = 'glpi_plugin_backupinfo_objects';
    private const CONNECTIONS = 'glpi_plugin_backupinfo_connections';

    /**
     * Backup coverage of the Computers that must be backed up (Backup Info's own scope and RPO
     * rule, as on its Coverage page), in the given entities.
     *
     * @param list<int>|null $entityIds
     * @return array{ok:bool, error:string, mandatory:int, protected:int, expired:int, none:int, synced_at:?string, sync_ok:bool}
     */
    public static function coverage(?array $entityIds = null): array
    {
        $empty = ['ok' => false, 'error' => '', 'mandatory' => 0, 'protected' => 0, 'expired' => 0, 'none' => 0, 'synced_at' => null, 'sync_ok' => false];
        try {
            $fresh = self::freshness(self::connections());
            $ids   = array_keys(self::computers(Policy::fromConfig()->mandatoryIds(), $entityIds));
            $count = Policy::countCoverage($ids, Policy::groupByItem((new DbObjectStore())->matched()), Rpo::fromConfig(), time());
            return ['ok' => true, 'error' => ''] + $count + $fresh;
        } catch (\Throwable $e) {
            return ['error' => self::error($e)] + $empty;
        }
    }

    /**
     * One row per backup object and job, for Backup jobs only (copies are left out) and never an
     * object deleted on the backup server. With $entityIds null, objects without a Computer come
     * too (computers_id 0, entities_id null); with a list, only objects whose Computer is in it.
     *
     * Row: name, ip, job_name, computers_id, entities_id, source_type, last_success, last_attempt,
     * last_result (success | warning | failed | unknown), failed (the object's broken-chain flag).
     *
     * @param list<int>|null $entityIds
     * @return array{ok:bool, error:string, synced_at:?string, sync_ok:bool, rows:list<array<string,mixed>>}
     */
    public static function backupObjects(?array $entityIds = null): array
    {
        $empty = ['ok' => false, 'error' => '', 'synced_at' => null, 'sync_ok' => false, 'rows' => []];
        try {
            global $DB;

            $conns = self::connections();
            $fresh = self::freshness($conns);
            if ($conns === []) {
                return ['ok' => true, 'error' => ''] + $fresh + ['rows' => []];
            }
            $types = array_map(static fn(array $c): string => (string) $c['type'], $conns);

            $objects = [];
            foreach ($DB->request([
                'SELECT' => ['id', 'connections_id', 'name', 'ip', 'job_name', 'job_type', 'last_backup', 'abnormal_chain', 'itemtype', 'items_id'],
                'FROM'   => self::OBJECTS,
                'WHERE'  => ['connections_id' => array_keys($conns), 'source_deleted' => 0],
                'ORDER'  => ['name', 'job_name'],
            ]) as $row) {
                if (!self::isCopy((string) ($row['job_type'] ?? ''))) {
                    $objects[] = $row;
                }
            }

            $computerIds = [];
            foreach ($objects as $o) {
                if ((string) $o['itemtype'] === 'Computer' && (int) $o['items_id'] > 0) {
                    $computerIds[] = (int) $o['items_id'];
                }
            }
            $entities = self::computers($computerIds, null);
            $last     = ObjectsView::lastRuns(self::runRows(array_keys($conns)), $objects);

            return ['ok' => true, 'error' => ''] + $fresh + ['rows' => self::rows($objects, $last, $entities, $types, $entityIds)];
        } catch (\Throwable $e) {
            return ['error' => self::error($e)] + $empty;
        }
    }

    // --- pure parts (tested offline) ---------------------------------------------------------

    /**
     * @param list<array<string, mixed>> $objects rows of the objects table
     * @param array<int, array<string, mixed>> $lastRuns object id => newest run (ObjectsView::lastRuns)
     * @param array<int, int> $entities Computer id => entities_id (live Computers only)
     * @param array<int, string> $types connection id => source type
     * @param list<int>|null $entityIds
     * @return list<array<string, mixed>>
     */
    public static function rows(array $objects, array $lastRuns, array $entities, array $types, ?array $entityIds): array
    {
        $want = $entityIds === null ? null : array_flip(array_map('intval', $entityIds));
        $out  = [];
        foreach ($objects as $o) {
            $cid    = (string) ($o['itemtype'] ?? '') === 'Computer' ? (int) ($o['items_id'] ?? 0) : 0;
            $entity = $entities[$cid] ?? null;
            if ($entity === null) {
                $cid = 0; // no Computer, or a deleted or template one
            }
            if ($want !== null && ($entity === null || !isset($want[$entity]))) {
                continue;
            }
            $run     = $lastRuns[(int) ($o['id'] ?? 0)] ?? null;
            $broken  = !empty($o['abnormal_chain']);
            $success = trim((string) ($o['last_backup'] ?? ''));
            $attempt = trim((string) ($run['start_time'] ?? ''));
            $out[] = [
                'name'         => (string) ($o['name'] ?? ''),
                'ip'           => (string) ($o['ip'] ?? ''),
                'job_name'     => (string) ($o['job_name'] ?? ''),
                'computers_id' => $cid,
                'entities_id'  => $entity,
                'source_type'  => $types[(int) ($o['connections_id'] ?? 0)] ?? '',
                'last_success' => $success === '' ? null : $success,
                'last_attempt' => $attempt === '' ? null : $attempt,
                'last_result'  => self::result($run, $broken),
                'failed'       => $broken,
            ];
        }
        return $out;
    }

    /**
     * The newest run's result as an explicit string, never 0/1 or a bool. The VM's own status in
     * the run wins over the run's. A broken backup chain lifts success to warning, never lowers
     * failed.
     *
     * @param array<string, mixed>|null $run
     */
    public static function result(?array $run, bool $brokenChain): string
    {
        $status = $run === null ? '' : ObjectsView::result($run);
        $result = match (true) {
            $status === ''                                                   => self::RESULT_UNKNOWN,
            preg_match('/fail|abort|error|terminat/', $status) === 1         => self::RESULT_FAILED,
            preg_match('/abnormal|warn|partial/', $status) === 1             => self::RESULT_WARNING,
            preg_match('/^(success|succeeded|successful|completed|ok)$/', $status) === 1 => self::RESULT_SUCCESS,
            default                                                          => self::RESULT_UNKNOWN,
        };
        return $result === self::RESULT_SUCCESS && $brokenChain ? self::RESULT_WARNING : $result;
    }

    /**
     * @param array<int, array<string, mixed>> $connections active connections: last_sync, last_status
     * @return array{synced_at:?string, sync_ok:bool}
     */
    public static function freshness(array $connections): array
    {
        if ($connections === []) {
            return ['synced_at' => null, 'sync_ok' => false];
        }
        $oldest = null;
        $ok     = true;
        foreach ($connections as $c) {
            $sync = trim((string) ($c['last_sync'] ?? ''));
            if ($sync === '') {
                $oldest = null;
                $ok     = false;
                break;
            }
            $oldest = $oldest === null || $sync < $oldest ? $sync : $oldest;
            $ok     = $ok && (string) ($c['last_status'] ?? '') === 'ok';
        }
        return ['synced_at' => $oldest, 'sync_ok' => $ok];
    }

    /** A copy or replica job (tape or offsite copy), left out of the backup rows. */
    public static function isCopy(string $jobType): bool
    {
        return preg_match('/copy|replica/i', $jobType) === 1;
    }

    // --- GLPI reads ------------------------------------------------------------------------

    /** @return array<int, array<string, mixed>> active connections by id */
    private static function connections(): array
    {
        global $DB;

        $out = [];
        foreach ($DB->request(['SELECT' => ['id', 'type', 'last_sync', 'last_status'], 'FROM' => self::CONNECTIONS, 'WHERE' => ['is_active' => 1]]) as $c) {
            $out[(int) $c['id']] = $c;
        }
        return $out;
    }

    /**
     * Live Computers (not deleted, not template) among $ids, in $entityIds when given.
     *
     * @param list<int> $ids
     * @param list<int>|null $entityIds
     * @return array<int, int> id => entities_id
     */
    private static function computers(array $ids, ?array $entityIds): array
    {
        global $DB;

        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
        $out = [];
        if ($ids === [] || $entityIds === []) {
            return $out;
        }
        foreach (array_chunk($ids, 500) as $chunk) {
            $where = ['id' => $chunk, 'is_deleted' => 0, 'is_template' => 0];
            if ($entityIds !== null) {
                $where['entities_id'] = array_values(array_map('intval', $entityIds));
            }
            foreach ($DB->request(['SELECT' => ['id', 'entities_id'], 'FROM' => 'glpi_computers', 'WHERE' => $where]) as $row) {
                $out[(int) $row['id']] = (int) $row['entities_id'];
            }
        }
        return $out;
    }

    /**
     * Newest stored runs per connection, VM name and job (the same two reads as the Backup
     * objects page): the newest start times first, then their rows.
     *
     * @param list<int> $connIds
     * @return list<array<string, mixed>>
     */
    private static function runRows(array $connIds): array
    {
        global $DB;

        $times = [];
        foreach ($DB->request([
            'SELECT'     => ['r.connections_id', 'i.vm_name', 'r.job_name', \Glpi\DBAL\QueryFunction::max('r.start_time', 'last')],
            'FROM'       => 'glpi_plugin_backupinfo_runs_items AS i',
            'INNER JOIN' => ['glpi_plugin_backupinfo_runs AS r' => ['ON' => ['i' => 'runs_id', 'r' => 'id']]],
            'WHERE'      => ['r.connections_id' => $connIds],
            'GROUPBY'    => ['r.connections_id', 'i.vm_name', 'r.job_name'],
        ]) as $row) {
            if (!empty($row['last'])) {
                $times[(string) $row['last']] = true;
            }
        }
        $rows = [];
        foreach (array_chunk(array_keys($times), 500) as $chunk) {
            foreach ($DB->request([
                'SELECT'     => ['r.connections_id', 'i.vm_name', 'r.job_name', 'r.start_time', 'r.finish_time', 'r.status', 'i.item_status'],
                'FROM'       => 'glpi_plugin_backupinfo_runs_items AS i',
                'INNER JOIN' => ['glpi_plugin_backupinfo_runs AS r' => ['ON' => ['i' => 'runs_id', 'r' => 'id']]],
                'WHERE'      => ['r.connections_id' => $connIds, 'r.start_time' => $chunk],
            ]) as $row) {
                $rows[] = $row;
            }
        }
        return $rows;
    }

    private static function error(\Throwable $e): string
    {
        return mb_substr(get_class($e) . ': ' . $e->getMessage(), 0, 300);
    }
}
