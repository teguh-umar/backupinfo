<?php

// 0.6.0-rc8: Backup targets page (own tab, capacity cards and bars). Fake data only.

require __DIR__ . '/bootstrap.php';

foreach (['Summary', 'TargetsView', 'Menu'] as $f) {
    require_once BI_ROOT . "/src/$f.php";
}
if (!function_exists('htmlescape')) {
    function htmlescape(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

use GlpiPlugin\Backupinfo\TargetsView;

$t = static fn (string $kind, string $name, string $total, string $used, string $free, string $online = 'yes', string $jobs = ''): array
    => ['kind' => $kind, 'name' => $name, 'type' => 'Local disk', 'node' => 'node-1', 'total' => $total, 'used' => $used, 'free' => $free, 'online' => $online, 'jobs' => $jobs, 'detail' => ''];
$latest = [1 => ['taken_at' => '2026-12-10 23:00:00', 'rows' => [
    $t('disk', 'DISK-A', '100GB', '50GB', '50GB'),
    $t('nas', 'NAS-B', '100GB', '95GB', '5GB'),
    $t('tape', 'TAPE-C', '', '', '', 'no', 'COPY-1, COPY-2'),
    $t('disk', 'DISK-D', '1TB', '700GB', ''),
]]];
$first = [1 => ['taken_at' => '2026-11-10 23:00:00', 'rows' => [
    $t('disk', 'DISK-A', '100GB', '20GB', '80GB'),
    $t('disk', 'DISK-D', '1TB', '700GB', ''),
]]];
$m = TargetsView::model($latest, $first, [1 => 'Vinchin A']);

check('model: every target, fullest first, no capacity last', array_column($m['targets'], 'name') === ['NAS-B', 'DISK-D', 'DISK-A', 'TAPE-C'], json_encode(array_column($m['targets'], 'name')));
$byName = array_column($m['targets'], null, 'name');
check('model: percent used', $byName['NAS-B']['pct'] === 95.0 && $byName['DISK-A']['pct'] === 50.0 && $byName['TAPE-C']['pct'] === null);
check('model: free computed when not reported', $byName['DISK-D']['free'] === 324 * 1024 ** 3 && $byName['DISK-D']['pct'] === 68.4);
check('model: growth over the window and days until full', $byName['DISK-A']['growth'] === 30 * 1024 ** 3 && $byName['DISK-A']['span'] === 30
    && $byName['DISK-A']['fullDays'] === 50);
check('model: no growth when not in the oldest snapshot, or flat', $byName['NAS-B']['growth'] === null && $byName['DISK-D']['growth'] === 0 && $byName['DISK-D']['fullDays'] === null);
check('model: levels (95% critical, 50% filling in 50 days warning, 68% flat ok)', $byName['NAS-B']['level'] === 'critical'
    && $byName['DISK-A']['level'] === 'warning' && $byName['DISK-D']['level'] === 'ok');
check('model: totals of targets with a capacity, near full, offline, kinds', $m['count'] === 4 && $m['total'] === 1224 * 1024 ** 3
    && $m['nearFull'] === 2 && $m['offline'] === 1 && $m['kinds'] === ['disk' => 2, 'nas' => 1, 'tape' => 1] && $m['asOf'] === ['Vinchin A 2026-12-10 23:00:00']);
check('level: thresholds', TargetsView::level(79.9, null) === 'ok' && TargetsView::level(80.0, null) === 'warning' && TargetsView::level(90.0, null) === 'critical'
    && TargetsView::level(10.0, 25) === 'critical' && TargetsView::level(null, null) === 'ok');

$html = TargetsView::render($m);
check('render: five KPI cards and one bar per target with a capacity', substr_count($html, 'card card-sm') === 5 && substr_count($html, 'class="progress-bar') === 3);
check('render: bars tall enough for their label (VM, 2026-12-14)', substr_count($html, 'class="progress progress-lg" style="height:1.5rem"') === 3 && str_contains($html, 'font-size:.8rem'));
check('render: bar colours by level', str_contains($html, 'progress-bar bg-danger') && str_contains($html, 'progress-bar bg-warning') && str_contains($html, 'progress-bar bg-success'));
check('render: offline badge, jobs line, no capacity note', str_contains($html, 'badge bg-danger-lt') && str_contains($html, 'COPY-1, COPY-2') && str_contains($html, 'Capacity not reported'));
check('render: growth line', str_contains($html, '+30.0 GB in 30 days') && str_contains($html, 'full in about 50 days'), TargetsView::line($byName['DISK-A']));
$evil = TargetsView::model([1 => ['taken_at' => '2026-12-10 23:00:00', 'rows' => [$t('disk', '<script>x</script>', '1GB', '1GB', '0GB')]]], [], [1 => '<b>c</b>']);
check('render: names escaped', !str_contains(TargetsView::render($evil), '<script>') && !str_contains(TargetsView::render($evil), '<b>c</b>'));
$empty = TargetsView::render(TargetsView::model([], [], []));
check('render: no snapshot says so, no bars', str_contains($empty, 'No snapshot') && !str_contains($empty, 'progress-bar'));

// --- wiring
$menu = (string) file_get_contents(BI_ROOT . '/src/Menu.php');
check('menu: Backup targets right after Backup objects', (bool) preg_match("/\\\$options\['objects'\][^;]*;\s*(\/\/[^\n]*\n\s*)?\\\$options\['targets'\]/s", $menu)
    && str_contains($menu, '/plugins/backupinfo/front/targets.php'));
$page = (string) file_get_contents(BI_ROOT . '/front/targets.php');
check('page: view right, read-only, snapshots, exports', str_contains($page, 'Session::checkRight(RightDefinition::VIEW, READ)')
    && !preg_match('/->(add|update|delete)\(|doQuery/', $page) && str_contains($page, "pick('target'") && str_contains($page, "'xlsx'") && str_contains($page, 'Csv::render('));
check('page: brand gaps carried from Audit evidence', str_contains($page, "AuditPage::gapsFor(\$conns, 'targets')"));

// GLPI 11 runs a front file inside a function (LegacyFileLoadController): $DB must be declared
// global there, or it is null (0.6.0-rc8 VM error on targets.php, 2026-12-10).
foreach (glob(BI_ROOT . '/front/*.php') ?: [] as $file) {
    $src = (string) file_get_contents($file);
    $top = preg_replace('/function\s*\w*\s*\([^)]*\)[^{]*\{.*?\n\}/s', '', $src) ?? $src; // file scope only
    if (str_contains($top, '$DB->') || str_contains($top, '$DB,')) {
        check('front/' . basename($file) . ': global $DB at file scope', (bool) preg_match('/^global \$DB;/m', $src));
    }
}

done();
