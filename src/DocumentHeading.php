<?php

namespace GlpiPlugin\Backupinfo;

use Config;
use Document;
use Document_Item;
use DocumentCategory;

/**
 * The document heading "Backup Info" (core DocumentCategory), so evidence linked to Backup Info
 * records is easy to find in Management > Documents (user, 2026-12-30).
 *
 * Install makes the heading once (or reuses a root heading of that name) and keeps its id in the
 * plugin config, so renaming it in Setup > Dropdowns keeps working. A Document linked to a Backup
 * Info record gets the heading only when it has none: a heading chosen by a person is never changed.
 * Deleting the heading turns this off; the next upgrade makes it again.
 */
final class DocumentHeading
{
    public const NAME       = 'Backup Info';
    public const CONFIG_KEY = 'document_category_id';
    public const MARKER     = 'document_heading_backfill';

    /** Itemtypes of this plugin are all under this namespace. */
    public const ITEMTYPE_PREFIX = 'GlpiPlugin\\Backupinfo\\';

    /** True when a Document linked to $itemtype, with heading $current, should get heading $heading. */
    public static function shouldSet(string $itemtype, int $current, int $heading): bool
    {
        return $heading > 0 && $current === 0 && str_starts_with($itemtype, self::ITEMTYPE_PREFIX);
    }

    /** The heading id, or 0 when it was never made or has been deleted. */
    public static function id(): int
    {
        $cfg = Config::getConfigurationValues(SuiteConfig::CONTEXT, [self::CONFIG_KEY]);
        $id  = (int) ($cfg[self::CONFIG_KEY] ?? 0);
        return $id > 0 && countElementsInTable(DocumentCategory::getTable(), ['id' => $id]) > 0 ? $id : 0;
    }

    /** Install / upgrade: the heading exists and its id is stored. Returns the id (0 on failure). */
    public static function ensure(): int
    {
        global $DB;

        $id = self::id();
        if ($id === 0) {
            foreach ($DB->request([
                'SELECT' => ['id'],
                'FROM'   => DocumentCategory::getTable(),
                'WHERE'  => ['name' => self::NAME, 'documentcategories_id' => 0],
                'LIMIT'  => 1,
            ]) as $row) {
                $id = (int) $row['id'];
            }
        }
        if ($id === 0) {
            $id = (int) (new DocumentCategory())->add([
                'name'                  => self::NAME,
                'documentcategories_id' => 0,
                'comment'               => 'Evidence linked to Backup Info records (restore tests). Given by Backup Info to documents with no heading.',
            ]);
        }
        if ($id > 0) {
            Config::setConfigurationValues(SuiteConfig::CONTEXT, [self::CONFIG_KEY => $id]);
        }
        return $id;
    }

    /** item_add hook on Document_Item: a new link to a Backup Info record. */
    public static function onLinkAdded(Document_Item $link): void
    {
        $heading = self::id();
        $itemtype = (string) ($link->fields['itemtype'] ?? '');
        if ($heading === 0 || !str_starts_with($itemtype, self::ITEMTYPE_PREFIX)) {
            return;
        }
        self::apply((int) ($link->fields['documents_id'] ?? 0), $itemtype, $heading);
    }

    /** One-shot at upgrade: documents already linked to Backup Info records. Returns how many got it. */
    public static function backfill(): int
    {
        global $DB;

        $heading = self::id();
        if ($heading === 0) {
            return 0;
        }
        $done = 0;
        foreach ($DB->request([
            'SELECT'     => ['glpi_documents.id', 'glpi_documents_items.itemtype'],
            'DISTINCT'   => true,
            'FROM'       => 'glpi_documents_items',
            'INNER JOIN' => [
                'glpi_documents' => ['ON' => ['glpi_documents_items' => 'documents_id', 'glpi_documents' => 'id']],
            ],
            'WHERE'      => [
                'glpi_documents_items.itemtype'        => ['LIKE', addslashes(self::ITEMTYPE_PREFIX) . '%'],
                'glpi_documents.documentcategories_id' => 0,
            ],
        ]) as $row) {
            $done += self::apply((int) $row['id'], (string) $row['itemtype'], $heading) ? 1 : 0;
        }
        return $done;
    }

    private static function apply(int $documentId, string $itemtype, int $heading): bool
    {
        $doc = new Document();
        if ($documentId <= 0 || !$doc->getFromDB($documentId)) {
            return false;
        }
        if (!self::shouldSet($itemtype, (int) $doc->fields['documentcategories_id'], $heading)) {
            return false;
        }
        return (bool) $doc->update(['id' => $documentId, 'documentcategories_id' => $heading]);
    }
}
