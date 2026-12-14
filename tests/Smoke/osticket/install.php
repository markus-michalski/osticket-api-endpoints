<?php

/**
 * Installs osTicket in the smoke test container, the way its web installer
 * does (setup/install.php calls the same Installer::install()).
 *
 * Run inside the osticket container as www-data:
 *   php include/plugins/api-endpoints/tests/Smoke/osticket/install.php
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = '/var/www/html/';

// The installer logs the client address of the request it runs in
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

chdir($root . 'setup');
require $root . 'setup/setup.inc.php';
require_once INC_DIR . 'class.installer.php';

$installer = new Installer($root . 'include/ost-config.php');
$installed = $installer->install([
    's' => 'install',
    'name' => 'Smoke Test Helpdesk',
    'helpdesk_url' => 'http://127.0.0.1/',
    'email' => 'support@example.com',
    'fname' => 'Smoke',
    'lname' => 'Admin',
    'admin_email' => 'admin@example.com',
    'username' => 'smokeadmin',
    'passwd' => 'Smoke-Test-Passw0rd!',
    'passwd2' => 'Smoke-Test-Passw0rd!',
    'prefix' => 'ost_',
    'dbhost' => (string)getenv('SMOKE_DB_HOST'),
    'dbname' => (string)getenv('SMOKE_DB_NAME'),
    'dbuser' => (string)getenv('SMOKE_DB_USER'),
    'dbpass' => (string)getenv('SMOKE_DB_PASSWORD'),
    'lang_id' => 'en_US',
    'timezone' => 'UTC',
]);

if (!$installed) {
    fwrite(STDERR, 'osTicket installation failed: ' . json_encode($installer->getErrors()) . "\n");
    exit(1);
}

echo "osTicket installed\n";
