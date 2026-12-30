<?php

require __DIR__ . '/bootstrap.php';

require BI_ROOT . '/src/DocumentHeading.php';

use GlpiPlugin\Backupinfo\DocumentHeading;

$read = static fn (string $rel): string => (string) @file_get_contents(BI_ROOT . '/' . $rel);
$rt   = 'GlpiPlugin\\Backupinfo\\RestoreTest';

// --- which documents get the heading
check('heading: restore test document with no heading gets it', DocumentHeading::shouldSet($rt, 0, 7));
check('heading: a heading chosen by a person is kept', !DocumentHeading::shouldSet($rt, 3, 7));
check('heading: already the Backup Info heading, nothing to do', !DocumentHeading::shouldSet($rt, 7, 7));
check('heading: a document of another itemtype is left alone', !DocumentHeading::shouldSet('Computer', 0, 7));
check('heading: another plugin with a similar name is left alone', !DocumentHeading::shouldSet('GlpiPlugin\\BackupinfoExtra\\Thing', 0, 7));
check('heading: no heading made (deleted) -> off', !DocumentHeading::shouldSet($rt, 0, 0));
check('heading: name is "Backup Info"', DocumentHeading::NAME === 'Backup Info');

// --- wiring, read as text
$setup = $read('setup.php');
check('setup: item_add hook on Document_Item calls DocumentHeading::onLinkAdded',
    str_contains($setup, "\$PLUGIN_HOOKS['item_add']['backupinfo']")
    && str_contains($setup, "'Document_Item' => [\\GlpiPlugin\\Backupinfo\\DocumentHeading::class, 'onLinkAdded']"));
$install = $read('install/install.php');
check('install: heading ensured, backfill once behind a marker',
    str_contains($install, 'DocumentHeading::ensure()') && str_contains($install, 'DocumentHeading::backfill()')
    && str_contains($install, 'DocumentHeading::MARKER'));
$src = $read('src/DocumentHeading.php');
check('class: heading id kept in the plugin config', str_contains($src, "CONFIG_KEY = 'document_category_id'") && str_contains($src, 'SuiteConfig::CONTEXT'));
check('class: reuses a root heading of the same name before making one', str_contains($src, "'documentcategories_id' => 0") && str_contains($src, '(new DocumentCategory())->add('));
check('class: backfill only touches documents with no heading', str_contains($src, "'glpi_documents.documentcategories_id' => 0"));
check('class: changes Documents through Document::update (history kept), no raw UPDATE', str_contains($src, '$doc->update(') && !preg_match('/\bUPDATE\s+`?glpi_documents/i', $src));
$uninstall = $read('install/uninstall.php');
check('uninstall: the heading stays (documents keep it)', !str_contains($uninstall, 'documentcategories'));

done();
