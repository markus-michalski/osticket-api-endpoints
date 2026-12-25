<?php

/**
 * Manages the plugin in the smoke test's osTicket through osTicket's own
 * plugin classes, the way the admin panel does.
 *
 * Run inside the osticket container as www-data:
 *   php include/plugins/api-endpoints/tests/Smoke/osticket/plugin.php <action> [value]
 *
 * Actions:
 *   install                  install and enable the plugin, create the API keys
 *   disable | enable         switch the plugin off or on
 *   uninstall                remove the plugin (its files and columns stay)
 *   installed-version        print the version the plugin stored
 *   set-installed-version V  store V as installed version, so the next
 *                            request runs the upgrade
 *   set-config KEY VALUE     store VALUE as setting KEY of the plugin
 *   merge PARENT CHILD       mark ticket number CHILD as merged into PARENT,
 *                            as osTicket stores it (without moving messages)
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

const PLUGIN_PATH = 'plugins/api-endpoints';
const STATE_FILE = '/var/smoke/state.json';

$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
chdir('/var/www/html');
require '/var/www/html/main.inc.php';
require_once INCLUDE_DIR . 'class.plugin.php';
require_once INCLUDE_DIR . 'class.api.php';
require_once INCLUDE_DIR . PLUGIN_PATH . '/lib/Enums/Permission.php';

use ApiEndpoints\Enums\Permission;

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

function installedPlugin(): Plugin
{
    $plugin = Plugin::objects()->filter(['install_path' => PLUGIN_PATH])->first();
    if (!$plugin) {
        fail('Plugin is not installed');
    }

    return $plugin;
}

/**
 * Create an API key for 127.0.0.1 with the given permission columns
 *
 * @param array<string, int> $permissions Column => 0|1
 */
function createApiKey(string $notes, array $permissions): string
{
    $errors = [];
    $id = API::add([
        'ipaddr' => '127.0.0.1',
        'isactive' => 1,
        'can_create_tickets' => $permissions[Permission::CreateTickets->value] ?? 0,
        'can_exec_cron' => 0,
        'notes' => $notes,
    ], $errors);
    if (!$id) {
        fail('API key not created: ' . json_encode($errors));
    }

    $set = [];
    foreach ($permissions as $column => $value) {
        $set[] = sprintf('`%s` = %d', $column, $value);
    }
    if (!db_query(sprintf('UPDATE %s SET %s WHERE id = %d', API_KEY_TABLE, implode(', ', $set), $id))) {
        fail('Permissions of the API key not saved; are the plugin columns missing?');
    }

    return (string)db_result(db_query(sprintf('SELECT apikey FROM %s WHERE id = %d', API_KEY_TABLE, $id)));
}

function installPlugin(): void
{
    $plugin = (new PluginManager())->install(PLUGIN_PATH);
    if (!$plugin) {
        fail('PluginManager::install() failed');
    }
    $plugin->isactive = 1;
    if (!$plugin->save(true)) {
        fail('Plugin not enabled');
    }

    if (is_file(STATE_FILE)) {
        return;
    }

    $all = array_fill_keys(Permission::columnNames(), 1);
    $none = array_fill_keys(Permission::columnNames(), 0);
    $state = [
        'keys' => [
            'all' => createApiKey('Smoke test: all permissions', $all),
            'none' => createApiKey('Smoke test: no permissions', $none),
        ],
    ];
    file_put_contents(STATE_FILE, json_encode($state, JSON_PRETTY_PRINT));
}

/**
 * @return iterable<PluginInstance>
 */
function instances(): iterable
{
    $instances = installedPlugin()->getInstances();
    if (!$instances->count()) {
        fail('Plugin has no instance');
    }

    return $instances;
}

$action = $argv[1] ?? '';
switch ($action) {
    case 'install':
        installPlugin();
        break;

    case 'disable':
    case 'enable':
        $plugin = installedPlugin();
        $plugin->isactive = $action === 'enable' ? 1 : 0;
        if (!$plugin->save(true)) {
            fail("Plugin not {$action}d");
        }
        break;

    case 'uninstall':
        $errors = [];
        if (!installedPlugin()->uninstall($errors)) {
            fail('Plugin not uninstalled: ' . json_encode($errors));
        }
        break;

    case 'installed-version':
        foreach (instances() as $instance) {
            echo $instance->getConfig()->get('installed_version'), "\n";
        }
        break;

    case 'set-installed-version':
        $version = $argv[2] ?? fail('Version missing');
        foreach (instances() as $instance) {
            $instance->getConfig()->set('installed_version', $version);
        }
        break;

    case 'set-config':
        $key = $argv[2] ?? fail('Setting missing');
        $value = $argv[3] ?? fail('Value missing');
        foreach (instances() as $instance) {
            $instance->getConfig()->set($key, $value);
        }
        break;

    case 'merge':
        require_once INCLUDE_DIR . 'class.ticket.php';
        $parent = Ticket::lookupByNumber($argv[2] ?? '') ?: fail('Parent ticket not found');
        $child = Ticket::lookupByNumber($argv[3] ?? '') ?: fail('Child ticket not found');
        $child->setPid($parent->getId());
        // 1: combined threads; saves the ticket
        $parent->setMergeType(1, true);
        $child->setMergeType(1);
        break;

    default:
        fail("Unknown action '{$action}'");
}
