<?php

namespace GlpiPlugin\Backupinfo;

use CommonDBTM;
use Dropdown;
use Html;
use Log;
use MassiveAction;
use Session;

/**
 * The backup data people set on a Computer, held by Backup Info itself from 0.7.0: "Wajib
 * Backup" (a row in glpi_plugin_backupinfo_policies) and notes (glpi_plugin_backupinfo_notes).
 * Every change is written to the Computer's History (audit evidence). Callers check rights.
 * Extends CommonDBTM only to be a massive-action processor; it is never instantiated.
 */
class ComputerBackup extends CommonDBTM
{
    public const NOTES_TABLE    = 'glpi_plugin_backupinfo_notes';
    public const POLICY_TABLE   = 'glpi_plugin_backupinfo_policies';
    public const NOTES_MAX      = 10000;
    public const ACTION         = 'set_mandatory';

    /** True while Backup Info holds "Wajib Backup" itself (not the old Fields value). */
    public static function ownsPolicy(): bool
    {
        return Policy::fromConfig()->mode() === Policy::MODE_MANUAL;
    }

    /** Sets "Wajib Backup"; true when it changed. */
    public static function setMandatory(int $id, bool $mandatory): bool
    {
        global $DB;

        $where = ['itemtype' => Policy::ITEMTYPE, 'items_id' => $id];
        $was   = count($DB->request(['SELECT' => ['id'], 'FROM' => self::POLICY_TABLE, 'WHERE' => $where])) > 0;
        if ($id <= 0 || $was === $mandatory) {
            return false;
        }
        if ($mandatory) {
            $DB->insert(self::POLICY_TABLE, $where);
        } else {
            $DB->delete(self::POLICY_TABLE, $where);
        }
        self::history($id, sprintf(
            __('Backup Info: "Wajib Backup" changed from %1$s to %2$s', 'backupinfo'),
            $was ? __('Yes') : __('No'),
            $mandatory ? __('Yes') : __('No')
        ));
        return true;
    }

    public static function notes(int $id): string
    {
        global $DB;

        foreach ($DB->request(['SELECT' => ['notes'], 'FROM' => self::NOTES_TABLE, 'WHERE' => ['itemtype' => Policy::ITEMTYPE, 'items_id' => $id]]) as $row) {
            return (string) $row['notes'];
        }
        return '';
    }

    /** Stores the notes (blank removes them); true when they changed. */
    public static function setNotes(int $id, string $notes): bool
    {
        global $DB;

        $notes = self::cleanNotes($notes);
        $old   = self::notes($id);
        if ($id <= 0 || $notes === $old) {
            return false;
        }
        $where = ['itemtype' => Policy::ITEMTYPE, 'items_id' => $id];
        $DB->delete(self::NOTES_TABLE, $where);
        if ($notes !== '') {
            $DB->insert(self::NOTES_TABLE, $where + [
                'notes'    => $notes,
                'users_id' => (int) Session::getLoginUserID(),
                'date_mod' => date('Y-m-d H:i:s'),
            ]);
        }
        self::history($id, $notes === ''
            ? __('Backup Info: backup notes removed', 'backupinfo')
            : __('Backup Info: backup notes changed', 'backupinfo'));
        return true;
    }

    /**
     * Pure: plain text from what a form or a Fields rich-text value holds. Line breaks of HTML
     * blocks are kept; formatting and images are dropped.
     */
    public static function cleanNotes(string $text): string
    {
        if (preg_match('/<[a-z!\/][^>]*>/i', $text) === 1) {
            $text = (string) preg_replace('/<\s*(br|\/p|\/div|\/li|\/tr|\/h[1-6])[^>]*>/i', "\n", $text);
            $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $text = str_replace(["\r\n", "\r", "\u{00A0}"], ["\n", "\n", ' '], $text);
        $text = trim((string) preg_replace("/\n{3,}/", "\n\n", $text));
        if (preg_match('/^.{0,' . self::NOTES_MAX . '}/su', $text, $m) === 1) {
            return rtrim($m[0]);
        }
        return substr($text, 0, self::NOTES_MAX);
    }

    private static function history(int $id, string $message): void
    {
        Log::history($id, Policy::ITEMTYPE, [0, '', $message], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
    }

    public static function showMassiveActionsSubForm(MassiveAction $ma)
    {
        if ($ma->getAction() !== self::ACTION) {
            return false;
        }
        echo '<span class="me-2">' . __s('Wajib Backup', 'backupinfo') . '</span>';
        Dropdown::showYesNo('backupinfo_mandatory', 1);
        echo ' ' . Html::submit(_x('button', 'Post'), ['name' => 'massiveaction', 'class' => 'btn btn-primary']);
        return true;
    }

    public static function processMassiveActionsForOneItemtype(MassiveAction $ma, CommonDBTM $item, array $ids)
    {
        if ($ma->getAction() !== self::ACTION || $item->getType() !== Policy::ITEMTYPE) {
            return;
        }
        $value = !empty($ma->getInput()['backupinfo_mandatory']);
        foreach ($ids as $id) {
            if (!self::ownsPolicy() || !$item->can((int) $id, UPDATE)) {
                $ma->itemDone($item->getType(), $id, MassiveAction::ACTION_NORIGHT);
                continue;
            }
            self::setMandatory((int) $id, $value);
            $ma->itemDone($item->getType(), $id, MassiveAction::ACTION_OK);
        }
    }
}
