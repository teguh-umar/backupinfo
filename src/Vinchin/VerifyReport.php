<?php

namespace GlpiPlugin\Backupinfo\Vinchin;

/**
 * The data verification report of one verification run (GET /verification/job/report,
 * data.report: HTML, the same page Vinchin mails). Pure.
 *
 * summarize() describes the report for the Probe page without its bulk: size, the images
 * (embedded data: URIs or links to the backup server, which then need their own read), and
 * an excerpt of its text. Data URIs are cut down to their type and size.
 */
final class VerifyReport
{
    public const EXCERPT = 1500;

    /** The HTML from the endpoint's data: a string, or {report: string}. '' when absent. */
    public static function html(mixed $data): string
    {
        if (is_string($data)) {
            return $data;
        }
        if (is_array($data) && is_string($data['report'] ?? null)) {
            return $data['report'];
        }
        return '';
    }

    /**
     * @return array{empty:bool, bytes:int, images:int, image_sources:list<array<string,mixed>>, text_excerpt:string, html_excerpt:string}
     */
    public static function summarize(string $html): array
    {
        $sources = [];
        if (preg_match_all('/<img\b[^>]*?\bsrc\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $html, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as $hit) {
                $sources[] = self::source(html_entity_decode($hit[2] !== '' ? $hit[2] : ($hit[3] !== '' ? $hit[3] : ($hit[4] ?? '')), ENT_QUOTES | ENT_HTML5));
            }
        }
        // CSS backgrounds can carry the screenshot too
        if (preg_match_all('/url\(\s*[\'"]?(data:[^\'")]+|https?:[^\'")\s]+)/i', $html, $css) > 0) {
            foreach ($css[1] as $src) {
                $sources[] = self::source($src) + ['in' => 'css'];
            }
        }

        $short = preg_replace_callback(
            '/data:([a-z0-9.+\/-]+)?(;base64)?,[A-Za-z0-9+\/=%\s]+/i',
            static fn(array $d): string => 'data:' . ($d[1] ?? '') . ($d[2] ?? '') . ',[' . strlen($d[0]) . ' bytes]',
            $html
        ) ?? $html;
        $text = preg_replace('/<(script|style)\b.*?<\/\1>/is', ' ', $short) ?? $short;
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5)) ?? '');

        $parsed = self::parse($html);

        return [
            'empty'         => self::isEmpty($text),
            // what the restore-test import reads from this report (0.6.0-rc7)
            'parsed'        => ['summary' => $parsed['summary'], 'objects' => $parsed['objects'], 'screenshots' => count($parsed['screenshots'])],
            'bytes'         => strlen($html),
            'images'        => count($sources),
            'image_sources' => $sources,
            'text_excerpt'  => mb_substr($text, 0, self::EXCERPT),
            'html_excerpt'  => mb_substr($short, 0, 2 * self::EXCERPT),
        ];
    }

    /** Labels of the run summary, above "Verification List" (VM report 2026-12-10). */
    public const SUMMARY_LABELS = ['report generation time', 'generation time', 'job status', 'total objects', 'successful count',
        'failed count', 'start time', 'end time', 'running time'];

    /** Labels of one verified object; "Verification Object" starts the next object. */
    public const OBJECT_LABELS = ['verification object', 'job name', 'job type', 'status', 'integrity check', 'virus scan',
        'time point', 'screenshot', 'total number of files', 'start time', 'network verification', 'number of scanned files',
        'end time', 'heartbeat test', 'number of infected files', 'error', 'reason'];

    /** Largest embedded screenshot kept (bytes). */
    public const IMAGE_MAX = 8 * 1024 * 1024;

    /**
     * The report read as data: the run summary, each verified object with its fields, and the
     * embedded screenshots (decoded, JPEG/PNG only; linked images are never fetched). Labels
     * outside the known lists are ignored, never guessed.
     *
     * @return array{empty: bool, summary: array<string,string>, objects: list<array{name: string, fields: array<string,string>}>, screenshots: list<array{type: string, data: string}>}
     */
    public static function parse(string $html): array
    {
        $lines   = self::lines($html);
        $summary = [];
        $objects = [];
        $section = 'summary';
        $count   = count($lines);
        for ($i = 0; $i < $count; $i++) {
            $line = $lines[$i];
            $low  = mb_strtolower($line);
            if ($low === 'verification list') {
                $section = 'objects';
                continue;
            }
            if ($low === 'verification screenshots') {
                break;
            }
            if (preg_match('/^([A-Za-z][A-Za-z ]*?)\s*[:：]\s*(.*)$/u', $line, $m) !== 1) {
                continue;
            }
            $label = mb_strtolower(trim($m[1]));
            $known = $section === 'summary' ? self::SUMMARY_LABELS : self::OBJECT_LABELS;
            if (!in_array($label, $known, true)) {
                continue;
            }
            $value = trim($m[2]);
            if ($value === '' && $i + 1 < $count && preg_match('/^[A-Za-z][A-Za-z ]*\s*[:：]/u', $lines[$i + 1]) !== 1
                && !in_array(mb_strtolower($lines[$i + 1]), ['verification list', 'verification screenshots'], true)) {
                $value = trim($lines[++$i]);
            }
            $title = ucwords($label);
            if ($section === 'summary') {
                $summary[$title] ??= $value;
            } elseif ($label === 'verification object') {
                $objects[] = ['name' => $value, 'fields' => []];
            } elseif ($objects !== []) {
                $objects[count($objects) - 1]['fields'][$title] ??= $value;
            }
        }

        return [
            'empty'       => self::isEmpty(implode(' ', $lines)),
            'summary'     => $summary,
            'objects'     => array_values(array_filter($objects, static fn(array $o): bool => $o['name'] !== '')),
            'screenshots' => self::screenshots($html),
        ];
    }

    /**
     * The report text one element per line: style and script dropped, every tag a break.
     *
     * @return list<string>
     */
    public static function lines(string $html): array
    {
        $html = preg_replace('/<(script|style|head)\b.*?<\/\1>/is', ' ', $html) ?? $html;
        $html = preg_replace('/data:[a-z0-9.+\/-]*(;base64)?,[A-Za-z0-9+\/=%\s]+/i', '', $html) ?? $html;
        $text = preg_replace('/<[^>]*>/', "\n", $html) ?? $html;
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $out  = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $line) ?? '');
            if ($line !== '') {
                $out[] = $line;
            }
        }
        return $out;
    }

    /** @return list<array{type: string, data: string}> embedded JPEG/PNG images, decoded and checked */
    public static function screenshots(string $html): array
    {
        $out = [];
        if (preg_match_all('/data:(image\/(?:jpeg|jpg|png));base64,([A-Za-z0-9+\/=\s]+)/i', $html, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as $hit) {
                $data = base64_decode(preg_replace('/\s+/', '', $hit[2]) ?? '', true);
                if ($data === false || $data === '' || strlen($data) > self::IMAGE_MAX) {
                    continue;
                }
                $isJpeg = str_starts_with($data, "\xFF\xD8\xFF");
                $isPng  = str_starts_with($data, "\x89PNG\r\n\x1A\n");
                if ($isJpeg || $isPng) {
                    $out[] = ['type' => $isJpeg ? 'image/jpeg' : 'image/png', 'data' => $data];
                }
            }
        }
        return $out;
    }

    /**
     * True for the blank template Vinchin answers to an id it does not know: no objects and no
     * run time ("Total Objects: 0", "Time: -- [Unknown]").
     */
    public static function isEmpty(string $text): bool
    {
        return preg_match('/Total\s+Objects\s*:?\s*0(?!\d)/i', $text) === 1
            || preg_match('/\[\s*Unknown\s*\]/i', $text) === 1;
    }

    /** @return array<string, mixed> kind data (type, size) or url (scheme, host, path; no query) */
    private static function source(string $src): array
    {
        $src = trim($src);
        if (preg_match('/^data:([a-z0-9.+\/-]+)?(;base64)?,/i', $src, $d) === 1) {
            $payload = substr($src, strlen($d[0]));
            $clean   = preg_replace('/\s+/', '', $payload) ?? '';
            $bytes   = isset($d[2]) && $d[2] !== '' ? intdiv(strlen($clean), 4) * 3 - substr_count(substr($clean, -2), '=') : strlen($payload);
            return ['kind' => 'data', 'type' => strtolower($d[1] ?? ''), 'bytes' => $bytes];
        }
        $p = parse_url($src);
        if (is_array($p) && isset($p['host'])) {
            return ['kind' => 'url', 'scheme' => $p['scheme'] ?? '', 'host' => $p['host'], 'path' => $p['path'] ?? ''];
        }
        return ['kind' => 'relative', 'path' => (string) ($p['path'] ?? $src)];
    }
}
