<?php

namespace GlpiPlugin\Backupinfo\Sync;

/**
 * Restore-point verifications (/backup_data/verify_history) as restore-test records.
 * The row-to-input mapping lives in the brand's VerifyMapper. This class keeps only the
 * round-robin batch() helper and the PER_RUN cap; it names no brand.
 */
final class VerifyImport
{
    /** Verification reads per cron run; objects are taken round-robin. */
    public const PER_RUN = 50;

    /** Verification-run reports read per cron run (0.6.0-rc7; one report is about 300 KB). */
    public const REPORTS_PER_RUN = 10;

    /** Runs remembered as read ("connection:run"), newest kept. */
    public const SEEN_MAX = 1000;

    /** A run whose report stays empty this long after it ended is given up (marked read). */
    public const EMPTY_GIVE_UP_S = 2 * 86400;

    /**
     * A run with a verified object that is not (yet) a Computer that must be backed up is read again
     * at later syncs until this long after it ended (0.6.0-rc10: a Computer set to "must be backed
     * up" after the first read was missed for good).
     */
    public const UNMATCHED_RETRY_S = 30 * 86400;

    /** @return array<string, true> the stored list of read runs; bad JSON = none */
    public static function seen(mixed $stored): array
    {
        $list = is_string($stored) && $stored !== '' ? json_decode($stored, true) : [];
        return is_array($list) ? array_fill_keys(array_map('strval', array_filter($list, 'is_scalar')), true) : [];
    }

    /** @param array<string, true> $seen @return string JSON of the newest SEEN_MAX keys (insertion order) */
    public static function seenValue(array $seen): string
    {
        return (string) json_encode(array_slice(array_keys($seen), -self::SEEN_MAX));
    }

    /**
     * Round-robin slice of $n keys from $cursor (wrapping), and the next cursor.
     *
     * @param list<string> $keys
     * @return array{0: list<string>, 1: int}
     */
    public static function batch(array $keys, int $cursor, int $n): array
    {
        $count = count($keys);
        if ($count === 0) {
            return [[], 0];
        }
        $cursor = $cursor >= $count || $cursor < 0 ? 0 : $cursor;
        $out    = [];
        for ($i = 0; $i < min($n, $count); $i++) {
            $out[] = $keys[($cursor + $i) % $count];
        }
        return [$out, ($cursor + count($out)) % $count];
    }
}
