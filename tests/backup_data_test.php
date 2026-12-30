<?php

// 0.7.0: "Wajib Backup" and notes held by Backup Info; the one-time import from Fields.

require __DIR__ . '/bootstrap.php';

// Stand-in for GLPI's base class: ComputerBackup extends it only as a massive-action processor.
class CommonDBTM
{
}

require BI_ROOT . '/src/ComputerBackup.php';
require BI_ROOT . '/src/FieldsImport.php';

use GlpiPlugin\Backupinfo\ComputerBackup;
use GlpiPlugin\Backupinfo\FieldsImport;

check('cleanNotes: rich text becomes plain text with line breaks',
    ComputerBackup::cleanNotes('<p>Weekly copy &amp; tape</p><p>Owner: <strong>ops</strong><br>end</p>') === "Weekly copy & tape\nOwner: ops\nend");
check('cleanNotes: plain text with < is kept', ComputerBackup::cleanNotes("  size < 2 TB\r\nok  ") === "size < 2 TB\nok");
check('cleanNotes: empty markup is empty', ComputerBackup::cleanNotes('<p>&nbsp;</p>') === '');
check('cleanNotes: capped', strlen(ComputerBackup::cleanNotes(str_repeat('a', ComputerBackup::NOTES_MAX + 50))) === ComputerBackup::NOTES_MAX);

$p = FieldsImport::plan(
    [1, 2, 3, 4],                                                  // visible
    [1, 2, 9],                                                     // Yes in Fields (9 not visible)
    [2, 3, 8],                                                     // already listed (8 not visible)
    [1 => '<p>note one</p>', 2 => 'note two', 4 => '<p></p>', 9 => 'hidden'],
    [2 => true]                                                    // already has a note
);
check('plan: adds Fields Yes not yet listed', $p['add'] === [1]);
check('plan: keeps the listed ones that are Yes', $p['keep'] === [2]);
check('plan: removes old list entries that are not Yes, visible ones only', $p['remove'] === [3]);
check('plan: imports notes, never over an existing one', $p['notes'] === [1 => 'note one'] && $p['notes_skipped'] === 1);

$read = static fn (string $f): string => (string) file_get_contents(BI_ROOT . '/' . $f);
$imp  = $read('src/FieldsImport.php');
check('import: refused a second time', str_contains($imp, "if (\$done !== '')"));
check('import: nothing Yes in Fields changes nothing', strpos($imp, 'if ($yes === [])') < strpos($imp, 'setMandatory($id, true)'));
check('import: a dry run writes nothing', strpos($imp, 'if (!$dry)') < strpos($imp, 'setMandatory($id, true)') && strpos($imp, 'if (!$dry)') < strpos($imp, 'setConfigurationValues'));
check('cron: Fields written only in the old mode', str_contains($read('src/Cron.php'), 'if (Policy::fromConfig()->mode() !== Policy::MODE_FIELD)'));
$form = $read('front/computer.form.php');
check('form: view right and update on the computer', str_contains($form, 'Session::checkRight(RightDefinition::VIEW, READ)') && str_contains($form, '$computer->can($computerId, UPDATE)'));
check('massive action: update checked per computer', str_contains($read('src/ComputerBackup.php'), "!\$item->can((int) \$id, UPDATE)"));
check('history: every change logged on the computer', substr_count($read('src/ComputerBackup.php'), 'self::history($id,') === 2);
check('install: notes table created, uninstall drops it', str_contains($read('install/install.php'), 'CREATE TABLE `glpi_plugin_backupinfo_notes`')
    && str_contains($read('install/uninstall.php'), "'glpi_plugin_backupinfo_notes'"));

done();
