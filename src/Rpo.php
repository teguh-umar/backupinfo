<?php

namespace GlpiPlugin\Backupinfo;

/**
 * The age limit for one backup object: its job's schedule interval plus a grace, read from the
 * backup system (schedule_hours, set by sync), or the global RPO when the schedule is unknown.
 * Job names do not follow the real schedule (user, 2026-11-02), so they are never parsed.
 *
 * No limit at all (hoursFor() null, "not monitored", user 2026-12-10, mainly development servers):
 * - schedule_hours 0: every job of the object is one-time or manual, so there is no schedule
 *   to be late against (sync sets it; null stays "unknown" and uses the global RPO);
 * - a per-Computer override of 0 hours (TABLE). An override above 0 replaces the limit.
 * An object without a limit still needs a backup: with none it is "no backup", never protected.
 * Pure apart from fromConfig(), get() and set().
 */
final class Rpo
{
    public const DEFAULT_GLOBAL = 26;
    public const DEFAULT_GRACE  = 24;
    public const GRACE_MAX      = 168;

    public const SOURCE_SCHEDULE = 'schedule';
    public const SOURCE_GLOBAL   = 'global';
    public const SOURCE_ONE_TIME = 'one_time';
    public const SOURCE_COMPUTER = 'computer';

    /** schedule_hours of an object whose jobs are all one-time or manual */
    public const NO_SCHEDULE = 0;

    /** Per-Computer override (hours, 0 = not monitored); no row = from the schedule */
    public const TABLE        = 'glpi_plugin_backupinfo_rpooverrides';
    public const OVERRIDE_MAX = 8784;

    /** @param array<int, int> $overrides computers_id => hours (0 = not monitored) */
    public function __construct(
        public readonly int $globalHours,
        public readonly int $graceHours = self::DEFAULT_GRACE,
        public readonly array $overrides = [],
    ) {
    }

    /** An int is the global RPO with the default grace (job schedules still apply). */
    public static function of(int|self $rpo): self
    {
        return $rpo instanceof self ? $rpo : new self($rpo);
    }

    public static function fromConfig(): self
    {
        return self::fromValues(\Config::getConfigurationValues('plugin:backupinfo', ['rpo_hours', 'rpo_grace_hours']), self::readOverrides());
    }

    /**
     * @param array<string, mixed> $cfg rpo_hours, rpo_grace_hours; bad or missing values use the defaults
     * @param array<int, int> $overrides computers_id => hours
     */
    public static function fromValues(array $cfg, array $overrides = []): self
    {
        $global = (int) ($cfg['rpo_hours'] ?? self::DEFAULT_GLOBAL);
        $raw    = $cfg['rpo_grace_hours'] ?? null;
        $grace  = ($raw === null || $raw === '' || (int) $raw < 0 || (int) $raw > self::GRACE_MAX) ? self::DEFAULT_GRACE : (int) $raw;
        return new self($global > 0 ? $global : self::DEFAULT_GLOBAL, $grace, $overrides);
    }

    /**
     * Age limit in hours, or null when the object is not monitored (no RPO alarm).
     *
     * @param array<string, mixed> $object row with schedule_hours (null or '' = unknown, 0 = one-time/manual)
     *                                     and items_id (+ itemtype) for the per-Computer override
     */
    public function hoursFor(array $object): ?int
    {
        $override = $this->override($object);
        if ($override !== null) {
            return $override === 0 ? null : $override;
        }
        $schedule = self::schedule($object);
        if ($schedule === self::NO_SCHEDULE) {
            return null;
        }
        return $schedule === null ? $this->globalHours : $schedule + $this->graceHours;
    }

    public function monitored(array $object): bool
    {
        return $this->hoursFor($object) !== null;
    }

    public function sourceFor(array $object): string
    {
        if ($this->override($object) !== null) {
            return self::SOURCE_COMPUTER;
        }
        return match (self::schedule($object)) {
            null              => self::SOURCE_GLOBAL,
            self::NO_SCHEDULE => self::SOURCE_ONE_TIME,
            default           => self::SOURCE_SCHEDULE,
        };
    }

    /** "360 h (schedule 336 h + 24 h)", "26 h (global)", "not monitored (one-time or manual job)", for tables. */
    public function label(array $object): string
    {
        $override = $this->override($object);
        if ($override !== null) {
            return $override === 0 ? 'not monitored (set for this computer)' : sprintf('%d h (set for this computer)', $override);
        }
        $schedule = self::schedule($object);
        return match (true) {
            $schedule === null              => sprintf('%d h (global)', $this->globalHours),
            $schedule === self::NO_SCHEDULE => 'not monitored (one-time or manual job)',
            default                         => sprintf('%d h (schedule %d h + %d h)', $schedule + $this->graceHours, $schedule, $this->graceHours),
        };
    }

    /** The per-Computer override of the object's Computer, or null. */
    private function override(array $object): ?int
    {
        if ($this->overrides === [] || (string) ($object['itemtype'] ?? 'Computer') !== 'Computer') {
            return null;
        }
        $id = (int) ($object['items_id'] ?? 0);
        return $id > 0 && isset($this->overrides[$id]) ? max(0, (int) $this->overrides[$id]) : null;
    }

    /** null = unknown, NO_SCHEDULE = one-time/manual jobs, else the interval in hours */
    private static function schedule(array $object): ?int
    {
        $value = $object['schedule_hours'] ?? null;
        if ($value === null || $value === '' || (int) $value < 0) {
            return null;
        }
        return (int) $value;
    }

    /**
     * A per-Computer override typed in a form: blank = none (from the schedule), else 0..OVERRIDE_MAX.
     *
     * @return array{ok: bool, hours: ?int}
     */
    public static function parseOverride(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return ['ok' => true, 'hours' => null];
        }
        if (preg_match('/^\d{1,4}$/', $raw) !== 1 || (int) $raw > self::OVERRIDE_MAX) {
            return ['ok' => false, 'hours' => null];
        }
        return ['ok' => true, 'hours' => (int) $raw];
    }

    public static function get(int $computerId): ?int
    {
        return self::readOverrides($computerId)[$computerId] ?? null;
    }

    /** null removes the override (the schedule or global RPO applies again). */
    public static function set(int $computerId, ?int $hours): void
    {
        global $DB;

        $DB->delete(self::TABLE, ['computers_id' => $computerId]);
        if ($hours !== null) {
            $DB->insert(self::TABLE, ['computers_id' => $computerId, 'hours' => $hours]);
        }
    }

    /** @return array<int, int> computers_id => hours; [] before the table exists (not yet upgraded) */
    private static function readOverrides(?int $computerId = null): array
    {
        global $DB;

        if (!isset($DB) || !$DB->tableExists(self::TABLE)) {
            return [];
        }
        $out = [];
        foreach ($DB->request(['FROM' => self::TABLE] + ($computerId === null ? [] : ['WHERE' => ['computers_id' => $computerId]])) as $row) {
            $out[(int) $row['computers_id']] = (int) $row['hours'];
        }
        return $out;
    }
}
