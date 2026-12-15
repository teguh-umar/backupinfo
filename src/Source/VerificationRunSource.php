<?php

namespace GlpiPlugin\Backupinfo\Source;

/**
 * A source whose verification jobs (a VM booted from a backup, screenshot, network and heartbeat
 * checks) can become restore-test records with the job's report as evidence (0.6.0-rc7).
 * Vinchin implements this (Data Verification jobs).
 */
interface VerificationRunSource
{
    /**
     * Finished verification runs, newest first. Never throws.
     *
     * @return array{runs: list<array{id: string, job_name: string, start: ?string, end: ?string}>, error: string}
     */
    public function verificationRuns(): array;

    /**
     * One run's evidence: RestoreTest inputs for the objects that are Computers in
     * $computerByName, and the report as data (summary, objects, screenshots) for the PDF.
     * `empty` is true when the source gave no usable report yet (try again later). Never throws.
     *
     * @param array{id: string, job_name: string, start: ?string, end: ?string} $run
     * @param array<string, int> $computerByName lowercased name => computers_id
     * @return array{inputs: list<array<string,mixed>>, report: array<string,mixed>, empty: bool, error: string}
     */
    public function verificationRunEvidence(array $run, array $computerByName): array;
}
