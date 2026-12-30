<?php

namespace GlpiPlugin\Backupinfo;

use Config;
use GlpiPlugin\Backupinfo\Fields\FieldsBridge;

/**
 * One-time move of "Wajib Backup" and Notes from the Fields plugin into Backup Info (0.7.0).
 * Reads Fields, never writes or deletes there. After a successful run Backup Info holds the
 * data (policy mode "manual") and a second run is refused, so a later "No" set in Backup Info
 * cannot be turned back into "Yes" by the old Fields value.
 */
final class FieldsImport
{
    public const DONE_KEY = 'fields_imported';

    /**
     * Pure: what the import would do, for the Computers the user can see.
     *
     * @param list<int>          $visible     Computer ids in the user's entities
     * @param list<int>          $fieldsYes   "Wajib Backup" = Yes in Fields
     * @param list<int>          $listed      ids already on the plugin's list
     * @param array<int, string> $fieldsNotes Fields notes (raw) by Computer id
     * @param array<int, true>   $hasNotes    Computers that already have a note in the plugin
     * @return array{add: list<int>, keep: list<int>, remove: list<int>, notes: array<int, string>, notes_skipped: int}
     */
    public static function plan(array $visible, array $fieldsYes, array $listed, array $fieldsNotes, array $hasNotes): array
    {
        $visible = array_flip($visible);
        $yes     = array_values(array_filter($fieldsYes, static fn(int $id): bool => isset($visible[$id])));
        $listed  = array_values(array_filter($listed, static fn(int $id): bool => isset($visible[$id])));

        $notes   = [];
        $skipped = 0;
        foreach ($fieldsNotes as $id => $raw) {
            $text = ComputerBackup::cleanNotes((string) $raw);
            if (!isset($visible[$id]) || $text === '') {
                continue;
            }
            if (isset($hasNotes[$id])) {
                $skipped++;
                continue;
            }
            $notes[$id] = $text;
        }

        return [
            'add'           => array_values(array_diff($yes, $listed)),
            'keep'          => array_values(array_intersect($yes, $listed)),
            'remove'        => array_values(array_diff($listed, $yes)),
            'notes'         => $notes,
            'notes_skipped' => $skipped,
        ];
    }

    /**
     * Dry run or import. 'errors' not empty means nothing was (or would be) done.
     *
     * @return array{errors: list<string>, warnings: list<string>, plan: ?array}
     */
    public static function run(bool $dry): array
    {
        global $DB;

        $done = (string) (Config::getConfigurationValues('plugin:backupinfo', [self::DONE_KEY])[self::DONE_KEY] ?? '');
        if ($done !== '') {
            return ['errors' => [sprintf(__('Already imported on %s.', 'backupinfo'), $done)], 'warnings' => [], 'plan' => null];
        }

        $bridge = FieldsBridge::fromConfig();
        $errors = $bridge->mandatoryProblems();
        if ($errors !== []) {
            return ['errors' => $errors, 'warnings' => [], 'plan' => null];
        }
        $yes = $bridge->mandatoryIds();
        if ($yes === []) {
            return ['errors' => [__('No computer has "Wajib Backup" = Yes in Fields; nothing was imported. Check the Fields mapping.', 'backupinfo')], 'warnings' => [], 'plan' => null];
        }

        $visible = [];
        foreach ($DB->request([
            'SELECT' => ['id'],
            'FROM'   => 'glpi_computers',
            'WHERE'  => ['is_template' => 0] + getEntitiesRestrictCriteria('glpi_computers'),
        ]) as $row) {
            $visible[] = (int) $row['id'];
        }
        $listed = [];
        foreach ($DB->request(['SELECT' => ['items_id'], 'FROM' => ComputerBackup::POLICY_TABLE, 'WHERE' => ['itemtype' => Policy::ITEMTYPE]]) as $row) {
            $listed[] = (int) $row['items_id'];
        }
        $hasNotes = [];
        foreach ($DB->request(['SELECT' => ['items_id'], 'FROM' => ComputerBackup::NOTES_TABLE, 'WHERE' => ['itemtype' => Policy::ITEMTYPE]]) as $row) {
            $hasNotes[(int) $row['items_id']] = true;
        }

        [$fieldsNotes, $notesProblem] = $bridge->notes($visible);
        $plan     = self::plan($visible, $yes, $listed, $fieldsNotes, $hasNotes);
        $warnings = $notesProblem === null ? [] : [$notesProblem];

        if (!$dry) {
            foreach ($plan['add'] as $id) {
                ComputerBackup::setMandatory($id, true);
            }
            foreach ($plan['remove'] as $id) {
                ComputerBackup::setMandatory($id, false);
            }
            foreach ($plan['notes'] as $id => $text) {
                ComputerBackup::setNotes($id, $text);
            }
            Config::setConfigurationValues('plugin:backupinfo', [
                'policy_mode'  => Policy::MODE_MANUAL,
                self::DONE_KEY => date('Y-m-d H:i:s'),
            ]);
        }

        return ['errors' => [], 'warnings' => $warnings, 'plan' => $plan];
    }
}
