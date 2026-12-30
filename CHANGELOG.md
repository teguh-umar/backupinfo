# Changelog — Backup Info (backupinfo)

## 0.7.0-rc2 (release candidate)

- **Document heading "Backup Info"** (user, 2026-12-30), so restore-test evidence is easy to find in
  Management > Documents (filter on Heading). Install makes the heading once, or reuses a root heading
  with that name, and keeps its id, so it can be renamed in Setup > Dropdowns > Document headings.
- A Document linked to a restore test (uploaded in its Documents tab, or the PDF made from a Vinchin
  verification) gets the heading when it has none. A heading chosen by a person is not changed.
- Documents already linked get the heading once at the upgrade. The change shows in each document's
  History. Uninstall keeps the heading, so the documents keep it.
- Deleting a restore test still keeps its documents; only the link goes (core GLPI behaviour).

## 0.7.0-rc1 (release candidate)

Includes 0.6.2-rc1 below (Berkah Suite rename), which was not built as a zip.

- **"Wajib Backup" and backup notes move into Backup Info** (user, 2026-12-29). They are set on the
  computer's Backup tab (with update on the computer), and every change is written to its History.
- **Set Wajib Backup on many computers:** massive action on the Computer list. New search columns
  "Backup - Wajib Backup" and "Backup - Notes".
- **One-time import** (Setup > Backup Info > Fields mapping): check first, then import. It copies
  "Wajib Backup" and Notes from Fields; notes become plain text (formatting and images stay only in
  Fields). Fields data is not changed or deleted. Until the import, nothing changes.
- **After the import the sync no longer writes to Fields.** "Backup Status" and "Backup Media" are
  not copied: the Backup tab shows the status, jobs and storage from the sync itself.
- Database: new table `glpi_plugin_backupinfo_notes`. New installs start in the Backup Info mode.

## 0.6.2-rc1 (unreleased)

- **Berkah Suite for GLPI, shared r10** (rename phase 2; suite plan `docs/berkah-suite-rename-plan.md`). The
  shared suite classes now live in `lib/berkahsuite/` under the namespace `GlpiPlugin\Berkahsuite` (ConfigTab r10,
  Menu r4, AssetTab r4, loader r2), and the settings page is `front/berkahsuite.settings.php`. Hooks, the config
  context and the menu sector are named `berkahsuite`. Behaviour is unchanged:
  - the suite settings (menu label, version check) are copied once from the old `pgnsuite` context;
  - `lib/pgnsuite/` keeps only transition bridges, so a suite plugin still on r9 shows one menu and one Setup
    entry, not two;
  - r10 also reads the old hook names, and the old settings address still opens the page where this plugin had it.
- Its four `nosemgrep` markers on CSV and summary echoes name both rule ids (`pgn-suite-echoed-request-glpi` and `berkah-suite-echoed-request-glpi`), so CI stays green before and after the suite CI template renames the rule. Checked with Semgrep: both ids suppressed; without the markers the new rule finds all three echoes in front/objects.php.
- Charter 1.2. Patch version: the rename changes no behaviour, so the manual stays current.

## 0.6.1 — 2026-12-15

Final release: the tree of 0.6.1-rc3, confirmed by the user on the VM (2026-12-15). The
rc1 to rc3 entries below are its content:
- shared suite r8 loader (the newest active copy of the shared classes wins) and ConfigTab r9;
- outgoing connections checked against GLPI's server-side URL allowlist;
- CSV exports through `Csv::neutralizeRow()` on every line;
- Audit evidence, Failures: Incident and Problem open the ticket;
- the public mirror's CI fixes brought into this tree.

No database change. The user manual documents the 0.6.1 features and status.

## 0.6.1-rc3 — 2026-12-15 (release candidate)

Replaces rc2, which was never installed on the VM; the rc2 and rc1 entries below still apply.

- **Audit evidence, Failures: Incident and Problem are links** (user, 2026-12-15). "#123" opens
  that Ticket or Problem in GLPI, for users with the right to see Tickets or Problems; for
  others it stays plain text. The exports keep the plain "#123".
- No database change.

## 0.6.1-rc2 — 2026-12-15 (release candidate)

Replaces rc1, which was never installed on the VM; rc1's entry below still applies.

- **Outgoing connections checked against GLPI's server-side URL allowlist**
  (`GLPI_SERVERSIDE_URL_ALLOWLIST`, as GLPI applies it to its own webhooks and feeds). Before
  any call to Vinchin or Veeam, the address without port or credentials (scheme, host, path) must
  pass `Toolbox::isUrlSafe()`; otherwise Sync and Test connection stop with "Connection refused
  by GLPI: ... is not in the server-side URL allowlist". GLPI's default list accepts any http(s)
  host, so nothing changes unless the administrator narrowed it. Redirects are never followed.
  Suite CI rule glpi-outgoing-http-without-url-allowlist.
- **CSV exports: every line through `Csv::neutralizeRow()`**, header block and column names
  included. Cells were already neutralized; the call is now explicit, as the suite CI rule
  glpi-csv-cell-not-neutralized asks. Same file content.
- **Shared ConfigTab r9** (suite commit 6d07832): the settings sub-nav shows plugin names
  without versions. Copied byte-identical; Menu r3, AssetTab r3 and load.php unchanged.
- No database change.

## 0.6.1-rc1 — 2026-12-15 (release candidate)

- **Shared suite r8** (approved by the user 2026-12-15; suite design
  docs/pgnsuite-r8-loader-design.md): new `lib/pgnsuite/load.php`, ConfigTab r8, Menu r3,
  AssetTab r3 and the shared settings page, byte-identical to the suite copies. `setup.php` now
  loads the shared classes through the loader, so the newest copy among the active suite plugins
  is used, whichever plugin GLPI loads first. The Versions section of the shared settings page
  shows which copy is running. No change to the Backup Info pages or data.
- **Public mirror CI fixes brought home.** The mirror's Semgrep fixes of 2026-12-07 were made
  there only and the 0.6.0 publish overwrote them, so its CI failed. They are now in this tree:
  JavaScript values in Audit evidence and Backup objects are inlined as `json_encode` with the
  HEX flags, the section count is cast to int, and the CSV downloads and self-escaping helpers
  carry a reviewed `nosemgrep` note. Same output on screen.
- No database change.

## 0.6.0 — 2026-12-15

Final release: the tree of 0.6.0-rc18, confirmed by the user on the VM (2026-12-15). The
rc1 to rc18 entries below are its content. Main changes since 0.5.2:
- Vinchin verification runs imported as restore tests;
- tickets: an Incident after 3 failures of a job within 24 hours, follow-ups for later
  failures, a Problem after 2 more failures within 24 hours, and the Incident solved and
  closed when the job succeeds again; tickets written by the template's requester;
- restore-test interval in months, per computer, met by a passed test on any day of the
  due month;
- Audit evidence hides deleted Incidents and Problems;
- a refused per-VM run detail is remembered for 7 days instead of an error every sync;
- taller capacity bars on the Backup targets page;
- shared ConfigTab r7 ("Plugin version" box).

## 0.6.0-rc18 — 2026-12-14 (release candidate)

- **Backup targets: capacity bars taller.** The bars on the Backup targets page were too thin
  to read their percentage (VM, 2026-12-14). They are now as tall as the Summary bar
  (1.5rem), with a larger, bold label. No other change from rc17.
## 0.6.0-rc17 — 2026-12-11 (release candidate)

- **Shared ConfigTab r7** (suite commit f871b21, approved by the user 2026-12-11): a "Plugin
  version" box at the top of the plugin's settings page. Copied by the suite orchestrator,
  byte-identical to the suite copy. No other change from rc16.
## 0.6.0-rc16 — 2026-12-11 (release candidate)

- **No more "1 run read error(s)" every sync.** Vinchin refuses the per-VM detail of a run
  (`/jobs/history/{uuid}`: "code -1 failed"), as it has since 2026-11-05. The refusal is now
  remembered per connection for 7 days. Until then the detail is not asked for, and failed runs
  are stored with their job's computers, as before. The sync log shows one information line when
  it happens ("per-VM run detail not offered by the source ... asked again after <date>"), and
  backupinfo.log keeps the reason. It is no longer counted as a run read error.
## 0.6.0-rc15 — 2026-12-10 (release candidate)

- **Restore-test interval in months, never days** (user ruling 2026-12-10). A test passed in
  2026-11 with a 12-month interval is next due in **2027-11**. A passed test on any day of that
  month meets it, and it is overdue from 2027-12. "Next due" shows the month (YYYY-MM) on the
  computer's Backup tab and in Audit evidence, Restore tests. "Due soon" starts one month before
  the due month (was 30 days before a date). The interval stays per computer (Backup tab,
  "Restore-test interval (months)"); the Setup value is only the default.
## 0.6.0-rc14 — 2026-12-10 (release candidate)

- **Audit evidence, Failures: deleted tickets no longer shown.** The Incident and Problem columns
  showed the tickets Backup Info had opened even after they were deleted by hand (VM, 2026-12-10).
  They now show only tickets and problems that still exist and are not in the trash. The failure
  rows stay: they are the evidence. A failure whose Incident was deleted does not open a new one.
## 0.6.0-rc13 — 2026-12-10 (release candidate)

Ticket rules as the user meant them (ruling 2026-12-10, replacing rc11 and rc12), per computer
and job, thresholds in Setup > Tickets and findings:

- **Incident**: after 3 failures of a job within 24 hours. Later failures are follow-ups on it.
  It is solved and closed when a later backup of that job succeeds (on by default).
- **Problem**: when the Incident's job fails 2 more times within 24 hours after the failure that
  opened it. The Incident is linked to the computer's open plugin Problem, or to a new one.
  Backup Info never closes a Problem.
- The Request and escalation tiers of rc12 are gone. Its table `glpi_plugin_backupinfo_incidents`
  is no longer created (uninstall still drops it, if an rc12 install made it), and its column
  `incidents_id` is not used. rc11 and rc12 settings that an install may have stored are unused.
- New column `opens` on the tickets table: the failures that opened an Incident.
- Settings `incident_count` (3), `incident_hours` (24), `problem_failures` (2), `problem_hours`
  (24). `problem_count` and `problem_days` are no longer used.
- The Incidents of rc10 (one per failed run) are closed when the backup succeeds again, but take no
  follow-up and never raise a Problem.
## 0.6.0-rc12 — 2026-12-10 (release candidate)

Tickets in three tiers (user ruling 2026-12-10, correcting rc11), each per computer and job,
thresholds in Setup > Tickets and findings:

1. **Request** (GLPI ticket type Request): after 3 failures of a job within 24 hours. Later
   failures are follow-ups on it. It is solved and closed when a later backup of that job
   succeeds (on by default). This is what rc11 called the Incident.
2. **Incident**: after 2 closed Requests of a job within 30 days. It lists the Requests, which are
   linked to it ("Linked to"). Later closed Requests of the job are follow-ups on it. Backup Info
   never closes an Incident.
3. **Problem**: after 2 Incidents of a computer within 30 days (was 3 failures in 30 days). Later
   Incidents are linked to it.

- New table `glpi_plugin_backupinfo_incidents` and column `incidents_id` on the tickets table.
- New settings `request_count` (3), `request_hours` (24), `escalate_count` (2), `escalate_days`
  (30), `problem_incidents` (2). The rc11 settings `incident_count` and `incident_hours` are unused; `problem_count` is no longer used.
- The Incidents of rc10 (one per failed run) are closed when the backup succeeds again, but never
  count towards an escalated Incident. An open Problem of rc10 takes the new Incidents of its
  computer.
- Audit evidence, Failed backups: columns Ticket, Incident and Problem.
## 0.6.0-rc11 — 2026-12-10 (release candidate)

New Incident rules (user ruling 2026-12-10), after the first rc10 sync opened 21 Incidents,
nearly all for one job of one computer.

- **One Incident per computer and job, after repeated failures.** An Incident opens only once
  a job has failed 3 times within 24 hours on a computer that must be backed up (Setup:
  "Failures before an Incident", "Within (hours)"). It lists those failures and any later one.
  Isolated failures open nothing.
- **Later failures are follow-ups.** While that Incident is open, new failures of the same job
  are added to it as one follow-up per sync, instead of new Incidents.
- **Closed when the backup succeeds again.** When a later backup of that job succeeds, the
  Incident gets a solution ("Backup succeeded again at ...") and is closed. This is on by
  default (Setup: "Solve and close the Incident when a later backup of that job succeeds") and
  replaces the optional "Backup succeeded again" follow-up, which never closed anything. A
  Warning run does not close it. Incidents opened by rc10 are closed the same way.
- **Writer.** Incidents, Problems, follow-ups and solutions are written by the requester user of
  the Incident template. Before, GLPI wrote the user who ran the sync, e.g. whoever pressed
  Execute in Automatic actions.
- **Problems count Incidents.** "Incidents before a Problem" (3 in 30 days by default) counts
  Incidents, now that one Incident can list several failures.
## 0.6.0-rc10 — 2026-12-10 (release candidate)

Fixes from the VM sync log of 2026-12-10 10:56, which also showed that one VM still had
no imported restore test.

- **Tickets were never created (bug since 2026-11-10, commit 70ed62d).** `TicketInput::split()`
  returns the keys `add` and `technicians`, but `TicketService` read the result by position, so
  `Ticket::add()` and `Problem::add()` received null. The log line was "Tickets:
  CommonDBTM::add(): Argument #1 ($input) must be of type array, null given". Both calls now read
  the keys, and a test checks this.
- **Verification-run import, always logged:** every sync now writes one line: runs found, runs not
  read yet, reports read (and how many were blank), verified objects that are not a Computer
  that must be backed up, restore tests imported, PDFs. Before, a sync that found nothing wrote
  nothing.
- **Verification-run import, read again until in scope:** a run with a verified object that is
  not (yet) a Computer that must be backed up is read again at later syncs, until 30 days after
  the run ended. Before, such a run was marked as read at once, so a Computer set to "must be
  backed up" afterwards never got its test. The list of runs already read starts afresh under a
  new setting name (`verify_runs_read`), so the runs read by rc7 to rc9 are read once more. A test
  that already has its PDF gets no second copy.
## 0.6.0-rc9 — 2026-12-10 (release candidate)

- **Fix:** the Backup targets page stopped with "Call to a member function request() on null"
  (VM, 2026-12-10). GLPI 11 runs a front file inside a function, so `$DB` has to be declared
  `global` there, as the other pages do; `front/targets.php` now does. A new test checks every
  front file that uses `$DB`.
## 0.6.0-rc8 — 2026-12-10 (release candidate)

The user found 46,782 rows in section 7 of the Audit evidence for one month (2026-12-10). Nearly
all were one system alarm repeated: "Failed to delete time point ... Restore point is in use".
Vinchin raises it again at every retention attempt. The user also asked for Backup targets as
their own tab, next to Backup objects.

- **Backup targets tab:** a new page (`front/targets.php`), right after Backup objects in the
  menu, replaces section 8 of the Audit evidence. Its cards show the number of targets, total
  capacity, use, targets near full and targets offline. One usage bar per target shows its
  growth over 30 days and an estimate of when it will be full: amber from 80 % or full within
  60 days, red from 90 % or full within 30 days. The full table follows, with Excel and CSV
  export. The data comes from the daily snapshots, as before; the brand gaps note (tape over
  Veeam REST) comes along.
- **Section 8 is now "Repeated alarms":** the period's system alarms, one row per pattern.
  Alarms whose text differs only by times and numbers count as one pattern. Each row shows the
  number of alarms, how many are still pending, first and last time, newest status and the
  newest alarm. Section 7 still lists every alarm, as the population, and its export is
  unchanged.
- **Alarm status follows Vinchin:** a system alarm read again by the sync now takes its newest
  status, for example Solved. The first status is kept as `status_was`, and `status_at` says
  when the change was read. Every other event stays as it was first stored. Solving the cause and
  the alarm in Vinchin is the way to clear it; Backup Info does not write to Vinchin.
- **Repeating alarm:** an alarm pattern counts as repeating when it is still pending, has come for
  at least 7 days, and came again within the last 2 days. Once per sync, the plugin looks at the
  last 14 days of alarms and stores the backup jobs that a repeating pattern names (whole job
  names) in `alarm_jobs`. These jobs show as "Repeated alarm" under Needs attention in the Backup
  summary. They also raise the new Risk Register finding `BCKP-ALARM` (Medium) for their
  Computers, and the finding clears when the alarm stops or is solved.
- **Probe:** the new card "alarm status filter (/alarm/system)" tries `solved=0`, `solved=1`,
  `is_solved=0`, `solved_status=0` and `status=0`. For each it shows the total and the statuses
  of the first 50 rows, to learn whether Vinchin can list only pending alarms. With such a filter,
  a later version can follow older pending alarms too. Without one, a status is followed only
  while the alarm is in the sync's read window (one day back from the newest stored alarm).
## 0.6.0-rc7 — 2026-12-10 (release candidate)

Vinchin Data Verification jobs now become restore tests, with the job's report attached as a PDF
(user, 2026-12-10). A verification job boots a VM from its backup and checks the screenshot,
the network and the heartbeat. The rc5/rc6 probe on the VM showed that the report endpoint wants
the run's numeric `job_uuid` as `history_id`. It also showed that the report holds every
verified object's checks and an embedded boot screenshot (JPEG). `object_list` still answers
HTTP 500 and is not used.

- **Import:** after each sync, the plugin lists the verification jobs (`/jobs`), then reads the
  newest 5 finished runs of each through `/jobs/history`'s `job_name` filter. For each run it
  reads the report once, with GET (the POST would mail it). It reads at most 10 reports per
  sync and remembers runs already read in the setting `verify_runs_seen`. A report that is still
  blank two days after its run ended is given up.
- **Restore tests:** one record per verified object whose name is a Computer that must be backed
  up (user choice). The object's name is matched to the name of the Computer's backup object or
  of the Computer itself.
  - Result: `pass` when all checks pass, `fail` when all fail, `partial` otherwise. A check that
    says "Skip" is not counted.
  - The comment names the job, the run, every check and the restore point that was verified.
  - Records are read-only, like the other imported ones; `source_ref` is `vrun:<run>:<object>`.
  - When the restore-point import already made a record for the same Computer and day, the PDF
    is attached to that record and no second record is made.
- **PDF evidence:** the plugin builds the PDF from the parsed report: run summary, each object's
  checks, and one page per screenshot. It is a GLPI Document in the test's entity, linked to each
  test of the run, so it shows on the Documents tab. The report's linked images (logos on the
  vendor's web site) are never fetched.
- **Probe:** the verification-report card now has `parsed`, which shows what the import reads
  from that report (summary, objects, number of screenshots).

## 0.6.0-rc6 — 2026-12-10 (release candidate)

Backups that run only once no longer raise an RPO alarm (user, 2026-12-10, mainly
development servers). Before, a VM backed up only by a one-time or manual job had no schedule,
so the global RPO (26 h by default) applied and the VM turned Expired after a day.

- **Automatic:** a Vinchin job with `time_strategy_backup_type` "oncetime" or "manual" has no
  schedule by design. An object whose jobs are all one-time or manual now gets
  `schedule_hours = 0` ("no schedule"), and its RPO shows "not monitored (one-time or manual
  job)". If the object also has a scheduled job, that schedule applies. If one of its jobs is
  unknown, the global RPO still applies, because the unknown job may be the scheduled one.
  The probe no longer reports these jobs as an error line.
- **Per computer:** the Backup section of a Computer has a new field, "RPO for this computer"
  (hours). Blank means the job schedule applies, 0 means not monitored, and any other value
  replaces the limit. Only users with the plugin's config right can change it. The values are
  stored in the new table `glpi_plugin_backupinfo_rpooverrides`, which the plugin creates on
  upgrade and drops on uninstall.
- **Effect:** an object that is not monitored counts as Protected as soon as it has a backup,
  however old. It never counts as Expired, and the summary never lists it as "Older than RPO".
  A failed run, an abnormal chain or no backup at all are still reported. The coverage counts
  in `Api::coverage()` follow the same rule; the Api keys and REVISION are unchanged.

## 0.6.0-rc5 — 2026-12-10 (release candidate)

The verification-report probe compares every run id instead of stopping at the first answer
(VM probe, 2026-12-10). On the VM, the report endpoint accepted `history_uuid` and returned a
blank template ("Total Objects: 0", "Time: -- [Unknown]"), so an answer alone does not prove
that the id is right.

- **Every id gets a card:** the probe asks for the report with each id the run carries
  (`history_id`, `job_uuid`, `history_uuid`, `id`) and shows one summary card for each. A
  refused id is one error line, and the probe still tries the other ids.
- **Blank reports flagged:** each card has `empty: true` when the report is the blank template
  (no objects, or an unknown run time). The id whose card says `empty: false` is the one to use.
- **Object list:** `/verification/job/{uuid}/object_list` now gets the job's task uuid. The probe
  looks it up in `/jobs` by the exact job name. Before, it used the run number from
  `/jobs/history`, and the VM answered HTTP 500.

## 0.6.0-rc4 — 2026-12-10 (release candidate)

The verification-report probe is easier to point at a run (VM probe, 2026-12-10). On the VM, no
Data Verification run was among the newest 300 runs, because backups every two hours push an
older verification out of that range.

- **Second search:** when the newest runs hold no verification, the probe now looks for
  verification jobs in the job list (`/jobs`). It also reads `business_type.text` and accepts
  "validation" as well as "verification". It then fetches the newest run of each job through
  the `job_name` filter of `/jobs/history`. The jobs it found are shown raw.
- **history_id order:** the probe now tries the run's numeric `job_uuid` first, which counts
  up per run in `/jobs/history`. Then it tries `history_uuid` and `id`. The card title names
  the field that answered.
- **object_list:** it uses the job list's task uuid when the run was found through the job list.
- Still read-only: the report's POST (mail) is never called and `send_flag` is never sent.
  No database change.

## 0.6.0-rc3 — 2026-12-10 (release candidate)

- **Fix: the Vinchin job-history fallback matched short Computer names inside longer words.**
  A user probe on 2026-12-10 showed the problem: a two-letter Computer name was found inside
  "...WEBSITE", and a short name inside "VM-<name>-HUB".
  - Scope: the sync uses this fallback only when the backup object list is refused. The Probe
    page always shows it.
  - Now a name matches only when it stands whole. A letter, digit or `-` next to it continues
    the name. Spaces, `_` and brackets separate it.
- No database change.

## 0.6.0-rc2 — 2026-12-10 (release candidate)

- The suite's shared settings page `lib/pgnsuite/ConfigTab.php` moves to **revision r6**. The
  file is a byte-identical copy of the suite's canonical file. r6 lists the ConfigTab revision
  each suite plugin carries; the hook, the public methods and `CONTRACT_VERSION` 1 are unchanged.
- This is a packaging fix. The 0.6.0-rc1 zip already carried this r6 file from the working
  tree, but commit and tag `v0.6.0-rc1` did not. From rc2 on, the zip matches its tag.
- Otherwise the same code as 0.6.0-rc1. No database change.

- **Public API for other plugins: `GlpiPlugin\Backupinfo\Api`, REVISION 1** (user approval
  2026-12-10). It was agreed with grcbridge, which feeds grcmanager. It works without a session
  and never throws; a failure returns `ok = false` and a short error.
  - `coverage(?entityIds)`: mandatory, protected, expired and none, with Backup Info's own scope
    and RPO rule.
  - `backupObjects(?entityIds)`: one row per backup object and job, Backup jobs only. Copies and
    objects deleted on the backup server are left out. Row fields:
    - `last_success` and `last_attempt`.
    - `last_result`: always one of the strings `success`, `warning`, `failed` or `unknown`.
    - `failed`: the broken-chain flag.
    - `computers_id`, and `entities_id` (null for an object without a Computer).
  - Both return `synced_at` (oldest sync of the active connections) and `sync_ok` (all ok).
  - REVISION only goes up and keys are never removed. `Policy`, `Rpo` and
    `Sync\DbObjectStore` are unchanged, and they are internal.
- **Probe: Vinchin data verification report.** Sample audit endpoints now also reads, read-only,
  the newest Data Verification run, its objects and its report (`/verification/job/report`). It
  shows a summary: size, images, and a text excerpt. This prepares attaching the report to
  restore tests as evidence.
- **Search box** on Backup objects, Audit evidence and Restore tests. One text is matched in
  every column, and combines with the column filters, sort and pages.
  - Backup objects: the Excel export follows the search too.
  - Audit evidence: the exports stay complete.
  - Restore tests: the box uses GLPI's own "Items seen" criterion.
- No database change.

## 0.5.2 — 2026-11-15

Final release: the tree of 0.5.2-rc1, which the user tested on the VM (2026-11-15). The test
covered the clickable cards and job names, Size sorting by real size, the failure reason shown
on hover, and the export of a filtered view. The 0.5.2-rc1 entry below is its content. There is
no database change. The user manual is still the 0.5.1 one, which covers this patch release.

## 0.5.2-rc1 — 2026-11-15 (release candidate)

The cards and job names on Backup objects are clickable (user, 2026-11-14). A click opens the
table under the cards, narrowed to what was clicked. Each link starts a fresh view of the chosen
source: state All, other filters off.

- **KPI cards:**

  | Card | What the table shows |
  |---|---|
  | Protected objects | every object |
  | Fresh backups | ≤ 24 hours only |
  | Total data | sorted by Size, largest first |
  | Restore points | sorted by Restore points, most first |
  | Needs attention | the Needs attention rows |

- **By kind:** a kind (Database, VM, File) shows only that kind.
- **Needs attention** and **Largest objects:** an item shows only that object's row. Several rows
  can share a name, so the link uses the object's id, not its name.
- **Job column:** each job name is a link, and a cell with several jobs gives one link per job.
  It shows every row of that job. The match is case-insensitive, and a job never matches a
  longer name.
- A button next to "Needs attention" names the active narrowing, e.g. "Job: X". Clicking it
  clears the narrowing. The Excel export lists the narrowing in its Filters line.
- **Fix: Size sorts by real size.** Before, the column sorted as text, so "883 GB" came above
  "1.2 TB". Fixed on screen and in the export.
- **Fix: failure reason on hover over Result is back.** Since 0.5.1-rc2, including the 0.5.1 final, the page still looked runs up by the
  old key (connection and name), so the hover text was always empty. It now uses the row's own
  run.
- Upgrade: no database change.

## 0.5.1 — 2026-11-12

Final release: the tree of 0.5.1-rc2, confirmed by the user on the VM (2026-11-12). Checked on the
VM:
- sync;
- the Type and Storage columns;
- backup and copy as separate rows;
- Storage matching Vinchin's Storage list;
- Last run of a stopped copy job no longer borrowed from its source job;
- the Excel export.

The Backup summary (0.5.1-rc1) was checked on the VM before that. The entries 0.5.1-rc1 and rc2
below are its content. The user manual (Copilot, reviewed by the orchestrator) covers 0.5.1.

- VM rows still merge every job of a VM name, so a VM's tape copy is not its own row.
- Veeam rows show no Type or Storage yet.

## 0.5.1-rc2 — 2026-11-12 (release candidate)

- **Fix: Last run and Result of a row now come from that row's own job.** They were matched by
  connection and name only. When two jobs back up the same name, for example a source job and its
  WEEKLY COPY to tape, the copy row showed the source job's newer run. A stopped copy job showed a
  November "success" while Vinchin's own history ended in January (VM check 2026-11-12). The
  "Last run failed" reason in Needs attention uses the same match. A row whose own job has no
  stored run now shows no Last run. A row with no job listed still takes the newest run of its
  name.
- **Fix: a database or file backup and its copy no longer overwrite each other.** Vinchin gives
  an item's backup and its WEEKLY COPY to tape the same item_uuid, and both were saved under that
  one key. The table kept whichever came last, so job, size and restore points could flip between
  syncs (VM check 2026-11-12). The backup keeps its key, so existing rows and manual pins stay.
  A copy is now its own row, keyed by item and job. VM rows are still merged by name.
- **New columns Type and Storage** on Backup objects and in the Excel export, after Job:
  - **Type**: Backup or Copy, from Vinchin's task type. A VM row lists every type it merges.
  - **Storage**: where the backup is written, as "name (type)", e.g. "Weekly_1_Year_DCI_3 (Tape)".
    The API gives no storage on an item or a job. So the sync reads the storage list
    (`GET /storages`) and asks the backup-object list once per storage (`storage_uuid` filter),
    with type names from the API documentation (6 NFS, 7 CIFS, 10 Tape, ...). A copy job still
    without a storage takes its tape group from `/tapes/job`. A refused read leaves the cell
    empty and is noted in the sync log; it never fails the sync. Veeam rows show neither yet.
  - Upgrade: two new columns in `glpi_plugin_backupinfo_objects` (`job_type`, `storage`). They
    fill on the next sync.
  - Bookmarked table links with filters or sort on Last backup or later columns now point two
    columns to the left (Type and Storage were inserted).

## 0.5.1-rc1 — 2026-11-11 (release candidate)

Backup summary on the Backup objects page (design 2026-11-11, from the user's "Backup summary"
reference).

- **Summary cards** on top of Backup objects. They read the plugin's stored objects only, with no
  call to the backup system:
  - Protected objects, Fresh backups (≤ 24 hours), Total data, Restore points, and Needs
    attention.
  - **Last backup age**: one bar with five segments (≤ 24 hours, 1–3 days, 3–7 days,
    > 7 days, No timestamp). Clicking a segment filters the table, and more than one segment can
    be on.
  - **By kind**, **Needs attention** (broken chain, source deleted, last run failed, no backup,
    older than its RPO), and **Largest objects**.
- **Source switch**: All sources, or one active connection. The cards count only the objects you
  may see, and leave out inactive connections.
- **Table**:
  - a new **Age** column;
  - a **Needs attention** toggle that combines with the other buttons;
  - "Needs review or not found" is now called **Not matched** (same rows).
- **Menu entry "Backup summary"**: opens the same page on the cards, with every object listed.
- **Export (Excel)**: sheet **Summary** (the cards) and sheet **Objects** (the table with its
  filters), with a header block of source, filters, last sync, user and version.
- **Veeam**: Size, broken chains and deleted sources are not reported by Veeam. The cards say so
  instead of showing zeros.

## 0.5.0 — 2026-11-11

Final release: the tree of 0.5.0-rc4, confirmed by the user on the VM (2026-11-11). Checked on the
VM: connection form per type, Vinchin regression (Probe, sync, Coverage, Backup objects, Audit
evidence tabs 1–8, Excel export), the Manual page, the ticket dry run, and Veeam Probe with an
empty Host. The entries 0.5.0-rc1 to rc4 below are its content.

- Veeam B&R 13 stays a **preview**: not verified against a real Veeam server.
- It also carries the 0.4.0 release candidates (rc1 to rc6; 0.4.0 had no final of its own). Their
  tickets and Risk Register findings are **off until switched on**. The Problem, the follow-up
  "Backup succeeded again" and the BCKP-* findings are not yet verified on the VM.

## 0.5.0-rc4 — 2026-11-11 (release candidate)

- **Probe no longer ends on GLPI's error page.** A connection with no Host now says "Host is empty:
  enter the backup server address in Setup > Backup Info > Connections." on Probe, in the sync log
  and on the connection's last result, for every type. In rc3 a Veeam connection without a Host
  built the address `https://:9419/...` and the Probe page failed. Found on the VM.
- Probe and Sample audit endpoints show any other unexpected error as a "Probe failed: ..." line.
  Messages carry the method and path only, never credentials.

## 0.5.0-rc3 — 2026-11-11 (release candidate)

- **The user manual ships with the plugin.** Backup Info › Manual now shows the manual for 0.5.0
  (written for the suite, reviewed by the orchestrator) instead of "no manual yet". It covers
  Vinchin and Veeam connections, including why Veeam has no API key (username and password only).
- Build: the manual is copied with LF line ends, byte-equal to the reviewed file.
- Same code as rc2 otherwise. The rc2 VM checks that passed still count.

## 0.5.0-rc2 — 2026-11-10 (release candidate)

- **Connection form: Host, API key and the other connection fields are shown again.** In rc1 the
  form hid every field of the chosen type (Host, Verify TLS, Authentication, API key, Username,
  Password, API version), so a connection could not be pointed at a server or given a key. The
  show/hide list was built from the type labels instead of the type keys. Found on the VM.

## 0.5.0-rc1 — 2026-11-10 (release candidate)

- **Veeam Backup & Replication 13 (preview).** A new connection type, **Veeam B&R 13 (preview, not
  verified on a server)**. Read-only: login and logout are the only requests that are not reads.
  - It reads backup objects, restore points, job and backup copy sessions (newest first), the
    per-VM task sessions with the failure reason, repository states (capacity, used, free,
    online), and authorization and malware events.
  - New connection field **API version** (default `1.3-rev2` for 13.1; `1.3-rev1` for 13.0.1).
    The form shows only the fields of the chosen type.
  - Probe shows one `_check` line per endpoint: OK, unexpected shape, refused (role?) or error.
  - Installer guide: `docs/veeam-installer-checklist.md` (service account, API version, TLS,
    reading Probe, what to verify on the first server).
- **Declared gaps.** When a source cannot provide a section, the Audit evidence page and the Excel
  export say so in that section's note. For Veeam:
  - Coverage: the platform VM list (protected or not) is not read.
  - Restore tests: SureBackup verifications are not imported.
  - Activity: no job operation log, no system alarms, no login source IP. Authorization events need
    Security Administrator, and malware events need Incident API Operator.
  - Targets: no tape.
- **Brand-neutral sources.** Sources share one HTTP transport, one run-history and failure-reason
  interface, and per-type form fields, defaults and gaps. Vinchin works as before.
- **Automatic Incidents and Problems.** They are created without GLPI business rules
  (`_skip_rules`), and the template's technicians are added after the ticket exists, so production
  rules cannot re-route them. The dry run also warns when a template sets no category, or assigns
  more than one group (only one is kept on production).
- **Manual.** A **Manual** link in the Backup Info menu and in Setup opens the user manual when it
  ships with the plugin. It warns when the manual documents an older version.
## 0.4.0-rc6 — 2026-11-06 (release candidate)

- **Links to GLPI assets and restore tests.**
  - Backup objects: the VM name and the Computer open the GLPI Computer.
  - Backup objects: a new **Restore test** column shows the Computer's newest restore test (date and
    result). It opens that Computer's restore tests; with none yet, **Record a test** opens a new
    test for it (restore-test CREATE right only).
  - Audit evidence: the Computer opens the GLPI Computer on tabs 1 to 6. A name shared by two
    in-scope Computers stays plain. On tab 5, Last test and Tests in period open the Computer's
    restore tests.
  - Links are screen only; the exports are unchanged.

## 0.4.0-rc5 — 2026-11-06 (release candidate)

- **Backup objects: the backup results that exist, for auditors.**
  - New columns: Restore points, Size, Last run, and Result (green success, red failed, yellow
    other), with the failure reason on hover.
  - Last run is the newest backup run the sync stored for that object (same connection and VM name).
    No call to the backup system.
  - The list uses the same GLPI table: filter row, sort, pages, and the Columns menu. The buttons
    Needs review, Pinned, Matched and All stay as they were.
- Audit evidence and Backup objects share one table script (filter row, Columns menu).

## 0.4.0-rc4 — 2026-11-06 (release candidate)

- **Audit evidence: filters, sort, pages and a column choice on every tab.**
  - Each tab uses GLPI's own table: a Filter button with a filter row, sorting by column, and
    pages with the user's page size. The 500-row screen limit is gone.
  - Columns with few values (statuses, Computers, jobs) filter by a choice list; the others by text.
  - Filters run on every row of the period, not only the rows on screen. The tab title shows
    "(12 of 131)" while a filter is on.
  - **Columns** hides or shows columns. The choice is kept per tab in the browser.
  - The Excel and CSV exports are unchanged: always every row and every column.

## 0.4.0-rc3 — 2026-11-06 (release candidate)

- **Optional follow-up "Backup succeeded again"**, off by default. When a later backup of the same
  Computer succeeds, one follow-up is added to its open plugin Incident, with the time, job and VM.
  - It is added once per Incident.
  - The Incident is not solved or closed; the technician decides.
  - The dry run counts them.
- Setup: the "Sync now" text no longer says "hourly"; the interval is the automatic action's own.
- **Setup page in tabs:** one card with the tabs Connections, Backup policy, Fields mapping, and
  Tickets and findings in its header. There is no extra card inside a tab.
  - The Fields tab shows a warning mark when the sync cannot write Fields.
  - Save on any settings tab saves them all.
  - The browser remembers the last tab, so it opens again after Save.

## 0.4.0-rc2 — 2026-11-05 (release candidate)

- **Risk Register codes are now `BCKP-COVERAGE`, `BCKP-RESTORE` and `BCKP-REPEAT`.** The rc1 codes
  started with "BI-", which reads as Business Intelligence.
  - Findings written by rc1 are renamed at the next sync. Their status and links are kept.

## 0.4.0-rc1 — 2026-11-05 (release candidate)

Follow-up of backup failures in GLPI (stage 3). **Everything is off until switched on** in
Setup › Backup Info › Tickets and findings.

- **Incident per failed backup.** One Incident is opened for each failed run × Computer that must be
  backed up, once. Only Failed runs count, not Warning. Runs that started before the switch was
  turned on never open one. The Computer is linked, and the content gives the reason, job, times,
  VM, connection and run reference.
- **Problem for repeated failures.** It opens after 3 failures within 30 days; both numbers are in
  Setup. The Computer and its Incidents are linked to it, and new Incidents are linked while it is
  open. After it is solved, a new streak opens a new Problem.
- **Ticket templates.** "Backup Info - Backup failed" (Incident) and "Backup Info - Repeated backup
  failure" (Problem) are created on upgrade, in the root entity and recursive.
  - Their predefined fields are copied into each ticket: requester, assigned groups, supplier,
    category, urgency and impact. GLPI does not apply them to a ticket added by code.
- **The plugin never edits, solves or closes a ticket.** It only adds tickets and links them.
- **Dry run.** "What would be created now" lists the would-be tickets and writes nothing. It warns
  when a template assigns nobody or has no requester.
- **Risk Register findings**, when Risk Register is active. There is one finding per entity and
  code, mapped to ISO 27001 A.8.13:
  - BI-COVERAGE (BCKP-COVERAGE from rc2): not protected;
  - BI-RESTORE (BCKP-RESTORE from rc2): no passed restore test in its interval;
  - BI-REPEAT (BCKP-REPEAT from rc2): a Problem is open.
  - The status someone sets is kept. When the signal goes, a "Signal cleared" note is added.
- **Tab 4 Failures** shows the Incident and the Problem of each failure.

## 0.3.0 — 2026-11-05

Audit evidence release (ISO 27001, internal audit, ICOFR). Same code as 0.3.0-rc7, confirmed on the
test VM. The entries below, rc1 to rc7, are its content.

## 0.3.0-rc7 — 2026-11-05 (release candidate)

- **The audit page no longer calls the backup system.** Every tab reads GLPI, so the page loads
  faster and still works when the backup system cannot be reached.
- **Daily snapshots.** Each sync stores today's backup targets and platform VMs, one snapshot per
  connection and day; a later sync on the same day replaces it. Retention follows "keep runs (months)".
  A read that fails keeps the last good snapshot.
- **8. Backup targets** shows the newest snapshot inside the chosen period, so a past period shows the
  targets as they were at its end. New columns: **Used at period start** (from the oldest snapshot
  of the period) and **As of**. A period before the first snapshot says so.
- **2. Coverage** takes its platform report from the same snapshots.
- The short-lived cache of live reads (rc4) is removed.

## 0.3.0-rc6 — 2026-11-05 (release candidate)

Groundwork for many backup brands. The plan covers Vinchin, NetBackup, Backup Exec, Veeam, Acronis,
Commvault, Rubrik, HCI backup (Sangfor, VMware, H3C, Proxmox) and RBA-GX.

- **One event shape for every brand.** Copy runs, job logs, system logs and system alarms are stored
  as common events. The fields are: time, end time, ref, user, level, action, message, job, VM,
  status, item status, error, source IP, restore points and size.
  - Each source converts its own rows. Vinchin is the first.
  - The rc5 events, stored in Vinchin's own shape, are cleared once on upgrade. The next sync reads
    them back.
- **8. Backup targets** (new tab, read live) lists the disk, NAS and tape storages with node,
  capacity and online status, then the tape libraries.
  - Each tape group lists the copy jobs that write to it.
  - On Vinchin, storage type 10 is a tape group and 6 is an NFS share.
- **Tab 7 hides this GLPI server's own logins.** These are the plugin's API sessions, several per
  sync.
  - The page says how many it hid. Tick **Show this server's logins** to list them; exports follow
    the same choice.
  - Other actions from that address stay listed.
  - The server's addresses are set in Setup › Backup Info. Blank = the address the web server
    answers on.
  - A new Source IP column is added.
- **Per-run detail reads stop after the first refusal in a sync.** On the VM, Vinchin answers
  `/jobs/history/{uuid}` with "code -1". The failed runs still take their job's Computers.

## 0.3.0-rc5 — 2026-11-05 (release candidate)

- **Runs are linked to Computers when read, not when stored.** A VM matched or pinned later (Backup
  objects › Pin) now brings its older runs into tabs 3 and 4. Stored runs still never change.
  The sync also keeps the VM name of runs whose objects are not matched yet.
- **Off-site copies and activity are stored in GLPI.** These are copy runs, job logs, system logs and
  system alarms.
  - They are read by the sync and stored once, never changed, so they outlive Vinchin's retention.
  - The first sync reads back up to 400 days, bounded by each list's row cap.
  - They are kept as long as runs (Setup: runs kept, months).
  - The cron log shows `events stored copy N, joblog N, syslog N, sysalarm N`.
- Tabs 6 and 7 read the stored events. Only tab 2 (Coverage) is still read live.
- **Probe › Sample audit endpoints** adds cards for backup targets: `/backupmanager/report/storage`,
  `/storages`, `/tapes/job` and `/tapes`. The `/jobs/history/{uuid}` sample now prefers a VM job's
  failed run.

## 0.3.0-rc4 — 2026-11-04 (release candidate)

- The audit page shows one tab per section instead of seven stacked cards.
- Exports name the real user under "Generated by", not "cron".

## 0.3.0-rc3 — 2026-11-04 (release candidate)

Changes after the rc2 VM test.

- **Excel export.** Every section exports as a real `.xlsx` sheet. The CSV link stays.
  - The sheet has a bold header block, a frozen header row, a filter and readable column widths.
  - Text is always written as text, so a value like `=1+1` can never run as a formula.
  - **Export all sections (Excel)** gives one workbook: an Info sheet, then one sheet per section.
  - The workbook is zipped with the ZipStream library GLPI 11 ships, or with ext-zip. Without
    either, the export falls back to CSV.
- **Faster audit page.** The page opens at once, then fills each section with its own request: the
  GLPI sections first, then the three read from the backup system.
- **Live reads are cached a short while** (5 minutes for an open period, 1 hour for a closed one), so
  viewing and then exporting does not page through Vinchin again. A failed read is never cached.
- Coverage and off-site copies no longer call Vinchin when no Computer is in scope.
- **The page says why it is empty.** Either nothing is marked as must be backed up, or N Computers
  are marked but none is in your active entities.

## 0.3.0-rc2 — 2026-11-04 (release candidate)

Audit evidence, stage 2 (spec approved 2026-11-04). Nothing is written to Vinchin; nothing is
written to tickets or the Risk Register yet (stage 3, 0.4.0).

**Backup runs are stored in GLPI** (the ICOFR population)
- The Sync cron now stores every backup run, newest first. It stops at the first page that is
  already stored; the first run backfills up to 20 pages (Setup: runs kept 36 months, 0 = forever).
- Stored runs are never changed. The cron log shows `runs stored N (failed F)`.
- Failed runs:
  - get their per-VM result from Vinchin (at most 100 detail reads per sync);
  - get their reason from the matching job alarm (same job, ±60 s). With no matching alarm the reason
    stays empty; it is never guessed.
- Successful runs take the Computers of their job.

**Restore tests** (ISO 27001 A.8.13)
- New record per Computer: date, method, result, restore time achieved, tester and comments.
  Evidence is attached in its Documents tab.
- Menu: Tools ICT › Backup Info › Restore tests.
- New right "Restore tests"; Super-Admin gets every level.
- How often a test is required is flexible:
  - a Setup default (12 months; 0 = not required);
  - overridable per Computer on its Backup tab (blank = default, 0 = exempt).
- Only a **passed** test restarts the clock. A failed one is listed but does not count.
- The Backup tab of a Computer shows:
  - the status (tested / due within 30 days / overdue / none / not required);
  - the next due date;
  - the last 5 tests;
  - an "Add restore test" link.
- Vinchin restore-point verifications (ping, heartbeat, boot screenshot, integrity) are imported as
  read-only restore tests. Up to 50 restore points are read per sync, in rotation.

**Audit evidence page** (Tools ICT › Backup Info › Audit evidence, report right)
- Per month, quarter or year (default: last full month), for the Wajib Backup Computers in your
  entities. Seven sections:
  1. backup policy;
  2. coverage, including the backup system's own list of unprotected VMs;
  3. backup runs (population);
  4. failures with reason;
  5. restore tests at period end;
  6. off-site copies;
  7. job changes, logins and alarms.
- System log and alarms are shown only to Backup Info configuration users.
- Each section exports as CSV:
  - UTF-8, opens in Excel with accents intact;
  - a header block giving period, scope, who exported it and when, and the plugin version;
  - cells that a spreadsheet would run as a formula are neutralised.

**Probe:** Sample audit endpoints also reads `/jobs/history/{uuid}` (the per-VM result of the
first failed run). This endpoint is in the doc but has not been seen on the VM yet.

## 0.3.0-rc1 — 2026-11-03 (release candidate)

Audit evidence, stage 1 (user 2026-11-03: ISO 27001, internal audit, ICOFR):
- Probe page: **Sample audit endpoints** button. Read-only, one page per Vinchin endpoint:
  failed runs (`/jobs/history`, status 4), job and system alarms, job and system logs, VM
  report, verification reports (`/industry/report`), restore verification and virus scan of a
  sampled restore point, copy history of a copy or replica job. Credentials masked. A refused
  endpoint is one warning line, so the sample shows what this API key may read before the
  audit evidence page and Risk Register / ITSM ticket integration are built on it.

## 0.2.0 — 2026-11-03

Final release: the tree of 0.2.0-rc11, confirmed by the user on the VM (2026-11-03):
Probe and RPO per job schedule, Backup Status = Yes and Backup Media on vm-test-02, no
history on a second sync, values visible from other entities, wrench in Setup > Plugins,
upgrades without errors. Changes since 0.1.0: see the 0.2.0-rc1 to rc11 entries below.

## 0.2.0-rc11 — 2026-11-03 (release candidate)

rc10 checked on the VM: Probe RPO per job (360 h two-week, 48 h daily, 192 h weekly).
Fields were not written at all ("Computers updated in Fields: 0"):
- Cause: "Backup Media - Content" is a **multiple** dropdown, which the plugin refused, and
  that one problem stopped every write, Backup Status included.
- A multiple dropdown media field is now supported: the sync writes one entry (the field is
  filled by the sync), compared with the stored value so history is written only on change.
- Backup Status is written whenever it can be, even if the media field has a problem; Setup
  still lists the problem.
- Sync now shows why Fields were not updated (the mapping problems) instead of only "0", and
  a value Fields refuses is logged once per run with the item and columns.

## 0.2.0-rc10 — 2026-11-03 (release candidate)

rc9 checked on the VM: wrench, Setup, RPO 360 h for VM-TEST-02 with a search, asset status.
- Probe without a keyword showed every row as "26 h (global)": it read the schedules of the
  first five jobs in Vinchin's list, not of the sampled objects' jobs. Probe now reads the
  whole job list (as the sync does) and the details of the sampled objects' jobs; the list is
  not filtered by the keyword, since a VM name need not appear in its job name. The sync was
  not affected.
- Build: the zip is checked for local-only files (.graphifyignore, graphify, CLAUDE*.md,
  dotfiles) and refused if any is found.

## 0.2.0-rc9 — 2026-11-03 (release candidate)

- Setup > Plugins: the wrench opens the ICT Tools settings page on Backup Info's section
  (`config_page`, user 2026-11-03).
- Manual and one-time Vinchin jobs are named as such in the sync log and Probe ("manual job,
  no schedule (global RPO used)") instead of "schedule not understood"; their rows show
  "(global)".

## 0.2.0-rc8 — 2026-11-02 (release candidate)

Job schedule format checked against the official Vinchin v9 RESTful API doc (create/modify
job and archive sections; the GET /jobs/{ID} section is out of date):
- `frequency` "s<N>" = every N weeks, s1–s20, full backups only; blank = every week (was
  read as "unknown"). Anything else ("d3", "s21", 0) = unknown schedule: global RPO, an error
  line naming the job in the sync log and Probe. Never guessed or capped.
- `days`: weekly 7-flag mask with index 0 = Monday, monthly 31-flag mask; 0/1 or booleans.
- `time_strategy_backup_type` "oncetime" / "manual": no schedule (global RPO).
- Any strategy not understood makes the job's whole schedule unknown (it could be the
  shorter one).

## 0.2.0-rc7 — 2026-11-02 (release candidate)

- Job schedule read in the shape this Vinchin really returns (Probe on the VM): weekly `days`
  is a 7-flag weekday mask (`[0,0,0,0,1,0,0]`) and `frequency` a string (`"s2"` = every
  2 weeks). rc6 read them as day numbers and as 1 week, so a two-week job showed 144 h;
  it is now 336 h (RPO 360 h with the default grace). The documented shapes still work.

## 0.2.0-rc6 — 2026-11-02 (release candidate)

- **RPO per backup object from the job's real schedule.** Job names do not follow the schedule
  (a "(WEEKLY)" job runs every two weeks), so the sync reads each job's `time_strategy` from
  Vinchin (`GET /jobs`, then `GET /jobs/{ID}` for the jobs the objects name): daily 24 h,
  every N weeks, weekdays, month days; the longest gap between runs is the interval, and with
  several strategies (full weekly + incremental daily) the shortest wins.
- A backup is **expired** when older than *schedule + grace*. Grace is set in Setup
  (default 24 h, 0–168). The existing RPO (default 26 h) applies only when a job's schedule
  is unknown.
- Asset tab and Probe show the RPO per row and where it came from:
  `360 h (schedule 336 h + 24 h)` or `26 h (global)`. Coverage states the rule.
- A schedule that cannot be read never fails the sync: that object uses the global RPO, and
  the sync log says how many schedules were not read.
- Fields "Backup Status" is unchanged (Yes for protected and expired).
- Upgrade: new column `objects.schedule_hours` (NULL = unknown), new setting `rpo_grace_hours`.

## 0.2.0-rc5 — 2026-11-02 (release candidate)

- Probe page: Backup Info sub-nav (Coverage, Backup objects, Probe) now shows on the Probe page
  too; before, opening Probe hid the other tabs.
- Probe page: job schedules. One page of `GET /jobs` (with the search keyword), then
  `GET /jobs/{ID}` per job, shown raw: `time_strategy` (type 1 daily, 2 weekly, 3 monthly;
  `frequency`; `days`) and `next_time`. Job names do not follow the real schedule (a "(WEEKLY)"
  job runs every two weeks), so the RPO per job will be read from this, once the VM sample
  shows the fields. No RPO change in this build.

## 0.2.0-rc4 — 2026-11-02 (release candidate)

- Probe page: optional **Search** (VM or job name). Vinchin's `search` is sent to both endpoints,
  so the newest runs of one job, with their status, can be checked with API access only
  (no Vinchin console needed). Needed to settle the RPO for WEEKLY jobs.

## 0.2.0-rc3 — 2026-11-02 (user: Setup placement and filter OK on the VM)

From the first Probe run on the VM (rc2):
- **Connections are managed in Setup**: list, add, edit and delete inside Backup Info's section
  of the ICT Tools settings page. The "Connections" entry is gone from the Tools ICT menu; old
  `connection.php` / `connection.form.php` links forward to that section.
- Vinchin's `"ip": "--"` (and `-`, `N/A`) is read as "no IP", so it never takes part in matching.
- Probe's job-history sample is the newest rows (`sort=start_time`, `order=desc`, one retry
  without sort); before, Vinchin returned the oldest rows.
- Backup objects page: the state filter is a bordered button group (the pills had no visible
  borders and an unreadable active state).

## 0.2.0-rc2 — 2026-11-02 (superseded by rc3; Probe checked on the VM)

- Upgrade step "CREATE/PURGE for config UPDATE holders" now reads the rights back and sets its
  one-shot marker `config_rights_v020` only when every holder is complete; otherwise the next
  upgrade retries (hub §4 rule of 2026-11-02). rc1 was never deployed.

## 0.2.0-rc1 — 2026-11-02 (superseded by rc2, never deployed)

Backup status from Vinchin on GLPI Computers. Spec:
`docs/superpowers/specs/2026-10-28-backupinfo-vinchin-design.md`.

### Added
- **Connections** to backup systems (Vinchin now; the source contract is ready for Sangfor SCP and
  Hyper-V). API key and password are encrypted with GLPIKey, never shown again in the form, never
  written to the item history.
- **Vinchin client** speaking the console protocol: signed requests (AES `sign` + `timestamp`),
  CSRF token rotation with retry on code 910087, API-key or login (RSA password) mode, paging.
  Source data: Backup Object list; job history as fallback.
- **Matching** of backup objects to Computers: VM name first, then IP; ambiguous results go to
  review, never to the first hit. Manual pin / unpin on the **Backup objects** page.
- **Status** per Computer: protected (last backup within the RPO, default 26 h), expired, none.
- **Fields plugin integration**: writes "Backup Status" (Yes for protected and expired) and
  "Backup Media - Content", only when the value changes; reads "Wajib Backup" for the backup
  policy and never writes it. Container and fields are chosen by name in Setup.
- **Backup policy and coverage**: mandatory Computers from the "Wajib Backup" field or a manual
  list; **Coverage** page in Tools ICT.
- **Backup** section in the shared Tools ICT asset tab (order 100); search options 8370–8372 on
  Computer.
- **Setup** section on the ICT Tools settings page: connections, RPO (1–720 h), policy mode,
  Fields mapping, Sync now.
- **Probe** page (config UPDATE): a read-only five-row sample per endpoint from one connection,
  showing the raw rows (credentials masked), the plugin's reading and the match result.
- Automatic action **Sync** (hourly).

### Changed
- Rights: `plugin_backupinfo_config` now offers READ, UPDATE, CREATE, PURGE. On upgrade, profiles
  that held config UPDATE receive CREATE and PURGE once.
- Connections table: `host`, `auth_mode`, `username`, `password`, `verify_tls`, sync status
  columns; `api_url` is copied into `host`; `api_url`, `api_secret`, `token`, `site` are dropped.

### Removed
- rc1 pages Dashboard, Jobs, Storage, Report, Assets and their tables (dropped once on upgrade).
  Excel import is kept in the tree but not wired.

### Safety
- A failing connection never deletes its stored objects; an empty answer while objects are stored
  is treated as an error; a job-history fallback run never deletes objects.
- Objects of inactive or deleted connections stop counting as backups.

### Needs confirmation on the VM
Fields writes under cron (history only on real changes, dropdown entries visible to all
entities), connection add/delete for a non-Super-Admin profile, upgrade from 0.1.0-rc2
(markers, dropped tables, rights), Probe page against the real Vinchin.

## 0.1.0-rc2 — 2026-10-28
- Zip with a top folder; duplicate install functions removed; missing `use` imports; Profile
  rights matrix; settings section returned to the shared page; ConfigTab r5.
