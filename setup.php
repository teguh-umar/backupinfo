<?php

/**
 * Backup Info - backup systems overview and audit evidence for GLPI 11 (GLPI plugin suite)
 *
 * @author  ICT
 * @license GPL-3.0-or-later
 */

define('PLUGIN_BACKUPINFO_VERSION', '0.6.1');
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

    // Secured fields for API credentials
    $PLUGIN_HOOKS['secured_fields']['backupinfo'] = [
        'glpi_plugin_backupinfo_connections.api_key',
        'glpi_plugin_backupinfo_connections.password',
    ];

    \Plugin::registerClass(\GlpiPlugin\Backupinfo\Profile::class, ['addtabon' => ['Profile']]);
    // Restore tests carry their evidence as Documents (Documents tab on the record)
    \Plugin::registerClass(\GlpiPlugin\Backupinfo\RestoreTest::class, ['document_types' => true]);

    // Shared suite classes (ConfigTab, Menu, AssetTab): from suite r8 the shared loader picks the
    // newest copy among the ACTIVE suite plugins, whichever GLPI loads first, and falls back to this
    // plugin's own copy on any problem (suite docs/pgnsuite-r8-loader-design.md).
    require_once __DIR__ . '/lib/pgnsuite/load.php';

    // Shared suite sidebar menu (ICT Tools)
    \GlpiPlugin\Pgnsuite\load('Menu', __DIR__);
    \GlpiPlugin\Pgnsuite\Menu::register('backupinfo');
    $PLUGIN_HOOKS[\GlpiPlugin\Pgnsuite\Menu::HOOK]['backupinfo'] = \GlpiPlugin\Backupinfo\Menu::class . '::entry';

    // Shared config tab in Setup > General
    \GlpiPlugin\Pgnsuite\load('ConfigTab', __DIR__);
    \GlpiPlugin\Pgnsuite\ConfigTab::register();
    $PLUGIN_HOOKS[\GlpiPlugin\Pgnsuite\ConfigTab::HOOK]['backupinfo'] = \GlpiPlugin\Backupinfo\SuiteConfig::class . '::section';
    // Wrench in Setup > Plugins opens the shared settings page on this section (user, 2026-11-03)
    $PLUGIN_HOOKS['config_page']['backupinfo'] = 'front/pgnsuite.settings.php?section=backupinfo';

    // "Backup" section of the shared ICT Tools asset tab, on Computer only (hub §5).
    // Search options on Computer: plugin_backupinfo_getAddSearchOptionsNew() in hook.php.
    \GlpiPlugin\Pgnsuite\load('AssetTab', __DIR__);
    \GlpiPlugin\Pgnsuite\AssetTab::register(['Computer']);
    $PLUGIN_HOOKS[\GlpiPlugin\Pgnsuite\AssetTab::HOOK]['backupinfo'] = \GlpiPlugin\Backupinfo\AssetTab::class . '::sections';
}
