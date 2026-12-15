<?php

namespace GlpiPlugin\Backupinfo\Vinchin;

use GlpiPlugin\Backupinfo\Source\Run;
use GlpiPlugin\Backupinfo\Text;

/**
 * One Data Verification run's report (VerifyReport::parse) -> RestoreTest inputs, one per verified
 * object whose name is a Computer in $computerByName (0.6.0-rc7, user 2026-12-10). Pure.
 *
 * The run is found through /jobs/history (job_type "Verification"); its report comes from
 * GET /verification/job/report?history_id=<the run's numeric job_uuid> (VM probe 2026-12-10).
 * A check reading "Skip" or "--" is not counted; a row without any readable check is skipped.
 */
final class VerifyRunMapper
{
    /** Report fields that count as checks, in report order. */
    public const CHECKS = ['Status', 'Screenshot', 'Network Verification', 'Heartbeat Test', 'Integrity Check', 'Virus Scan'];

    /** Fields copied into the comment after the checks. */
    private const DETAILS = ['Job Name', 'Time Point', 'Number Of Infected Files'];

    /**
     * @param array{id: string, job_name?: string, start?: ?string, end?: ?string} $run
     * @param array{summary: array<string,string>, objects: list<array{name: string, fields: array<string,string>}>} $report
     * @param array<string, int> $computerByName lowercased name => computers_id
     * @return list<array<string, mixed>> RestoreTest inputs (with _object, the verified object's name)
     */
    public static function inputs(array $run, array $report, array $computerByName): array
    {
        $out = [];
        foreach ($report['objects'] as $object) {
            $name       = trim((string) $object['name']);
            $computerId = $computerByName[mb_strtolower($name)] ?? 0;
            if ($name === '' || $computerId <= 0) {
                continue;
            }
            $f    = $object['fields'];
            $date = RunMapper::time($f['End Time'] ?? null) ?? RunMapper::time($run['end'] ?? null)
                ?? RunMapper::time($f['Start Time'] ?? null) ?? RunMapper::time($run['start'] ?? null);
            if ($date === null) {
                continue;
            }

            $ok    = 0;
            $bad   = 0;
            $lines = [];
            foreach (self::CHECKS as $label) {
                $text = Text::plain((string) ($f[$label] ?? ''), 60);
                if ($text === '' || $text === '--' || preg_match('/^skip/i', $text) === 1) {
                    continue;
                }
                $lines[] = $label . ': ' . $text;
                match (RunMapper::status($text)) {
                    Run::SUCCESS              => $ok++,
                    Run::FAILED, Run::ABORTED => $bad++,
                    default                   => null,
                };
            }
            if ($ok + $bad === 0) {
                continue;
            }
            foreach (self::DETAILS as $label) {
                $text = Text::plain((string) ($f[$label] ?? ''), 120);
                if ($text !== '' && $text !== '--') {
                    $lines[] = $label . ': ' . $text;
                }
            }

            $runId = trim((string) $run['id']);
            $out[] = [
                'computers_id' => $computerId,
                'date'         => substr($date, 0, 10),
                'method'       => 'vinchin_verify',
                'result'       => $bad === 0 ? 'pass' : ($ok === 0 ? 'fail' : 'partial'),
                'source'       => 'vinchin',
                'source_ref'   => mb_substr('vrun:' . $runId . ':' . mb_strtolower($name), 0, 128),
                'comment'      => sprintf('Vinchin data verification job %s, run %s, finished %s. ', Text::plain((string) ($run['job_name'] ?? ''), 120), $runId, $date)
                    . implode('; ', $lines) . '.',
                '_object'      => $name,
            ];
        }
        return $out;
    }
}
