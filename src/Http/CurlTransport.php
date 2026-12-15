<?php

namespace GlpiPlugin\Backupinfo\Http;

final class CurlTransport implements Transport
{
    public function send(string $method, string $url, array $headers, ?string $body, bool $verifyTls): array
    {
        // GLPI's server-side URL allowlist (GLPI_SERVERSIDE_URL_ALLOWLIST), as GLPI 11 applies it to its
        // own webhooks and feeds. Checked on scheme, host and path (allowlistUrl()): GLPI's default list refuses a port or
        // credentials, and backup servers listen on their own port. GLPI 12 has no isUrlSafe(). No
        // redirect is followed (CURLOPT_FOLLOWLOCATION stays off), so there is no other target to check.
        if (method_exists(\Toolbox::class, 'isUrlSafe') && !\Toolbox::isUrlSafe(self::allowlistUrl($url))) {
            throw new \RuntimeException(sprintf(
                'Connection refused by GLPI: %s is not in the server-side URL allowlist (GLPI_SERVERSIDE_URL_ALLOWLIST).',
                self::allowlistUrl($url)
            ));
        }
        $ch = curl_init($url);
        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = $k . ': ' . $v;
        }
        $respHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $lines,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_CONNECTTIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => $verifyTls,
            CURLOPT_SSL_VERIFYHOST => $verifyTls ? 2 : 0,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$respHeaders): int {
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $respHeaders[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
                }
                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $out = curl_exec($ch);
        if ($out === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new \RuntimeException('Connection failed: ' . $err);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ['status' => $status, 'headers' => $respHeaders, 'body' => (string) $out];
    }

    /**
     * PURE. The copy of $url that the allowlist judges: scheme, host and path, without port,
     * credentials, query or fragment ("https://backup.example.test:9419/api/v1?x=1" ->
     * "https://backup.example.test/api/v1"). Not http(s), or no host, gives '' (refused by any
     * allowlist).
     */
    public static function allowlistUrl(string $url): string
    {
        $p = parse_url($url);
        if (!is_array($p) || !isset($p['scheme'], $p['host']) || $p['host'] === ''
            || !in_array(strtolower($p['scheme']), ['http', 'https'], true)) {
            return '';
        }
        return strtolower($p['scheme']) . '://' . $p['host'] . ($p['path'] ?? '/');
    }
}
