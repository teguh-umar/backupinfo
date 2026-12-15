<?php

/**
 * Per-Computer RPO override posted from the asset tab's Backup section (0.6.0-rc6): blank = from
 * the job schedule, 0 = not monitored, else hours. CSRF: checked by the GLPI 11 kernel for every
 * POST (plugin is csrf_compliant).
 */

use GlpiPlugin\Backupinfo\RightDefinition;
use GlpiPlugin\Backupinfo\Rpo;

include('../../../inc/includes.php');
Session::checkRight(RightDefinition::CONFIG, UPDATE);

if (isset($_POST['set_rpo'])) {
    $computerId = (int) ($_POST['computers_id'] ?? 0);
    $computer   = new Computer();
    if ($computerId <= 0 || !$computer->can($computerId, READ)) {
        Html::displayRightError();
    }
    $parsed = Rpo::parseOverride((string) ($_POST['rpo_hours'] ?? ''));
    if ($parsed['ok']) {
        Rpo::set($computerId, $parsed['hours']);
    } else {
        Session::addMessageAfterRedirect(htmlescape(sprintf(__('The RPO must be blank or 0 to %d hours; it was not changed.', 'backupinfo'), Rpo::OVERRIDE_MAX)), false, ERROR);
    }
}
Html::back();
