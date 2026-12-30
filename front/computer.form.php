<?php

/**
 * "Wajib Backup" and backup notes posted from the asset tab's Backup section (0.7.0). Needs the
 * plugin's view right and update on that Computer. CSRF: checked by the GLPI 11 kernel for every
 * POST (plugin is csrf_compliant).
 */

use GlpiPlugin\Backupinfo\ComputerBackup;
use GlpiPlugin\Backupinfo\RightDefinition;

include('../../../inc/includes.php');
Session::checkRight(RightDefinition::VIEW, READ);

if (isset($_POST['set_backup'])) {
    $computerId = (int) ($_POST['computers_id'] ?? 0);
    $computer   = new Computer();
    if ($computerId <= 0 || !$computer->can($computerId, UPDATE)) {
        Html::displayRightError();
    }
    // In the old Fields mode "Wajib Backup" is set in Fields, not here.
    if (isset($_POST['backupinfo_mandatory']) && ComputerBackup::ownsPolicy()) {
        ComputerBackup::setMandatory($computerId, (int) $_POST['backupinfo_mandatory'] === 1);
    }
    if (isset($_POST['backupinfo_notes'])) {
        ComputerBackup::setNotes($computerId, (string) $_POST['backupinfo_notes']);
    }
}
Html::back();
