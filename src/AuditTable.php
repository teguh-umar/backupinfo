<?php

namespace GlpiPlugin\Backupinfo;

/**
 * One audit section as GLPI 11's own table (templates/components/datatable.html.twig): column filters,
 * sort and pages, all applied here on the full row set, so a filter also finds rows beyond the first
 * page. Only the screen is filtered: every export keeps all rows and columns (user, 2026-11-06). Pure.
 */
final class AuditTable
{
    /** A column with at most this many distinct values is filtered by a multiple choice, else by text. */
    public const MAX_CHOICES = 15;

    private const MAX_TEXT = 100;

    /** filters[q]: the search box, one text matched anywhere in any cell of a row (0.6.0). */
    public const SEARCH = 'q';

    /** @param list<string> $columns @return array<string, string> c0, c1, ... => label */
    public static function keys(array $columns): array
    {
        $out = [];
        foreach (array_values($columns) as $i => $label) {
            $out['c' . $i] = (string) $label;
        }
        return $out;
    }

    /**
     * Columns filtered by a choice list: few distinct short values (statuses, Computers, jobs), and
     * not one value per row (run ids, times).
     *
     * @param list<list<scalar|null>> $rows
     * @return array<string, array<string, string>> column key => value => value
     */
    public static function choices(array $columns, array $rows): array
    {
        $out = [];
        foreach (array_keys(array_values($columns)) as $i) {
            $values = [];
            foreach ($rows as $row) {
                $v = trim((string) ($row[$i] ?? ''));
                if ($v === '' || mb_strlen($v) > 60) {
                    continue;
                }
                $values[$v] = $v;
                if (count($values) > self::MAX_CHOICES) {
                    break;
                }
            }
            if ($values !== [] && count($values) <= self::MAX_CHOICES && count($values) < count($rows)) {
                uksort($values, 'strnatcasecmp');
                $out['c' . $i] = $values;
            }
        }
        return $out;
    }

    /**
     * The filters a request may carry: known columns only, text trimmed and cut, choice lists as
     * lists of strings. 'active' (the filter row is open) is kept.
     *
     * @param array<string, string> $keys
     * @param array<string, array<string, string>> $choices
     * @return array<string, string|list<string>>
     */
    public static function cleanFilters(mixed $raw, array $keys, array $choices): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        if (!empty($raw['active'])) {
            $out['active'] = '1';
        }
        foreach ($keys as $key => $label) {
            $value = $raw[$key] ?? null;
            if (isset($choices[$key])) {
                $list = array_values(array_unique(array_filter(
                    array_map(static fn($v): string => is_scalar($v) ? mb_substr(trim((string) $v), 0, self::MAX_TEXT) : '', (array) $value),
                    static fn(string $v): bool => $v !== ''
                )));
                if ($list !== []) {
                    $out[$key] = $list;
                }
            } elseif (is_scalar($value) && ($text = mb_substr(trim((string) $value), 0, self::MAX_TEXT)) !== '') {
                $out[$key] = $text;
            }
        }
        $q = $raw[self::SEARCH] ?? null;
        if (is_scalar($q) && ($text = mb_substr(trim((string) $q), 0, self::MAX_TEXT)) !== '') {
            $out[self::SEARCH] = $text;
        }
        return $out;
    }

    /**
     * Rows matching every filter: a choice list matches the exact value, a text matches anywhere
     * in the cell, case-insensitive; the search box (filters[q]) anywhere in any cell.
     *
     * @param list<list<scalar|null>> $rows
     * @param array<string, string|list<string>> $filters cleaned
     * @return list<list<scalar|null>>
     */
    public static function apply(array $rows, array $filters): array
    {
        $tests = [];
        foreach ($filters as $key => $value) {
            if ($key !== 'active' && preg_match('/^c(\d+)$/', (string) $key, $m) === 1) {
                $tests[(int) $m[1]] = $value;
            }
        }
        $q = is_string($filters[self::SEARCH] ?? null) ? $filters[self::SEARCH] : '';
        if ($tests === [] && $q === '') {
            return array_values($rows);
        }
        return array_values(array_filter($rows, static function (array $row) use ($tests, $q): bool {
            if ($q !== '' && array_filter($row, static fn($cell): bool => mb_stripos((string) $cell, $q) !== false) === []) {
                return false;
            }
            foreach ($tests as $i => $want) {
                $cell = trim((string) ($row[$i] ?? ''));
                if (is_array($want) ? !in_array($cell, $want, true) : mb_stripos($cell, $want) === false) {
                    return false;
                }
            }
            return true;
        }));
    }

    /**
     * Natural, case-insensitive sort on one column; ties keep their order. With $key, the cells are
     * compared by key($cell) instead (e.g. a size by its bytes, 0.5.2-rc1).
     *
     * @param list<list<scalar|null>> $rows
     * @param (callable(string): (int|float|string))|null $key
     * @return list<list<scalar|null>>
     */
    public static function sort(array $rows, int $column, bool $desc, ?callable $key = null): array
    {
        $indexed = [];
        foreach (array_values($rows) as $n => $row) {
            $indexed[] = [$n, $row];
        }
        usort($indexed, static function (array $a, array $b) use ($column, $desc, $key): int {
            $x = (string) ($a[1][$column] ?? '');
            $y = (string) ($b[1][$column] ?? '');
            $c = $key !== null ? $key($x) <=> $key($y) : strnatcasecmp($x, $y);
            return $c !== 0 ? ($desc ? -$c : $c) : $a[0] <=> $b[0];
        });
        return array_map(static fn(array $p): array => $p[1], $indexed);
    }

    /**
     * Context for components/datatable.html.twig from one section and the request (filters, sort,
     * order, start, glpilist_limit). The pager, sort links and filter row call reloadTab(), which the
     * audit page defines for its own sections.
     *
     * Filters and sort always read the plain cell values. $options may add:
     * - html: callable(list<scalar|null> $row): array<int, string>, already escaped HTML shown instead of
     *   the plain value for those column indexes (links, badges, forms);
     * - fixed: list<int> column indexes with no filter and no sort (e.g. an action column);
     * - sortKeys: array<int, callable(string)> column index => sort key (see sort()).
     *
     * @param array{columns: list<string>, rows: list<list<scalar|null>>} $section
     * @param array<string, mixed> $get
     * @param array{html?: callable, fixed?: list<int>} $options
     * @return array<string, mixed>
     */
    /**
     * The rows the table shows before paging: the request's filter row and sort applied. Shared
     * by view() and by exports that must match the screen (backup summary, final review fix).
     *
     * @param array{columns: list<string>, rows: list<list<scalar|null>>} $section
     * @param array<string, mixed> $get
     * @param list<int> $fixedCols columns with no filter and no sort
     * @param array<int, callable(string): (int|float|string)> $sortKeys column index => sort key
     * @return array{rows: list<list<scalar|null>>, filters: array<string, string|list<string>>, labels: array<string, string>, choices: array<string, array<string, string>>, sort: ?string, order: string}
     */
    public static function filtered(array $section, array $get, array $fixedCols = [], array $sortKeys = []): array
    {
        $fixed     = array_flip($fixedCols);
        $fixedKeys = array_flip(array_map(static fn(int $i): string => 'c' . $i, $fixedCols));
        $keys      = self::keys($section['columns']);
        $choices   = array_diff_key(self::choices($section['columns'], $section['rows']), $fixedKeys);
        $filters   = self::cleanFilters($get['filters'] ?? null, array_diff_key($keys, $fixedKeys), $choices);
        $rows      = self::apply($section['rows'], $filters);

        $sort  = is_string($get['sort'] ?? null) && isset($keys[$get['sort']]) && !isset($fixed[(int) substr($get['sort'], 1)]) ? $get['sort'] : null;
        $order = strtoupper((string) ($get['order'] ?? '')) === 'DESC' ? 'DESC' : 'ASC';
        if ($sort !== null) {
            $col  = (int) substr($sort, 1);
            $rows = self::sort($rows, $col, $order === 'DESC', $sortKeys[$col] ?? null);
        }
        return ['rows' => $rows, 'filters' => $filters, 'labels' => $keys, 'choices' => $choices, 'sort' => $sort, 'order' => $order];
    }

    public static function view(string $id, array $section, array $get, int $defaultLimit, array $options = []): array
    {
        $fixed = array_flip($options['fixed'] ?? []);
        $html  = $options['html'] ?? null;
        $f       = self::filtered($section, $get, $options['fixed'] ?? [], $options['sortKeys'] ?? []);
        $keys    = $f['labels'];
        $choices = $f['choices'];
        $filters = $f['filters'];
        $rows    = $f['rows'];
        $sort    = $f['sort'];
        $order   = $f['order'];

        $limit = (int) ($get['glpilist_limit'] ?? 0);
        $limit = $limit > 0 ? min($limit, 9999999) : max(1, $defaultLimit);
        $start = max(0, (int) ($get['start'] ?? 0));
        if ($start >= count($rows)) {
            $start = 0;
        }

        $entries  = [];
        $htmlCols = [];
        foreach (array_slice($rows, $start, $limit) as $row) {
            $shown = $html !== null ? $html($row) : [];
            $entry = [];
            foreach (array_keys($keys) as $i => $key) {
                if (array_key_exists($i, $shown)) {
                    $entry[$key]    = (string) $shown[$i];
                    $htmlCols[$key] = true;
                } else {
                    $entry[$key] = (string) ($row[$i] ?? '');
                }
            }
            $entries[] = $entry + ['_html' => array_keys($shown)];
        }
        // In a column shown as HTML, the cells without HTML are still plain text: escape them.
        foreach ($entries as $n => $entry) {
            foreach (array_keys($htmlCols) as $key) {
                if (!in_array((int) substr($key, 1), $entry['_html'], true)) {
                    $entries[$n][$key] = htmlspecialchars($entry[$key], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                }
            }
            unset($entries[$n]['_html']);
        }

        // A column shown as HTML keeps its choice filter through filter_formatter.
        $columns    = [];
        $formatters = array_map(static fn(): string => 'array', $choices);
        foreach ($keys as $key => $label) {
            $i = (int) substr($key, 1);
            if (isset($fixed[$i])) {
                $columns[$key] = ['label' => $label, 'no_filter' => true, 'nosort' => true];
            } elseif (isset($htmlCols[$key])) {
                $columns[$key] = ['label' => $label] + (isset($choices[$key]) ? ['filter_formatter' => 'array'] : []);
            } else {
                $columns[$key] = $label;
            }
            if (isset($htmlCols[$key])) {
                $formatters[$key] = 'raw_html';
            }
        }

        return [
            'datatable_id'      => $id,
            'is_tab'            => true,
            'columns'           => $columns,
            'formatters'        => $formatters,
            'columns_values'    => $choices,
            'entries'           => $entries,
            // The search box lives outside GLPI's table; its key is no column filter.
            'filters'           => array_diff_key($filters, [self::SEARCH => true]),
            'total_number'      => count($section['rows']),
            'filtered_number'   => count($rows),
            'start'             => $start,
            'limit'             => $limit,
            'sort'              => $sort,
            'order'             => $order,
            'additional_params' => '',
        ];
    }
}
