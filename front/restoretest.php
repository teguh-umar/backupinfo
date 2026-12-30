<?php

/**
 * Restore tests: the standard search list (entity-restricted by core), with documents per record.
 * The search box above it (0.6.0) is GLPI's own "Items seen" criterion (field view, contains):
 * one text matched in every column shown, the same as choosing it in the criteria.
 */

use GlpiPlugin\Backupinfo\RestoreTest;
use GlpiPlugin\Backupinfo\RightDefinition;

include('../../../inc/includes.php');
Session::checkRight(RightDefinition::RESTORETEST, READ);

Html::header(RestoreTest::getTypeName(Session::getPluralNumber()), '', \GlpiPlugin\Berkahsuite\Menu::SECTOR, 'backupinfo', 'restoretests');
\GlpiPlugin\Berkahsuite\Menu::renderSubNav('backupinfo', 'restoretests');

$criteria = $_GET['criteria'] ?? null;
$q = is_array($criteria) && count($criteria) === 1 && (($criteria[0]['field'] ?? '') === 'view') && is_scalar($criteria[0]['value'] ?? null)
    ? mb_substr(trim((string) $criteria[0]['value']), 0, 100) : '';
echo '<form method="get" action="' . htmlescape(RestoreTest::getSearchURL()) . '" class="d-flex justify-content-end mb-2" role="search">';
echo '<input type="hidden" name="criteria[0][link]" value="AND">';
echo '<input type="hidden" name="criteria[0][field]" value="view">';
echo '<input type="hidden" name="criteria[0][searchtype]" value="contains">';
echo '<div class="input-group input-group-sm" style="width: 20rem;">'
    . '<input type="search" class="form-control" name="criteria[0][value]" maxlength="100" value="' . htmlescape($q) . '"'
    . ' placeholder="' . __s('Search all columns', 'backupinfo') . '" aria-label="' . __s('Search', 'backupinfo') . '">'
    . '<button type="submit" class="btn btn-outline-secondary" title="' . __s('Search', 'backupinfo') . '"><i class="ti ti-search"></i></button>';
if ($q !== '') {
    echo '<a class="btn btn-outline-secondary" href="' . htmlescape(RestoreTest::getSearchURL() . '?reset=reset') . '" title="' . __s('Clear', 'backupinfo') . '"><i class="ti ti-x"></i></a>';
}
echo '</div></form>';

Search::show(RestoreTest::class);
Html::footer();
