<?php

/**
 * Backup Info - backup systems overview and audit evidence for GLPI 11 (GLPI plugin suite)
 *
 * @author  ICT
 * @license GPL-3.0-or-later
 */

define('PLUGIN_BACKUPINFO_VERSION', '0.7.0-rc2');
define('PLUGIN_BACKUPINFO_MIN_GLPI', '11.0.0');
define('PLUGIN_BACKUPINFO_MAX_GLPI', '11.99.99');


function plugin_version_backupinfo()
{
    return [
        'name'         => 'Backup Info',
        'version'      => PLUGIN_BACKUPINFO_VERSION,
        'author'       => 'Teguh DHAMAR',
        'license'      => 'GPL-3.0-or-later',
        'homepage'     => '',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_BACKUPINFO_MIN_GLPI,
                'max' => PLUGIN_BACKUPINFO_MAX_GLPI,
            ],
        ],
    ];
}

function plugin_backupinfo_check_prerequisites()
{
    return true;
}

function plugin_backupinfo_check_config()
{
    return true;
}

function plugin_init_backupinfo()
{
    global $PLUGIN_HOOKS;

    // GLPI 11 CSRF compliant
    $PLUGIN_HOOKS['csrf_compliant']['backupinfo'] = true;
    // "Set Wajib Backup" on many computers: plugin_backupinfo_MassiveActions() in hook.php
    $PLUGIN_HOOKS['use_massive_action']['backupinfo'] = 1;

    // Secured fields for API credentials
    $PLUGIN_HOOKS['secured_fields']['backupinfo'] = [
        'glpi_plugin_backupinfo_connections.api_key',
        'glpi_plugin_backupinfo_connections.password',
    ];

    \Plugin::registerClass(\GlpiPlugin\Backupinfo\Profile::class, ['addtabon' => ['Profile']]);
    // Restore tests carry their evidence as Documents (Documents tab on the record)
    \Plugin::registerClass(\GlpiPlugin\Backupinfo\RestoreTest::class, ['document_types' => true]);
    // ... and those Documents get the heading "Backup Info" when they have none (0.7.0)
    $PLUGIN_HOOKS['item_add']['backupinfo'] = [
        'Document_Item' => [\GlpiPlugin\Backupinfo\DocumentHeading::class, 'onLinkAdded'],
    ];

    // Shared suite classes (ConfigTab, Menu, AssetTab): from suite r8 the shared loader picks the
    // newest copy among the ACTIVE suite plugins, whichever GLPI loads first, and falls back to this
    // plugin's own copy on any problem (suite docs/pgnsuite-r8-loader-design.md).
    require_once __DIR__ . '/lib/berkahsuite/load.php';

    // Shared suite sidebar menu (ICT Tools)
    \GlpiPlugin\Berkahsuite\load('Menu', __DIR__);
    \GlpiPlugin\Berkahsuite\Menu::register('backupinfo');
    $PLUGIN_HOOKS[\GlpiPlugin\Berkahsuite\Menu::HOOK]['backupinfo'] = \GlpiPlugin\Backupinfo\Menu::class . '::entry';

    // Shared config tab in Setup > General
    \GlpiPlugin\Berkahsuite\load('ConfigTab', __DIR__);
    \GlpiPlugin\Berkahsuite\ConfigTab::register();
    $PLUGIN_HOOKS[\GlpiPlugin\Berkahsuite\ConfigTab::HOOK]['backupinfo'] = \GlpiPlugin\Backupinfo\SuiteConfig::class . '::section';
    // Wrench in Setup > Plugins opens the shared settings page on this section (user, 2026-11-03)
    $PLUGIN_HOOKS['config_page']['backupinfo'] = 'front/berkahsuite.settings.php?section=backupinfo';

    // "Backup" section of the shared ICT Tools asset tab, on Computer only (hub §5).
    // Search options on Computer: plugin_backupinfo_getAddSearchOptionsNew() in hook.php.
    \GlpiPlugin\Berkahsuite\load('AssetTab', __DIR__);
    \GlpiPlugin\Berkahsuite\AssetTab::register(['Computer']);
    $PLUGIN_HOOKS[\GlpiPlugin\Berkahsuite\AssetTab::HOOK]['backupinfo'] = \GlpiPlugin\Backupinfo\AssetTab::class . '::sections';
}
