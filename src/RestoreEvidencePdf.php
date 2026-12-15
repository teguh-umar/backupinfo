<?php

namespace GlpiPlugin\Backupinfo;

/**
 * The evidence PDF of one verification run (0.6.0-rc7): the run summary, each verified object's
 * checks, and the boot screenshots embedded in the source's report. Built from the parsed
 * report, not by rendering the source's HTML: its mail styling does not survive TCPDF, and its
 * linked images (logos on the vendor's web site) are never fetched.
 *
 * html() is pure; write() needs GLPI (GLPIPDF, TCPDF).
 */
final class RestoreEvidencePdf
{
    /**
     * @param array{title?: string, job_name?: string, run_id?: string, summary: array<string,string>, objects: list<array{name: string, fields: array<string,string>}>, screenshots: list<array{type: string, data: string}>} $report
     */
    public static function write(array $report, string $path): void
    {
        $title = (string) ($report['title'] ?? 'Verification report');
        $pdf   = new \GLPIPDF([], count($report['objects']), $title);
        $pdf->writeHTML(self::html($report, date('Y-m-d H:i:s')), true, false, true, false, '');

        foreach ($report['screenshots'] as $i => $shot) {
            $pdf->AddPage();
            $pdf->writeHTML('<h3>' . self::e(sprintf('Verification screenshot %d of %d', $i + 1, count($report['screenshots']))) . '</h3>', true, false, true, false, '');
            $y = $pdf->GetY() + 2;
            $pdf->Image('@' . $shot['data'], 10, $y, 190, 250 - $y, $shot['type'] === 'image/png' ? 'PNG' : 'JPG', '', '', true, 150, '', false, false, 0, true);
        }
        $pdf->Output($path, 'F');
    }

    /** The text pages as simple HTML for TCPDF; every value escaped. */
    public static function html(array $report, string $generated): string
    {
        $out = '<h2>' . self::e((string) ($report['title'] ?? 'Verification report')) . '</h2>';
        $out .= self::table([
            'Job'               => (string) ($report['job_name'] ?? ''),
            'Run'               => (string) ($report['run_id'] ?? ''),
        ] + $report['summary'] + ['PDF made by GLPI Backup Info' => $generated]);

        foreach ($report['objects'] as $object) {
            $out .= '<h3>' . self::e('Verified object: ' . $object['name']) . '</h3>';
            $out .= self::table($object['fields']);
        }
        if ($report['screenshots'] === []) {
            $out .= '<p><i>' . self::e('The report has no embedded screenshot.') . '</i></p>';
        }
        return $out;
    }

    /** @param array<string, string> $rows */
    private static function table(array $rows): string
    {
        $html = '<table border="1" cellpadding="3" cellspacing="0" width="100%">';
        foreach ($rows as $label => $value) {
            if (trim((string) $value) === '') {
                continue;
            }
            $html .= '<tr><td width="35%" bgcolor="#F5F8FA">' . self::e((string) $label) . '</td><td width="65%">' . self::e((string) $value) . '</td></tr>';
        }
        return $html . '</table><br/>';
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
