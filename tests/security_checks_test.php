<?php

// Suite CI security checks (parime rules v1.15.1, 0.6.1-rc2): CSV formula neutralization on every
// line, and GLPI's server-side URL allowlist before any outgoing HTTP call.

namespace {
    require __DIR__ . '/bootstrap.php';
    require BI_ROOT . '/src/Csv.php';
    require BI_ROOT . '/src/Http/Transport.php';
    require BI_ROOT . '/src/Http/CurlTransport.php';

    /** Stand-in for GLPI's Toolbox: records what was checked, answers from $GLOBALS['allow']. */
    final class Toolbox
    {
        public static array $seen = [];

        public static function isUrlSafe(string $url): bool
        {
            self::$seen[] = $url;
            return (bool) ($GLOBALS['allow'] ?? false);
        }
    }
}

namespace {
    use GlpiPlugin\Backupinfo\Csv;
    use GlpiPlugin\Backupinfo\Http\CurlTransport;

    // ---- CSV ----
    check('neutralizeRow: formula starts get a quote', Csv::neutralizeRow(['=1+1', '+a', '-b', '@c', "\tx", "\ry", 'ok'])
        === ["'=1+1", "'+a", "'-b", "'@c", "'\tx", "'\ry", 'ok']);
    check('neutralizeRow: real numbers kept, keys dropped', Csv::neutralizeRow(['a' => -5, 'b' => 2.5, 'c' => null]) === [-5, 2.5, '']);
    $csv = Csv::render(['=label' => '@value'], ['columns' => ['-Name', 'Size'], 'rows' => [['=HYPERLINK("x")', 3]]]);
    check('render: header block neutralized', str_contains($csv, "'=label,'@value"));
    check('render: column headers neutralized', str_contains($csv, "'-Name,Size"));
    check('render: data rows neutralized', str_contains($csv, "\"'=HYPERLINK(\"\"x\"\")\",3"));
    $src = (string) file_get_contents(BI_ROOT . '/src/Csv.php');
    check('every fputcsv passes Csv::neutralizeRow() directly', preg_match_all('/fputcsv\(\$fh, ([^,]+)/', $src, $m) === 3
        && count(array_filter($m[1], static fn($a) => str_starts_with($a, 'self::neutralizeRow('))) === 3);

    // ---- outgoing URL allowlist ----
    check('allowlistUrl: port, credentials, query and fragment dropped, path kept',
        CurlTransport::allowlistUrl('https://user:pw@backup.example.test:9419/api/v1/jobs?x=1#f') === 'https://backup.example.test/api/v1/jobs');
    check('allowlistUrl: no path gives /', CurlTransport::allowlistUrl('http://backup.example.test:8443') === 'http://backup.example.test/');
    check('allowlistUrl: scheme lower-cased', CurlTransport::allowlistUrl('HTTPS://backup.example.test/a') === 'https://backup.example.test/a');
    check('allowlistUrl: not http(s), no host or garbage gives empty', CurlTransport::allowlistUrl('file:///etc/passwd') === ''
        && CurlTransport::allowlistUrl('gopher://backup.example.test/') === '' && CurlTransport::allowlistUrl('not a url') === '');

    $GLOBALS['allow'] = false;
    Toolbox::$seen = [];
    $refused = '';
    try {
        (new CurlTransport())->send('GET', 'https://backup.example.test:9419/api/v1/jobs', [], null, true);
    } catch (\RuntimeException $e) {
        $refused = $e->getMessage();
    }
    check('send: refused by the allowlist before any connection', str_contains($refused, 'not in the server-side URL allowlist')
        && str_contains($refused, 'https://backup.example.test/api/v1/jobs'));
    check('send: allowlist asked with the port-less copy', Toolbox::$seen === ['https://backup.example.test/api/v1/jobs']);

    $GLOBALS['allow'] = true;
    $failed = '';
    try {
        (new CurlTransport())->send('GET', 'http://127.0.0.1:1/', [], null, true);
    } catch (\RuntimeException $e) {
        $failed = $e->getMessage();
    }
    check('send: allowed URL goes on to cURL', str_starts_with($failed, 'Connection failed') || $failed === '' );
    $tsrc = (string) file_get_contents(BI_ROOT . '/src/Http/CurlTransport.php');
    check('send: redirects never followed', str_contains($tsrc, 'CURLOPT_FOLLOWLOCATION => false'));
    check('send: allowlist checked before curl_init', strpos($tsrc, '\Toolbox::isUrlSafe(') < strpos($tsrc, 'curl_init('));

    done();
}
