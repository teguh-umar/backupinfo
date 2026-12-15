<?php

namespace GlpiPlugin\Backupinfo\Vinchin;

use GlpiPlugin\Backupinfo\Source\AuditProbeableSource;
use GlpiPlugin\Backupinfo\Source\AuditSource;
use GlpiPlugin\Backupinfo\Source\Event;
use GlpiPlugin\Backupinfo\Source\Target;
use GlpiPlugin\Backupinfo\Source\BackupObject;
use GlpiPlugin\Backupinfo\Source\BackupSource;
use GlpiPlugin\Backupinfo\Source\PartialFetch;
use GlpiPlugin\Backupinfo\Source\ProbeableSource;
use GlpiPlugin\Backupinfo\Source\Run;
use GlpiPlugin\Backupinfo\Source\RunHistorySource;
use GlpiPlugin\Backupinfo\Text;
use GlpiPlugin\Backupinfo\Source\VerificationRunSource;
use GlpiPlugin\Backupinfo\Source\VerifyingSource;
use GlpiPlugin\Backupinfo\Vinchin\AlarmJoin;
use GlpiPlugin\Backupinfo\Vinchin\VerifyMapper;

final class VinchinSource implements BackupSource, ProbeableSource, AuditProbeableSource, PartialFetch, RunHistorySource, AuditSource, VerifyingSource, VerificationRunSource
{
    /** true when the last fetch() came from the job-history fallback (recent VM jobs only) */
    private bool $partial = false;

    /** @var list<string> */
    private array $scheduleErrors = [];
    private array $storageErrors = [];

    /** login mode: true once this instance holds a token */
    private bool $loggedIn = false;

    /** Connection form fields for this type. */
    public const FORM_FIELDS = ['host', 'verify_tls', 'auth_mode', 'api_key', 'username', 'password'];

    /** Default values for a new connection of this type. */
    public const DEFAULTS = ['auth_mode' => 'api_key'];

    /** Declared audit gaps, section key => one sentence. None for Vinchin. */
    public const GAPS = [];

    private const ITEMS_PATH   = '/backup_data/items/list';
    private const HISTORY_PATH = '/jobs/history';
    private const JOBS_PATH    = '/jobs';
    private const STORAGES_PATH  = '/storages';
    private const TAPE_JOBS_PATH = '/tapes/job';

    /** storage_type codes (v9 RESTful API doc, "Storage Device Category"). */
    private const STORAGE_TYPES = [
        1 => 'Local disk', 2 => 'LVM', 3 => 'Local partition', 4 => 'Fibre Channel', 5 => 'iSCSI', 6 => 'NFS',
        7 => 'CIFS', 8 => 'Off-site', 9 => 'Cloud', 10 => 'Tape', 11 => 'Local directory', 12 => 'Huawei CBR',
        13 => 'Parallel file system',
    ];

    /** Body of the console's Backup Object menu with no filter (vinchin-openapi.yaml). */
    private const ITEMS_FILTER = [
        'search' => '',
        'sort' => 'item_name',
        'order' => 'desc',
        'module_type' => [],
        'storage_uuid' => [],
        'task_type' => [],
        'operation_status' => [],
        'status' => [],
        'sub_module_type' => [],
    ];

    /** @var callable(): list<string> */
    private $vmNames;

    /**
     * @param bool $useLogin true = username/password mode, login() runs before fetching
     * @param callable(): list<string> $vmNames Computer names used by the job-history fallback
     */
    public function __construct(private Client $client, private bool $useLogin, callable $vmNames)
    {
        $this->vmNames = $vmNames;
    }

    public function lastFetchWasPartial(): bool
    {
        return $this->partial;
    }

    public function fetch(): array
    {
        $this->partial = false;
        if ($this->useLogin) {
            $this->client->login();
            $this->loggedIn = true;
        }

        try {
            $rows = $this->client->postPaged(self::ITEMS_PATH, self::ITEMS_FILTER);
            $objects = $this->withSchedules(ItemMapper::map($rows));
        } catch (\RuntimeException $itemsError) {
            // Backup Object refused: fall back to the job history below.
        }
        if (isset($objects)) {
            return $this->withStorages($objects);
        }

        $names = array_values(($this->vmNames)());
        if ($names === []) {
            throw new \RuntimeException('Vinchin items list failed (' . $itemsError->getMessage() . ') and the job history fallback needs Computer names, but there are none', 0, $itemsError);
        }

        $params = ['search' => '', 'sort' => 'start_time', 'order' => 'desc'];
        try {
            $rows = $this->client->getPaged('/jobs/history', $params);
        } catch (\RuntimeException) {
            unset($params['sort']);
            try {
                $rows = $this->client->getPaged('/jobs/history', $params);
            } catch (\RuntimeException $historyError) {
                throw new \RuntimeException('Vinchin items list failed (' . $itemsError->getMessage() . '); job history also failed (' . $historyError->getMessage() . ')', 0, $itemsError);
            }
        }

        $this->partial = true;
        return $this->withSchedules(JobHistoryMapper::map($rows, $names, time()));
    }

    /** Errors of the last fetch()'s storage lookup (those rows show no storage). */
    public function storageErrors(): array
    {
        return $this->storageErrors;
    }

    /**
     * Sets each object's storage: the item list asked once per storage (storage_uuid filter, the
     * API gives no storage on an item or a job), then the tape group of copy jobs still without
     * one (/tapes/job). Never throws: a refused read leaves those rows without a storage.
     *
     * @param list<BackupObject> $objects
     * @return list<BackupObject>
     */
    private function withStorages(array $objects): array
    {
        $this->storageErrors = [];
        try {
            $storages = $this->client->getPaged(self::STORAGES_PATH, [], 100, 1000);
        } catch (\RuntimeException $e) {
            $this->storageErrors[] = 'storage list: ' . $e->getMessage();
            $storages = [];
        }

        /** @var array<string, array<string, true>> $labels lower source key => labels */
        $labels = [];
        foreach ($storages as $st) {
            $uuid = is_array($st) ? trim((string) ($st['storage_uuid'] ?? '')) : '';
            if ($uuid === '') {
                continue;
            }
            $name  = trim((string) ($st['storage_nickname'] ?? '')) ?: trim((string) ($st['storage_name'] ?? '')) ?: $uuid;
            $code  = (int) ($st['storage_type'] ?? 0);
            $label = $name . ' (' . (self::STORAGE_TYPES[$code] ?? ('Storage type ' . $code)) . ')';
            try {
                $rows = $this->client->postPaged(self::ITEMS_PATH, ['storage_uuid' => [$uuid]] + self::ITEMS_FILTER);
            } catch (\RuntimeException $e) {
                $this->storageErrors[] = sprintf('items on storage %s: %s', $name, $e->getMessage());
                continue;
            }
            foreach ($rows as $row) {
                if (is_array($row)) {
                    $labels[mb_strtolower(ItemMapper::sourceKey($row))][$label] = true;
                }
            }
        }

        // Tape groups of copy jobs: optional (no tape module = refused), used only where no
        // storage answered for the row.
        $tapeGroup = [];
        try {
            foreach ($this->client->getPaged(self::TAPE_JOBS_PATH, [], 100, 1000) as $job) {
                $group = is_array($job) ? trim((string) ($job['group_name'] ?? '')) : '';
                if ($group !== '' && trim((string) ($job['job_name'] ?? '')) !== '') {
                    $tapeGroup[mb_strtolower(trim((string) $job['job_name']))] = $group . ' (Tape)';
                }
            }
        } catch (\RuntimeException) {
            // no tape detail
        }

        return array_map(static function (BackupObject $o) use ($labels, $tapeGroup): BackupObject {
            $set = $labels[mb_strtolower($o->sourceKey)] ?? [];
            if ($set === []) {
                foreach (explode(',', $o->jobName) as $job) {
                    $g = $tapeGroup[mb_strtolower(trim($job))] ?? null;
                    if ($g !== null) {
                        $set[$g] = true;
                    }
                }
            }
            $names = array_keys($set);
            sort($names, SORT_STRING);
            return $o->withStorage(implode(', ', $names));
        }, $objects);
    }

    /** Errors of the last fetch()'s schedule lookup (objects then use the global RPO). */
    public function scheduleErrors(): array
    {
        return $this->scheduleErrors;
    }

    /**
     * Sets each object's schedule interval from its jobs' time_strategy. Never throws: a job
     * whose schedule cannot be read stays unknown, and the global RPO applies to it.
     *
     * @param list<BackupObject> $objects
     * @return list<BackupObject>
     */
    private function withSchedules(array $objects): array
    {
        $s = $this->schedules('', 100, 5000, null, self::wantedJobs($objects));
        $this->scheduleErrors = $s['errors'];
        return array_map(static fn(BackupObject $o): BackupObject => $o->withSchedule(ScheduleMapper::forObject($o->jobName, $s['byJob'])), $objects);
    }

    /**
     * Lowercased job names the objects name ("A, B" split, and the whole text).
     *
     * @param list<BackupObject> $objects
     * @return array<string, true>
     */
    private static function wantedJobs(array $objects): array
    {
        $wanted = [];
        foreach ($objects as $o) {
            foreach (explode(',', mb_strtolower($o->jobName)) as $name) {
                if (trim($name) !== '') {
                    $wanted[trim($name)] = true;
                }
            }
            if (trim($o->jobName) !== '') {
                $wanted[mb_strtolower(trim($o->jobName))] = true;
            }
        }
        return $wanted;
    }

    /**
     * GET /jobs, then GET /jobs/{ID} for each listed job ($wanted = lowercased names to look
     * up, null = every listed job). Never throws.
     *
     * @param array<string, true>|null $wanted
     * @return array{jobs: list<array>, details: list<array>, byJob: array<string, int>, errors: list<string>, listed: bool}
     */
    private function schedules(string $search, int $page, int $max, ?callable $stop, ?array $wanted): array
    {
        $out = ['jobs' => [], 'details' => [], 'byJob' => [], 'errors' => [], 'listed' => false];
        try {
            $out['jobs']   = $this->client->getPaged(self::JOBS_PATH, ['search' => $search], $page, $max, $stop);
            $out['listed'] = true;
        } catch (\RuntimeException $e) {
            $out['errors'][] = $e->getMessage();
            return $out;
        }

        foreach ($out['jobs'] as $job) {
            $uuid = is_array($job) ? (string) ($job['job_uuid'] ?? '') : '';
            $name = is_array($job) ? trim((string) ($job['job_name'] ?? '')) : '';
            if ($uuid === '' || ($wanted !== null && !isset($wanted[mb_strtolower($name)]))) {
                continue;
            }
            try {
                $data = $this->client->get(self::JOBS_PATH . '/' . rawurlencode($uuid));
                $data = is_array($data) ? $data : [];
                $out['details'][] = ['job_uuid' => $uuid, 'job_name' => $name] + $data;
                $hours = ScheduleMapper::jobHours($data);
                $kind  = (string) ($data['time_strategy_backup_type'] ?? 'strategy');
                if ($hours === null && $kind !== 'strategy') {
                    $out['errors'][] = sprintf('job %s: %s job, schedule kind not known (global RPO used)', $name, $kind);
                } elseif ($hours === null) {
                    // Reported, never guessed: this job's objects use the global RPO.
                    $out['errors'][] = sprintf('job %s: schedule not understood (time_strategy %s)', $name, json_encode($data['time_strategy'] ?? null));
                } elseif ($name !== '') {
                    $out['byJob'][mb_strtolower($name)] = $hours;
                }
            } catch (\RuntimeException $e) {
                $out['errors'][] = $e->getMessage();
            }
        }
        return $out;
    }

    public function probe(int $limit, string $search = ''): array
    {
        $out = ['raw' => [], 'objects' => [], 'errors' => []];

        if ($this->useLogin) {
            try {
                $this->client->login();
            } catch (\RuntimeException $e) {
                $out['errors'][] = 'login: ' . $e->getMessage();
                return $out;
            }
        }

        // A sample is one page: stop after the first request, whatever 'total' says
        $firstPageOnly = static fn(): bool => true;
        try {
            $rows = $this->client->postPaged(self::ITEMS_PATH, ['search' => $search] + self::ITEMS_FILTER, $limit, $limit, $firstPageOnly);
            $out['raw'][self::ITEMS_PATH] = $rows;
            array_push($out['objects'], ...ItemMapper::map($rows));
        } catch (\RuntimeException $e) {
            $out['errors'][] = $e->getMessage();
        }

        // Newest first, as the fetch() fallback asks; without sort Vinchin returns the oldest
        // rows (VM sample 2026-11-02). Some versions refuse sort: retry once without it.
        $params = ['search' => $search, 'sort' => 'start_time', 'order' => 'desc'];
        try {
            try {
                $rows = $this->client->getPaged(self::HISTORY_PATH, $params, $limit, $limit, $firstPageOnly);
            } catch (\RuntimeException) {
                unset($params['sort']);
                $rows = $this->client->getPaged(self::HISTORY_PATH, $params, $limit, $limit, $firstPageOnly);
            }
            $out['raw'][self::HISTORY_PATH] = $rows;
            array_push($out['objects'], ...JobHistoryMapper::map($rows, array_values(($this->vmNames)()), time()));
        } catch (\RuntimeException $e) {
            $out['errors'][] = $e->getMessage();
        }

        // Job schedules: the job list, then one detail call per job for its time_strategy
        // (type 1 daily, 2 weekly, 3 monthly; frequency; days) and next_time. Job names do not
        // follow the real schedule (user, 2026-11-02); the RPO per object comes from here.
        // With sampled objects: the whole job list, details only for their jobs, as fetch()
        // does; one page of the list showed every row as "global" (VM 2026-11-03). Without
        // objects (e.g. a job that has no backup yet): one page of jobs and their details.
        $wanted = self::wantedJobs($out['objects']);
        $s = $wanted === []
            ? $this->schedules($search, $limit, $limit, $firstPageOnly, null)
            : $this->schedules('', 100, 5000, null, $wanted); // a VM name need not be in its job name
        if ($s['listed']) {
            $out['raw'][self::JOBS_PATH] = $wanted === [] ? $s['jobs'] : array_values(array_filter(
                $s['jobs'],
                static fn($job): bool => is_array($job) && isset($wanted[mb_strtolower(trim((string) ($job['job_name'] ?? '')))])
            ));
            $out['raw'][self::JOBS_PATH . '/{ID}'] = $s['details'];
        }
        array_push($out['errors'], ...$s['errors']);
        $out['objects'] = array_map(static fn(BackupObject $o): BackupObject => $o->withSchedule(ScheduleMapper::forObject($o->jobName, $s['byJob'])), $out['objects']);

        return $out;
    }

    /**
     * Audit endpoints of the Vinchin v9 API, one page each (stage 1, user 2026-11-03). Sort
     * fields are required by these list calls; where the doc gives none, known names are
     * tried in turn. verify/virus history need a restore point (timepoint_uuid of a sampled
     * item) and copy history a copy or replica job: without one they are skipped, said so.
     */
    public function probeAudit(int $limit, string $search = ''): array
    {
        $out = ['raw' => [], 'errors' => []];

        if ($this->useLogin) {
            try {
                $this->client->login();
            } catch (\RuntimeException $e) {
                $out['errors'][] = 'login: ' . $e->getMessage();
                return $out;
            }
        }

        $firstPageOnly = static fn(): bool => true;
        $sample = function (string $label, string $path, array $params, array $sorts = [null]) use (&$out, $limit, $firstPageOnly): void {
            $last = null;
            foreach ($sorts as $sort) {
                try {
                    $out['raw'][$label] = $this->client->getPaged($path, ($sort === null ? [] : ['sort' => $sort]) + $params, $limit, $limit, $firstPageOnly);
                    return;
                } catch (\RuntimeException $e) {
                    $last = $e;
                }
            }
            $out['errors'][] = $last->getMessage();
        };
        $desc = ['search' => $search, 'order' => 'desc'];

        $sample('failed runs (' . self::HISTORY_PATH . ', job_status 4)', self::HISTORY_PATH, $desc + ['job_status' => 4], ['start_time', null]);

        // Per-VM result of one run (0.3.0 run store reads it for failed runs): the first failed run.
        $failedLabel = 'failed runs (' . self::HISTORY_PATH . ', job_status 4)';
        // A VM job's run first: a file-backup run answered "code -1" on the VM (2026-11-04).
        $firstFailed = '';
        foreach ($out['raw'][$failedLabel] ?? [] as $run) {
            $uuid = is_array($run) ? trim((string) ($run['history_uuid'] ?? '')) : '';
            if ($uuid !== '' && ($firstFailed === '' || (int) ($run['module_type_value'] ?? 0) === 2)) {
                $firstFailed = $uuid;
                if ((int) ($run['module_type_value'] ?? 0) === 2) {
                    break;
                }
            }
        }
        if ($firstFailed === '') {
            $out['errors'][] = self::HISTORY_PATH . '/{uuid}: skipped, no failed run in the sample';
        } else {
            try {
                $data = $this->client->get(self::HISTORY_PATH . '/' . rawurlencode($firstFailed));
                $list = is_array($data) ? ($data['list'] ?? ($data['rows'] ?? $data)) : [];
                $out['raw'][self::HISTORY_PATH . '/{uuid}'] = is_array($list) && array_is_list($list) ? $list : [$list];
            } catch (\RuntimeException $e) {
                $out['errors'][] = $e->getMessage();
            }
        }
        $sample('/alarm/job', '/alarm/job', $desc, ['alarm_time']);
        $sample('/alarm/system', '/alarm/system', $desc, ['alarm_time']);
        $this->probeAlarmFilter($out);
        $sample('/logs/job', '/logs/job', $desc, ['op_time']);
        $sample('/logs/system', '/logs/system', $desc, ['create_time', 'op_time']);
        $sample('/backupmanager/report/vm', '/backupmanager/report/vm', []);
        $sample('/industry/report', '/industry/report', ['search' => $search]);
        // Backup targets (0.3.0-rc5 probe): disk/NAS storages and tape.
        $sample('/backupmanager/report/storage', '/backupmanager/report/storage', ['order' => 'desc'], ['storage_name', null]);
        $sample('/storages', '/storages', []);
        $sample('/tapes/job', '/tapes/job', []);
        $sample('/tapes', '/tapes', []);

        // Verification and virus scan are per restore point: the newest one of a sampled item.
        $timepoint = '';
        try {
            foreach ($this->client->postPaged(self::ITEMS_PATH, ['search' => $search] + self::ITEMS_FILTER, $limit, $limit, $firstPageOnly) as $row) {
                $timepoint = is_array($row) ? trim((string) ($row['timepoint_uuid'] ?? '')) : '';
                if ($timepoint !== '') {
                    break;
                }
            }
        } catch (\RuntimeException $e) {
            $out['errors'][] = $e->getMessage();
        }
        foreach (['/backup_data/verify_history', '/backup_data/virus_history'] as $path) {
            if ($timepoint === '') {
                $out['errors'][] = $path . ': skipped, no restore point (timepoint_uuid) in the sample';
                continue;
            }
            try {
                $data = $this->client->get($path, ['timepoint_uuid' => $timepoint]);
                $out['raw'][$path] = is_array($data['rows'] ?? null) ? array_values($data['rows']) : (is_array($data) ? [$data] : []);
            } catch (\RuntimeException $e) {
                $out['errors'][] = $e->getMessage();
            }
        }

        $this->probeVerificationReport($out, $search);

        // Copy history (offsite copy, 3-2-1) is per copy or replica job.
        try {
            $copyJob = '';
            foreach ($this->client->getPaged(self::JOBS_PATH, ['search' => ''], 100, 100, $firstPageOnly) as $job) {
                if (is_array($job) && preg_match('/copy|replica/i', (string) ($job['job_type'] ?? '')) === 1) {
                    $copyJob = (string) ($job['job_uuid'] ?? '');
                    break;
                }
            }
            if ($copyJob === '') {
                $out['errors'][] = '/copy/job/history: skipped, no copy or replica job in the job list';
            } else {
                $sample('/copy/job/history', '/copy/job/history', ['task_uuid' => $copyJob]);
            }
        } catch (\RuntimeException $e) {
            $out['errors'][] = $e->getMessage();
        }

        return $out;
    }

    /** Runs scanned for the newest Data Verification run (probe only). */
    public const VERIFY_SCAN = 300;

    /**
     * Probe of the data verification report (0.6.0 restore evidence, user 2026-12-10). Finds the
     * newest Data Verification run in /jobs/history, then reads, for that run only: its detail,
     * the job's verified objects and GET /verification/job/report (HTML, summarized). The
     * report's history_id is undocumented beyond "historical task unique ID": history_uuid is
     * tried first, then the row's id fields, and the label names the one that answered.
     * send_flag is never sent (the POST of the same path mails the report; it is never called).
     *
     * @param array{raw: array<string, list<array>>, errors: list<string>} $out
     */
    private function probeVerificationReport(array &$out, string $search): void
    {
        $isVerify = self::isVerify(...);
        try {
            $rows = $this->client->getPaged(
                self::HISTORY_PATH,
                ['search' => $search, 'sort' => 'start_time', 'order' => 'desc'],
                100,
                self::VERIFY_SCAN,
                static fn(array $batch): bool => array_filter($batch, $isVerify) !== []
            );
        } catch (\RuntimeException $e) {
            $out['errors'][] = 'verification run (' . self::HISTORY_PATH . '): ' . $e->getMessage();
            return;
        }
        $run = null;
        foreach ($rows as $row) {
            if ($isVerify($row)) {
                $run = $row;
                break;
            }
        }
        // Backups every few hours push an older verification out of the newest runs (VM probe
        // 2026-12-10): find the verification jobs in the job list, then that job's own history.
        $run ??= $this->verificationRunByJob($out, $search, $isVerify);
        if ($run === null) {
            $out['errors'][] = '/verification/job/report: skipped, no Data Verification run in the newest '
                . count($rows) . ' runs' . ($search === '' ? '' : ' matching "' . $search . '"')
                . ', and none found through the job list';
            return;
        }
        $out['raw']['verification run (' . self::HISTORY_PATH . ', newest Data Verification)'] = [$run];

        $uuid = trim((string) ($run['history_uuid'] ?? ''));
        if ($uuid !== '') {
            try {
                $data = $this->client->get(self::HISTORY_PATH . '/' . rawurlencode($uuid));
                $list = is_array($data) ? ($data['list'] ?? ($data['rows'] ?? $data)) : [];
                $out['raw'][self::HISTORY_PATH . '/{uuid} (verification run)'] = is_array($list) && array_is_list($list) ? $list : [$list];
            } catch (\RuntimeException $e) {
                $out['errors'][] = $e->getMessage();
            }
        }

        // object_list wants the job's task uuid from the job list. /jobs/history's job_uuid is a run
        // number and answers HTTP 500 (VM probe 2026-12-10), so look the job up by its name.
        $job = trim((string) ($run['task_uuid_from_jobs'] ?? ''));
        if ($job === '') {
            $job = $this->taskUuidByName(trim((string) ($run['job_name'] ?? '')), $out);
        }
        if ($job !== '') {
            try {
                $out['raw']['/verification/job/{uuid}/object_list'] = $this->client->getPaged(
                    '/verification/job/' . rawurlencode($job) . '/object_list',
                    ['sort' => 'object_name', 'order' => 'desc', 'search' => ''],
                    20,
                    20,
                    static fn(): bool => true
                );
            } catch (\RuntimeException $e) {
                $out['errors'][] = $e->getMessage();
            }
        }

        $ids = [];
        // history_id: the doc gives an integer; /jobs/history's numeric job_uuid counts up per run (VM probe 2026-12-10)
        foreach (['history_id', 'job_uuid', 'history_uuid', 'id'] as $field) {
            $id = trim((string) ($run[$field] ?? ''));
            if ($id !== '' && !in_array($id, $ids, true)) {
                $ids[$field] = $id;
            }
        }
        // Every candidate gets its own card: an unknown id is not refused, it answers the empty
        // report template (VM probe 2026-12-10: history_uuid -> "Total Objects: 0", "Time: --").
        $errors = [];
        foreach ($ids as $field => $id) {
            try {
                $data = $this->client->get('/verification/job/report', ['history_id' => $id]);
            } catch (\RuntimeException $e) {
                $errors[] = 'history_id = ' . $field . ': ' . $e->getMessage();
                continue;
            }
            $html = VerifyReport::html($data);
            $out['raw']['/verification/job/report (history_id = ' . $field . ', summarized)'] = [
                ['history_id' => $id, 'data_type' => get_debug_type($data)]
                + ($html === '' ? ['note' => 'no HTML in data.report', 'data_keys' => is_array($data) ? array_keys($data) : []] : VerifyReport::summarize($html)),
            ];
        }
        if ($ids === []) {
            $out['errors'][] = '/verification/job/report: skipped, the verification run has no history id';
        } elseif ($errors !== []) {
            $out['errors'][] = '/verification/job/report: ' . implode('; ', $errors);
        }
    }

    /** Task uuid of a job from the job list, by its exact name; '' when not found. Never throws. */
    private function taskUuidByName(string $name, array &$out): string
    {
        if ($name === '') {
            return '';
        }
        try {
            foreach ($this->client->getPaged(self::JOBS_PATH, ['search' => $name], 100, 300) as $job) {
                if (is_array($job) && trim((string) ($job['job_name'] ?? '')) === $name) {
                    return trim((string) ($job['job_uuid'] ?? ''));
                }
            }
        } catch (\RuntimeException $e) {
            $out['errors'][] = 'verification job uuid (' . self::JOBS_PATH . '): ' . $e->getMessage();
            return '';
        }
        $out['errors'][] = '/verification/job/{uuid}/object_list: skipped, the job "' . $name . '" is not in the job list';
        return '';
    }

    /**
     * Second way to a verification run: verification jobs from the job list (at most 3), then
     * the newest run of each through /jobs/history's job_name filter. The jobs found are shown
     * raw (their job_type text). Never throws.
     *
     * @param array{raw: array<string, list<array>>, errors: list<string>} $out
     * @return array<string, mixed>|null
     */
    private function verificationRunByJob(array &$out, string $search, callable $isVerify): ?array
    {
        try {
            $jobs = array_values(array_filter(
                $this->client->getPaged(self::JOBS_PATH, ['search' => $search], 100, 1000),
                $isVerify
            ));
        } catch (\RuntimeException $e) {
            $out['errors'][] = 'verification jobs (' . self::JOBS_PATH . '): ' . $e->getMessage();
            return null;
        }
        if ($jobs === []) {
            return null;
        }
        $out['raw']['verification jobs (' . self::JOBS_PATH . ')'] = array_slice($jobs, 0, 3);

        $newest = null;
        foreach (array_slice($jobs, 0, 3) as $job) {
            $name = trim((string) ($job['job_name'] ?? ''));
            if ($name === '') {
                continue;
            }
            try {
                $hist = $this->client->getPaged(
                    self::HISTORY_PATH,
                    ['search' => '', 'job_name' => $name, 'sort' => 'start_time', 'order' => 'desc'],
                    5,
                    5,
                    static fn(): bool => true
                );
            } catch (\RuntimeException $e) {
                $out['errors'][] = 'verification run of a job (' . self::HISTORY_PATH . ', job_name): ' . $e->getMessage();
                continue;
            }
            foreach ($hist as $row) {
                // job_name is an advanced (exact) filter, but a fuzzy answer is not trusted
                if (is_array($row) && trim((string) ($row['job_name'] ?? '')) === $name) {
                    $row['task_uuid_from_jobs'] = (string) ($job['job_uuid'] ?? '');
                    if ($newest === null || (string) ($row['start_time'] ?? '') > (string) ($newest['start_time'] ?? '')) {
                        $newest = $row;
                    }
                    break;
                }
            }
        }
        return $newest;
    }

    public function runs(callable $pageKnown, int $maxPages, int $pageSize = 100): array
    {
        $out = ['runs' => [], 'errors' => []];
        if (($error = $this->ensureLogin()) !== '') {
            $out['errors'][] = $error;
            return $out;
        }

        $stop = static function (array $batch) use ($pageKnown): bool {
            $uuids = [];
            foreach ($batch as $row) {
                $uuid = is_array($row) ? trim((string) ($row['history_uuid'] ?? '')) : '';
                if ($uuid !== '') {
                    $uuids[] = $uuid;
                }
            }
            return $pageKnown($uuids);
        };
        $max  = max(1, $maxPages) * $pageSize;
        $rows = null;
        foreach ([['sort' => 'start_time', 'order' => 'desc'], ['order' => 'desc']] as $params) {
            try {
                $rows = $this->client->getPaged(self::HISTORY_PATH, ['search' => ''] + $params, $pageSize, $max, $stop);
                break;
            } catch (\RuntimeException $e) {
                $last = $e->getMessage();
            }
        }
        if ($rows === null) {
            $out['errors'][] = $last;
            return $out;
        }

        $seen = [];
        foreach ($rows as $row) {
            $run = RunMapper::map($row);
            if ($run !== null && !isset($seen[$run->historyUuid])) {
                $seen[$run->historyUuid] = true;
                $out['runs'][] = $run;
            }
        }
        return $out;
    }

    /**
     * GET /jobs/history/{uuid}. The doc gives data.list[] with module-specific fields (vm_name for VMs,
     * display_name for OS, db_name for databases), some under `info`. Not sampled on the VM yet, so any
     * other shape is an error line, never a throw.
     */
    public function runItems(string $historyUuid): array
    {
        $path = self::HISTORY_PATH . '/' . rawurlencode($historyUuid);
        if (($error = $this->ensureLogin()) !== '') {
            return ['items' => [], 'error' => $error];
        }
        try {
            $data = $this->client->get($path);
        } catch (\RuntimeException $e) {
            return ['items' => [], 'error' => $e->getMessage()];
        }
        $list = is_array($data) ? ($data['list'] ?? ($data['rows'] ?? (array_is_list($data) ? $data : null))) : null;
        if (!is_array($list)) {
            return ['items' => [], 'error' => $path . ': unexpected answer (no list)'];
        }

        $items = [];
        foreach ($list as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $f    = (is_array($entry['info'] ?? null) ? $entry['info'] : []) + $entry;
            $name = '';
            foreach (['vm_name', 'display_name', 'db_name', 'item_name', 'agent_name'] as $key) {
                if (is_scalar($f[$key] ?? null) && trim((string) $f[$key]) !== '') {
                    $name = trim((string) $f[$key]);
                    break;
                }
            }
            if ($name === '') {
                continue;
            }
            $status  = (string) ($f['task_status'] ?? ($f['vm_status'] ?? ($f['item_status'] ?? '')));
            $items[] = [
                'vm_name' => mb_substr($name, 0, 255),
                'status'  => RunMapper::status($status),
                'error'   => mb_substr(trim((string) ($f['error_code_des'] ?? ($f['error_code'] ?? ''))), 0, 255),
            ];
        }
        return ['items' => $items, 'error' => ''];
    }

    public function jobAlarms(string $sinceTime, int $max = 2000): array
    {
        if (($error = $this->ensureLogin()) !== '') {
            return ['rows' => [], 'error' => $error];
        }
        $since = ItemMapper::parseTime($sinceTime) ?? 0;
        $older = static function (mixed $row) use ($since): bool {
            $t = is_array($row) ? ItemMapper::parseTime($row['alarm_time'] ?? null) : null;
            return $t !== null && $t < $since;
        };
        try {
            $rows = $this->client->getPaged('/alarm/job', ['search' => '', 'sort' => 'alarm_time', 'order' => 'desc'], 100, $max,
                static fn(array $batch): bool => $batch !== [] && $older(end($batch)));
        } catch (\RuntimeException $e) {
            return ['rows' => [], 'error' => $e->getMessage()];
        }
        return ['rows' => array_values(array_filter($rows, static fn($row): bool => is_array($row) && !$older($row))), 'error' => ''];
    }

    /**
     * Failure reasons for the failed runs: job alarms back to a day before the oldest failed run,
     * joined by job name and time. Keys of `reasons` are historyUuid. Never throws.
     *
     * @param list<Run> $failedRuns
     * @return array{reasons: array<string, string>, error: string}
     */
    public function failureReasons(array $failedRuns): array
    {
        if (($error = $this->ensureLogin()) !== '') {
            return ['reasons' => [], 'error' => $error];
        }
        $alarms = $this->jobAlarms(self::dayBefore($failedRuns));
        if ($alarms['error'] !== '') {
            return ['reasons' => [], 'error' => $alarms['error']];
        }
        return ['reasons' => AlarmJoin::reasons($failedRuns, $alarms['rows']), 'error' => ''];
    }

    /**
     * Start of the day before the oldest failed run's start/finish, as `Y-m-d H:i:s`.
     *
     * @param list<Run> $runs
     */
    private static function dayBefore(array $runs): string
    {
        $times = array_filter(array_map(static fn(Run $r): ?int => ItemMapper::parseTime($r->start ?? $r->finish), $runs));
        return (string) RunMapper::time(($times === [] ? time() : min($times)) - 86400);
    }

    /**
     * Verification inputs for one restore point of one computer: rows from verifications($tp)
     * mapped through VerifyMapper. Never throws.
     *
     * @return array{inputs: list<array<string,mixed>>, error: string}
     */
    public function verificationInputs(string $timepointUuid, int $computerId): array
    {
        if (($error = $this->ensureLogin()) !== '') {
            return ['inputs' => [], 'error' => $error];
        }
        $res = $this->verifications($timepointUuid);
        if ($res['error'] !== '') {
            return ['inputs' => [], 'error' => $res['error']];
        }
        $inputs = [];
        foreach ($res['rows'] as $row) {
            $input = VerifyMapper::toInput($row, $computerId);
            if ($input !== null) {
                $inputs[] = $input;
            }
        }
        return ['inputs' => $inputs, 'error' => ''];
    }

    /** Filters tried on /alarm/system to list only unsolved alarms (the API doc names none). */
    public const ALARM_FILTERS = [['solved' => 0], ['solved' => 1], ['is_solved' => 0], ['solved_status' => 0], ['status' => 0]];

    /**
     * Whether /alarm/system can list only pending alarms (0.6.0-rc8): one page without a filter,
     * then one per ALARM_FILTERS guess, each with its total and the statuses (solved_des) of its
     * rows. A filter works when its total differs and its rows have one status. Refusals are
     * noted on the card, not as errors. Never throws.
     *
     * @param array{raw: array<string, list<array>>, errors: list<string>} $out
     */
    private function probeAlarmFilter(array &$out): void
    {
        $card = [];
        foreach (array_merge([[]], self::ALARM_FILTERS) as $filter) {
            $row = ['filter' => $filter === [] ? '(none)' : http_build_query($filter)];
            try {
                $data  = $this->client->get('/alarm/system', ['sort' => 'alarm_time', 'order' => 'desc', 'offset' => 0, 'limit' => 50] + $filter);
                $rows  = is_array($data) && is_array($data['rows'] ?? null) ? $data['rows'] : [];
                $stats = [];
                foreach ($rows as $r) {
                    if (is_array($r)) {
                        $k = trim((string) ($r['solved_des'] ?? ($r['solved'] ?? '?')));
                        $stats[$k] = ($stats[$k] ?? 0) + 1;
                    }
                }
                $row += ['total' => is_array($data) ? ($data['total'] ?? null) : null, 'statuses_in_first_50' => $stats];
            } catch (\RuntimeException $e) {
                $row['refused'] = $e->getMessage();
            }
            $card[] = $row;
        }
        $out['raw']['alarm status filter (/alarm/system)'] = $card;
    }

    /** Verification jobs listed at most (job list), and runs read per job (newest first). */
    public const VERIFY_JOBS     = 50;
    public const VERIFY_RUNS_JOB = 5;

    /** A job or run row of a verification job (job_type, module_type or business_type text). */
    private static function isVerify(mixed $r): bool
    {
        return is_array($r) && preg_match('/verif|validat/i', implode(' ', [
            (string) ($r['job_type'] ?? ''),
            (string) ($r['module_type'] ?? ''),
            is_array($r['business_type'] ?? null) ? (string) ($r['business_type']['text'] ?? '') : '',
        ])) === 1;
    }

    /**
     * Finished Data Verification runs: verification jobs from the job list, then the newest
     * VERIFY_RUNS_JOB runs of each through /jobs/history's job_name filter (exact name kept).
     * The run id is the numeric job_uuid of /jobs/history, the id the report wants (VM probe
     * 2026-12-10). Never throws.
     */
    public function verificationRuns(): array
    {
        if (($error = $this->ensureLogin()) !== '') {
            return ['runs' => [], 'error' => $error];
        }
        try {
            $jobs = array_values(array_filter($this->client->getPaged(self::JOBS_PATH, ['search' => ''], 100, 5000), self::isVerify(...)));
        } catch (\RuntimeException $e) {
            return ['runs' => [], 'error' => 'verification jobs (' . self::JOBS_PATH . '): ' . $e->getMessage()];
        }

        $runs   = [];
        $errors = [];
        foreach (array_slice($jobs, 0, self::VERIFY_JOBS) as $job) {
            $name = trim((string) ($job['job_name'] ?? ''));
            if ($name === '') {
                continue;
            }
            try {
                $hist = $this->client->getPaged(
                    self::HISTORY_PATH,
                    ['search' => '', 'job_name' => $name, 'sort' => 'start_time', 'order' => 'desc'],
                    self::VERIFY_RUNS_JOB,
                    self::VERIFY_RUNS_JOB,
                    static fn(): bool => true
                );
            } catch (\RuntimeException $e) {
                $errors[] = $name . ': ' . $e->getMessage();
                continue;
            }
            foreach ($hist as $row) {
                if (!is_array($row) || trim((string) ($row['job_name'] ?? '')) !== $name) {
                    continue;
                }
                $id  = trim((string) ($row['job_uuid'] ?? ''));
                $end = RunMapper::time($row['finish_time'] ?? ($row['end_time'] ?? null));
                if (preg_match('/^\d+$/', $id) !== 1 || $end === null) {
                    continue; // still running, or no run number to ask the report with
                }
                $runs[$id] = ['id' => $id, 'job_name' => $name, 'start' => RunMapper::time($row['start_time'] ?? null), 'end' => $end];
            }
        }
        usort($runs, static fn(array $a, array $b): int => strcmp((string) $b['end'], (string) $a['end']));
        return ['runs' => array_values($runs), 'error' => $errors === [] ? '' : 'verification runs (' . self::HISTORY_PATH . '): ' . implode('; ', $errors)];
    }

    /** The run's report (GET only: the POST mails it), read by VerifyReport and VerifyRunMapper. Never throws. */
    public function verificationRunEvidence(array $run, array $computerByName): array
    {
        $none = ['inputs' => [], 'report' => [], 'empty' => true];
        if (($error = $this->ensureLogin()) !== '') {
            return $none + ['error' => $error];
        }
        try {
            $data = $this->client->get('/verification/job/report', ['history_id' => (string) $run['id']]);
        } catch (\RuntimeException $e) {
            return $none + ['error' => 'verification report of run ' . $run['id'] . ': ' . $e->getMessage()];
        }
        $html = VerifyReport::html($data);
        if ($html === '') {
            return $none + ['error' => ''];
        }
        $report = VerifyReport::parse($html);
        if ($report['empty'] || $report['objects'] === []) {
            return $none + ['error' => ''];
        }
        $report += ['title' => 'Vinchin data verification report', 'job_name' => (string) $run['job_name'], 'run_id' => (string) $run['id']];
        return ['inputs' => VerifyRunMapper::inputs($run, $report, $computerByName), 'report' => $report, 'empty' => false, 'error' => ''];
    }

    /** Login mode: one login per instance before the first read. Returns an error line, or ''. */
    private function ensureLogin(): string
    {
        if (!$this->useLogin || $this->loggedIn) {
            return '';
        }
        try {
            $this->client->login();
            $this->loggedIn = true;
            return '';
        } catch (\RuntimeException $e) {
            return 'login: ' . $e->getMessage();
        }
    }

    /**
     * Verification history of one restore point (GET /backup_data/verify_history).
     *
     * @return array{rows: list<array<string, mixed>>, error: string}
     */
    public function verifications(string $timepointUuid): array
    {
        if (($error = $this->ensureLogin()) !== '') {
            return ['rows' => [], 'error' => $error];
        }
        try {
            $data = $this->client->get('/backup_data/verify_history', ['timepoint_uuid' => $timepointUuid]);
        } catch (\RuntimeException $e) {
            return ['rows' => [], 'error' => $e->getMessage()];
        }
        $rows = is_array($data) ? ($data['rows'] ?? ($data['list'] ?? [])) : [];
        return ['rows' => is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [], 'error' => ''];
    }

    // --- AuditSource: live reads for the audit evidence page (0.3.0) -------------------------

    /** Keyword-free (the endpoint ignores it); the hypervisor address is not kept. */
    public function platformVms(): array
    {
        if (($error = $this->ensureLogin()) !== '') {
            return ['rows' => [], 'error' => $error];
        }
        try {
            $rows = $this->client->getPaged('/backupmanager/report/vm', [], 100, 5000);
        } catch (\RuntimeException $e) {
            return ['rows' => [], 'error' => $e->getMessage()];
        }
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row) || trim((string) ($row['vm_name'] ?? '')) === '') {
                continue;
            }
            $last  = trim((string) ($row['last_backup_time'] ?? ''));
            $out[] = [
                'vm_name'          => trim((string) $row['vm_name']),
                'last_backup_time' => RunMapper::time($last) ?? '',
                'backup_status'    => (int) ($row['backup_status'] ?? 0),
                'backup_count'     => (int) ($row['backup_count'] ?? 0),
                'backup_task'      => trim((string) ($row['backup_task'] ?? '')) === '--' ? '' : trim((string) ($row['backup_task'] ?? '')),
            ];
        }
        return ['rows' => $out, 'error' => ''];
    }

    public function copyRuns(string $from, string $to): array
    {
        if (($error = $this->ensureLogin()) !== '') {
            return ['rows' => [], 'error' => $error];
        }
        try {
            $jobs = $this->client->getPaged(self::JOBS_PATH, ['search' => ''], 100, 5000);
        } catch (\RuntimeException $e) {
            return ['rows' => [], 'error' => $e->getMessage()];
        }

        $out = [];
        foreach ($jobs as $job) {
            if (!is_array($job) || preg_match('/copy|replica|replicat/i', (string) ($job['job_type'] ?? '')) !== 1) {
                continue;
            }
            $uuid = trim((string) ($job['job_uuid'] ?? ''));
            if ($uuid === '') {
                continue;
            }
            $runs = $this->periodList('/copy/job/history', ['task_uuid' => $uuid], 'start_time', $from, $to, [null], 1000);
            if ($runs['error'] !== '') {
                return ['rows' => [], 'error' => $runs['error']];
            }
            foreach ($runs['rows'] as $run) {
                $items = $run['details']['info'] ?? [];
                foreach (is_array($items) ? $items : [] as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $out[] = Event::make('copy', [
                        'job'            => $job['job_name'] ?? '',
                        'time'           => RunMapper::time($run['start_time'] ?? null) ?? '',
                        'end_time'       => RunMapper::time($run['end_time'] ?? null) ?? '',
                        'status'         => $run['status'] ?? '',
                        // "VM-A(Some Platform)": the platform suffix is not part of the VM name
                        'vm'             => preg_replace('/\s*\([^()]*\)\s*$/', '', (string) ($item['item_name'] ?? '')),
                        'item_status'    => $item['item_status'] ?? '',
                        'restore_points' => (int) ($item['timepoint_count'] ?? 0),
                        'size'           => $item['valid_size'] ?? '',
                        'error'          => $item['error_code'] ?? '',
                    ]);
                }
            }
        }
        return ['rows' => $out, 'error' => ''];
    }

    public function jobLogs(string $from, string $to): array
    {
        return self::events('joblog', $this->periodList('/logs/job', ['search' => ''], 'op_time', $from, $to, ['op_time'], 2000, 'log_description'));
    }

    /** No keyword: with a VM name the endpoint returned nothing (VM, 2026-11-03). */
    public function systemLogs(string $from, string $to): array
    {
        return self::events('syslog', $this->periodList('/logs/system', [], 'op_time', $from, $to, ['create_time', 'op_time'], 2000, 'description'));
    }

    public function systemAlarms(string $from, string $to): array
    {
        return self::events('sysalarm', $this->periodList('/alarm/system', [], 'alarm_time', $from, $to, ['alarm_time'], 2000, 'description'));
    }

    /** @param array{rows: list<array<string, mixed>>, error: string} $res */
    private static function events(string $kind, array $res): array
    {
        return ['rows' => array_map(static fn(array $row): array => EventMapper::map($kind, $row), $res['rows']), 'error' => $res['error']];
    }

    /**
     * Disk, NAS and tape storages (report/storage: storage_type 10 is a tape group, 6 NFS, seen on
     * the VM 2026-11-05), each tape group with the copy jobs writing to it, then the tape libraries.
     */
    public function targets(): array
    {
        if (($error = $this->ensureLogin()) !== '') {
            return ['rows' => [], 'error' => $error];
        }
        try {
            $storages = $this->client->getPaged('/backupmanager/report/storage', ['sort' => 'storage_name', 'order' => 'desc'], 100, 1000);
        } catch (\RuntimeException $e) {
            return ['rows' => [], 'error' => $e->getMessage()];
        }
        // Tape jobs and libraries are optional: a key without the tape module still lists storages.
        $jobsByGroup = [];
        $libraries   = [];
        try {
            foreach ($this->client->getPaged('/tapes/job', [], 100, 1000) as $job) {
                if (is_array($job) && trim((string) ($job['group_name'] ?? '')) !== '') {
                    $jobsByGroup[mb_strtolower(trim((string) $job['group_name']))][] = trim((string) ($job['job_name'] ?? ''));
                }
            }
            $libraries = $this->client->getPaged('/tapes', [], 100, 200);
        } catch (\RuntimeException $e) {
            // listed without tape detail
        }

        $out = [];
        foreach ($storages as $st) {
            if (!is_array($st)) {
                continue;
            }
            $name = trim((string) ($st['storage_nickname'] ?? ($st['storage_name'] ?? '')));
            $type = (int) ($st['storage_type'] ?? 0);
            $kind = match ($type) { 10 => 'tape', 6 => 'nas', default => 'disk' };
            $out[] = Target::make([
                'kind'   => $kind,
                'name'   => $name,
                'type'   => match ($type) { 10 => 'Tape group', 6 => 'NFS share', default => 'Storage type ' . $type },
                'node'   => $st['node_name'] ?? '',
                'total'  => $st['total'] ?? '',
                'used'   => $st['used'] ?? '',
                'free'   => $st['rest'] ?? '',
                'online' => isset($st['storage_status']) ? ((int) $st['storage_status'] === 1 ? 'yes' : 'no') : '',
                'jobs'   => implode(', ', array_unique($jobsByGroup[mb_strtolower($name)] ?? [])),
            ]);
        }
        foreach ($libraries as $lib) {
            if (!is_array($lib)) {
                continue;
            }
            $out[] = Target::make([
                'kind'   => 'tape library',
                'name'   => $lib['name'] ?? ($lib['lib_name'] ?? ''),
                'type'   => trim((string) ($lib['vendor'] ?? '') . ' ' . (string) ($lib['lib_name'] ?? '')),
                'detail' => isset($lib['slot_num']) ? ((int) $lib['slot_num'] . ' slots') : '',
            ]);
        }
        return ['rows' => $out, 'error' => ''];
    }

    /**
     * Newest-first list cut to [$from, $to]: paging stops at the first page that ends before $from.
     * Sort fields are tried in turn (null = no sort). $textKey is made plain text.
     *
     * @param list<?string> $sorts
     * @return array{rows: list<array<string, mixed>>, error: string}
     */
    private function periodList(string $path, array $params, string $timeKey, string $from, string $to, array $sorts, int $max, string $textKey = ''): array
    {
        if (($error = $this->ensureLogin()) !== '') {
            return ['rows' => [], 'error' => $error];
        }
        $fromS = ItemMapper::parseTime($from) ?? 0;
        $toS   = ItemMapper::parseTime($to) ?? PHP_INT_MAX;
        $time  = static fn($row): ?int => is_array($row) ? ItemMapper::parseTime($row[$timeKey] ?? ($row['create_time'] ?? null)) : null;
        $stop  = static function (array $batch) use ($time, $fromS): bool {
            $t = $batch === [] ? null : $time(end($batch));
            return $t !== null && $t < $fromS;
        };

        $rows = null;
        $last = '';
        foreach ($sorts as $sort) {
            try {
                // Without a sort the order is not known, so no early stop: only $max bounds the read.
                $rows = $this->client->getPaged($path, ($sort === null ? [] : ['sort' => $sort, 'order' => 'desc']) + $params, 100, $max, $sort === null ? null : $stop);
                break;
            } catch (\RuntimeException $e) {
                $last = $e->getMessage();
            }
        }
        if ($rows === null) {
            return ['rows' => [], 'error' => $last];
        }

        $out = [];
        foreach ($rows as $row) {
            $t = $time($row);
            if ($t === null || $t < $fromS || $t > $toS) {
                continue;
            }
            if ($textKey !== '' && isset($row[$textKey])) {
                $row[$textKey] = Text::plain((string) $row[$textKey], 500);
            }
            $out[] = $row;
        }
        return ['rows' => $out, 'error' => ''];
    }
}
