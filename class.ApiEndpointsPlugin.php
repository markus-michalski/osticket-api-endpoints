<?php

// Only include osTicket classes if they exist (not in test environment)
if (defined('INCLUDE_DIR') && file_exists(INCLUDE_DIR . 'class.plugin.php')) {
    require_once INCLUDE_DIR . 'class.plugin.php';
}

if (file_exists(__DIR__ . '/config.php')) {
    require_once __DIR__ . '/config.php';
}

// Response helper, routes and handlers of the API endpoints
require_once __DIR__ . '/lib/ApiBootstrap.php';
require_once __DIR__ . '/lib/ApiEndpointHandlers.php';
require_once __DIR__ . '/lib/ApiEndpointRoutes.php';
require_once __DIR__ . '/lib/LegacyApiCleanup.php';

/**
 * API Endpoints Plugin for osTicket 1.18.x
 *
 * Extends osTicket API with additional endpoints and parameters:
 * - POST /tickets with format (markdown/html/text), departmentId, parentTicketNumber
 * - get, update, delete, search, statistics, statuses, attachment download
 *   and subtickets below /api/tickets (see ApiEndpointRoutes)
 *
 * Architecture:
 * - Every endpoint is a route of osTicket's api dispatcher, registered on
 *   the 'api' signal. The plugin writes nothing outside its own directory;
 *   it only removes the scripts and rewrite rules earlier versions put into
 *   osTicket's /api/ directory (see LegacyApiCleanup)
 * - ExtendedTicketApiController extends TicketApiController
 * - No core file modifications needed
 */
class ApiEndpointsPlugin extends Plugin {
    var $config_class = 'ApiEndpointsConfig';

    /**
     * Seconds to wait before a failed upgrade is tried again
     */
    const UPGRADE_RETRY_SECONDS = 300;

    // Static config cache for Signal callbacks
    // Signal callbacks get a new instance without proper config
    // So we cache config values statically during bootstrap
    static $cached_config = null;


    /**
     * Only one instance of this plugin makes sense
     */
    function isSingleton() {
        return true;
    }

    /**
     * Bootstrap plugin - called when osTicket initializes
     */
    function bootstrap() {
        // Get config from the REAL instance (has proper ID)
        $config = $this->getConfig();

        // Cache config values statically for Signal callbacks
        self::$cached_config = [
            'enabled' => $config->get('enabled'),
            'require_markdown_plugin' => $config->get('require_markdown_plugin'),
            'installed_version' => $config->get('installed_version')
        ];

        // Upgrade work when a new version was installed
        $this->checkVersion();

        // Only register API routes if plugin is enabled
        if (!self::$cached_config['enabled']) {
            return;
        }

        // Register API routes via Signal
        // This works for BOTH Standard API and Wildcard API
        Signal::connect('api', array($this, 'onApiRequest'));
    }


    /**
     * Inject Admin UI extensions (JavaScript for API Key form)
     *
     * Called during bootstrap() to inject JavaScript into API Key admin pages
     */
    function injectAdminUi() {
        global $ost;

        // Check if we're on the API Keys page
        if (!isset($_SERVER['SCRIPT_NAME']) ||
            !preg_match('#/scp/apikeys\.php#', $_SERVER['SCRIPT_NAME'])) {
            return;
        }

        // Check if $ost is available
        if (!$ost) {
            return;
        }

        // Get API key data if editing existing key
        $apiKeyId = isset($_REQUEST['id']) ? (int)$_REQUEST['id'] : 0;
        $canUpdateTickets = '0';

        if ($apiKeyId) {
            // Secure: Cast to integer to prevent SQL injection
            $sql = sprintf(
                'SELECT can_update_tickets FROM %s WHERE id = %d',
                API_KEY_TABLE,
                (int)$apiKeyId
            );
            $result = db_query($sql);
            if ($result && ($row = db_fetch_array($result))) {
                $canUpdateTickets = $row['can_update_tickets'] ?? '0';
            }
        }

        // Build JavaScript code
        $pluginUrl = $this->getPluginUrl();
        $jsCode = sprintf(
            '<script>
            console.log("API Endpoints Plugin: Injecting admin UI extension");
            console.log("Plugin URL: %s");
            console.log("Can Update Tickets Value: %s");
            // Pass current value to JavaScript via hidden input
            $(document).ready(function() {
                $("<input type=\"hidden\" name=\"can_update_tickets_value\" value=\"%s\">").appendTo("form");
            });
            </script>
            <script src="%sassets/admin-apikey-extension.js"></script>',
            $pluginUrl,
            $canUpdateTickets,
            $canUpdateTickets,
            $pluginUrl
        );

        // Inject into page header
        $ost->addExtraHeader($jsCode);
    }

    /**
     * Handle API Key form submission
     *
     * Saves can_update_tickets permission when API Key form is submitted
     */
    function handleApiKeyFormSubmission() {
        // Check if this is an API Key form submission
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' ||
            !isset($_SERVER['SCRIPT_NAME']) ||
            !preg_match('#/scp/apikeys\.php#', $_SERVER['SCRIPT_NAME'])) {
            return;
        }

        // Check if this is an add or update action
        if (!isset($_POST['do']) || !in_array($_POST['do'], ['add', 'update'])) {
            return;
        }

        // Get the can_update_tickets value from POST
        $canUpdateTickets = isset($_POST['can_update_tickets']) ? 1 : 0;

        // For add action, we need to wait until after the key is created
        // We'll use a shutdown function to update it
        if ($_POST['do'] === 'add') {
            $plugin = $this;
            register_shutdown_function(function() use ($canUpdateTickets, $plugin) {
                $plugin->updateLatestApiKeyPermission($canUpdateTickets);
            });
        }
        // For update action, we can update directly
        else if ($_POST['do'] === 'update' && isset($_POST['id'])) {
            $this->updateApiKeyPermission((int)$_POST['id'], $canUpdateTickets);
        }
    }

    /**
     * Update can_update_tickets permission for a specific API Key
     *
     * @param int $apiKeyId API Key ID
     * @param int $canUpdate Permission value (0 or 1)
     */
    function updateApiKeyPermission($apiKeyId, $canUpdate) {
        $sql = sprintf(
            'UPDATE %s SET can_update_tickets = %d WHERE id = %d',
            API_KEY_TABLE,
            $canUpdate ? 1 : 0,
            $apiKeyId
        );

        db_query($sql);
    }

    /**
     * Update can_update_tickets permission for the latest created API Key
     *
     * @param int $canUpdate Permission value (0 or 1)
     */
    function updateLatestApiKeyPermission($canUpdate) {
        // Get the latest API key ID
        $sql = sprintf(
            'SELECT id FROM %s ORDER BY id DESC LIMIT 1',
            API_KEY_TABLE
        );

        $result = db_query($sql);
        if ($result && ($row = db_fetch_array($result))) {
            $this->updateApiKeyPermission($row['id'], $canUpdate);
        }
    }


    /**
     * Get plugin URL for assets
     *
     * @return string Plugin URL
     */
    function getPluginUrl() {
        $pluginDir = basename(dirname(__FILE__));
        return ROOT_PATH . 'include/plugins/' . $pluginDir . '/';
    }

    /**
     * Signal handler for API requests
     *
     * osTicket's api/http.php sends the 'api' signal with its dispatcher
     * before it resolves the URL. The plugin's routes go in front of the
     * core routes, in the order ApiEndpointRoutes defines, so its ticket
     * creation replaces core's POST /tickets.{xml|json|email}.
     *
     * @param Dispatcher $dispatcher API route dispatcher
     */
    function onApiRequest($dispatcher) {
        // Check if plugin is enabled (from cached config)
        if (!self::$cached_config || !self::$cached_config['enabled']) {
            return;
        }

        require_once __DIR__ . '/controllers/ExtendedTicketApiController.php';

        $handlers = $this->createEndpointHandlers();
        $routes = array_merge(
            [url_post('^/tickets\.(?P<format>xml|json|email)$', [$this, 'handleTicketCreation'])],
            ApiEndpointRoutes::build($handlers)
        );

        // The dispatcher has no prepend(); insert the whole list at once to
        // keep its order
        array_splice($dispatcher->urls, 0, 0, $routes);

        // The 405 answers for the other URLs go behind every other route, so
        // a route of another plugin for the same URL with another method
        // is still reached
        foreach (ApiEndpointRoutes::buildFallbacks($handlers) as $route) {
            $dispatcher->urls[] = $route;
        }
    }

    /**
     * Handlers of the endpoint routes
     *
     * @return object
     */
    protected function createEndpointHandlers(): object {
        return new ApiEndpointHandlers();
    }

    /**
     * Whether the request body is form-encoded or multipart
     *
     * PHP parses such bodies into $_POST itself; they have no JSON or XML
     * body that osTicket's parser could read from php://input.
     *
     * @return bool
     */
    private static function isFormRequestBody(): bool {
        $contentType = strtolower(trim((string)($_SERVER['CONTENT_TYPE'] ?? '')));

        return str_starts_with($contentType, 'application/x-www-form-urlencoded')
            || str_starts_with($contentType, 'multipart/form-data');
    }

    /**
     * Handle ticket creation with extended parameters
     *
     * The API key is checked first, before any parameter is looked at: this
     * route replaces osTicket's own POST /tickets.json, and the create() call
     * below skips its key check because of it. An unauthenticated caller must
     * neither create a ticket nor learn which departments or ticket numbers
     * exist from the validation errors.
     *
     * @param string $format Response format (json|xml|email)
     * @return mixed API response
     */
    function handleTicketCreation($format) {
        // Create controller instance (pass null as we'll use $_POST directly)
        $controller = new ExtendedTicketApiController(null);

        // Authenticate before anything else; exerr() ends the request with 401
        if (!($key = $controller->requireApiKey()) || !$key->canCreateTickets()) {
            return $controller->exerr(401, __('API key not authorized'));
        }

        // Validate and process extended parameters BEFORE ticket creation
        try {
            // Parse the request body with osTicket's format-specific parser and
            // merge it into $_POST. This route replaces osTicket's own
            // ^/tickets\.(xml|json|email)$ route, so it must support the same
            // body formats (JSON and XML). getRequest() reads php://input
            // exactly once; create() below reads the merged $_POST instead of
            // parsing the body again.
            //
            // Not parsed here:
            // - 'email': its raw body is consumed by the core create() path
            //   (parent::create('email')), which must still read php://input.
            // - form-encoded and multipart bodies: PHP has already put them in
            //   $_POST, and php://input holds no JSON/XML to parse.
            //
            // Core validation is switched off at this point: the body still
            // contains the plugin's own keys, which core would log as unexpected
            // data, and core validation stores attachments, which must not
            // happen before the plugin's checks below have passed.
            $bodyParsed = false;
            if (strcasecmp($format, 'email') !== 0 && !self::isFormRequestBody()) {
                $data = $controller->getRequest($format, false);
                if (is_array($data)) {
                    $_POST = array_merge($_POST, $data);
                    $bodyParsed = true;
                }
            }

            // 1. Validate format parameter (if provided)
            if (isset($_POST['format'])) {
                $format_param = $controller->validateFormat($_POST['format']);

                // Check if Markdown plugin is required and active
                if ($format_param === 'markdown' &&
                    self::$cached_config['require_markdown_plugin']) {
                    if (!$controller->isMarkdownPluginActive()) {
                        throw new Exception(
                            'Markdown Support plugin is required but not active', 400
                        );
                    }
                }
            }

            // 2. Validate departmentId parameter (if provided)
            if (isset($_POST['departmentId'])) {
                $deptId = $controller->validateDepartmentId($_POST['departmentId']);
                // Map to 'deptId' for ExtendedTicketApiController::createTicket()
                $_POST['deptId'] = $deptId;
                unset($_POST['departmentId']);
            }

            // 3. Validate parentTicketNumber parameter (if provided)
            // The user provides the visible ticket NUMBER. We check the subticket
            // permission and validate the parent here so an invalid parent fails
            // fast, before the ticket is created. The NUMBER is left untouched in
            // $_POST: ExtendedTicketApiController::createTicket() resolves it to the
            // internal ticket ID once, after creation. Overwriting it with the
            // resolved ID used to force a second, number-only lookup that fell back
            // to an internal ticket ID (issue #19).
            if (isset($_POST['parentTicketNumber'])) {
                $controller->requireSubticketPermissionForParent($key);
                $controller->validateParentTicketId($_POST['parentTicketNumber']);
            }

            // 4. Run osTicket core's request validation on the core fields of a
            // parsed body, as core's own create() does: it checks the request
            // structure and cleans up and stores the attachments. The plugin's
            // own keys are left out, because core does not know them.
            if ($bodyParsed) {
                $coreData = array_diff_key(
                    $_POST,
                    array_flip(ExtendedTicketApiController::PLUGIN_REQUEST_KEYS)
                );
                $controller->validate($coreData, $format, false);
                $_POST = array_merge($_POST, $coreData);
            }

            // All validations passed - delegate to controller
            // Controller will handle parent-child relationship internally
            $ticketController = new ExtendedTicketApiController(null);

            // Skip API key validation in create() - we already validated it above
            $ticketController->setSkipApiKeyValidation(true);

            $result = $ticketController->create($format);
            return $result;

        } catch (Throwable $e) {
            [$code, $message] = ApiBootstrap::publicError($e);
            // Client errors of the validation step are answered with 400,
            // except a missing permission
            if ($code < 500 && $code !== 403) {
                $code = 400;
            }
            Http::response($code, $message, 'text/plain');
            return;
        }
    }

    /**
     * Run the upgrade work once per installed version
     *
     * The stored version only advances when the database columns are in
     * place. A failed upgrade is retried, but not on every request (every
     * osTicket request runs bootstrap(), staff panel and cron included): the
     * time of the failure is stored and the next attempt waits for
     * UPGRADE_RETRY_SECONDS.
     *
     * This runs from bootstrap(), with the instance config, and not from
     * osTicket's upgrade() hook: core's Plugin::__onload() advances the
     * plugin's stored version on the base Plugin model before the plugin
     * class is loaded, so upgrade() cannot tell an upgrade from a normal
     * request.
     */
    function checkVersion() {
        $current_version = $this->getPackagedVersion();
        if (!$current_version) {
            return;
        }

        $config = $this->getConfig();
        $installed_version = $config->get('installed_version');
        if ($installed_version && version_compare($installed_version, $current_version, '>=')) {
            return;
        }

        $failed_at = (int)$config->get('upgrade_failed_at');
        if ($failed_at && $this->now() - $failed_at < self::UPGRADE_RETRY_SECONDS) {
            return;
        }

        $errors = array();
        if ($this->performUpdate($errors)) {
            $config->set('installed_version', $current_version);
            if ($failed_at) {
                $config->set('upgrade_failed_at', '');
            }
        } else {
            $config->set('upgrade_failed_at', (string)$this->now());
            error_log('[API Endpoints] Upgrade to ' . $current_version . ' failed, retried in '
                . self::UPGRADE_RETRY_SECONDS . ' seconds: ' . implode('; ', $errors));
        }
    }

    /**
     * Current time (replaceable in tests)
     *
     * @return int
     */
    protected function now(): int {
        return time();
    }

    /**
     * Version of the installed plugin files
     *
     * osTicket has already read plugin.php for the plugin's info; it is
     * not read again here.
     *
     * @return string|null
     */
    protected function getPackagedVersion() {
        $info = (isset($this->info) && is_array($this->info)) ? $this->info : array();
        if (empty($info['version'])
                && class_exists('PluginManager')
                && method_exists('PluginManager', 'getInfoForPath')) {
            $info = PluginManager::getInfoForPath(__DIR__) ?: array();
        }

        return !empty($info['version']) ? (string)$info['version'] : null;
    }

    /**
     * Upgrade work: database columns and removal of old /api/ files
     *
     * Only the columns decide whether the upgrade succeeded. Files of older
     * versions that cannot be removed do no harm (left-over scripts answer
     * 404 with a pointer to the new URLs); they are logged for removal by
     * hand instead of being retried.
     *
     * @param array $errors Error messages (by reference)
     * @return bool True when the database columns are in place
     */
    function performUpdate(&$errors) {
        $columns = $this->extendApiKeyTable($errors);
        $this->removeLegacyApiFiles();

        return $columns;
    }

    /**
     * Remove the endpoint scripts and rewrite rules older versions wrote
     * into osTicket's /api/ directory
     *
     * What cannot be removed is logged, so an admin can remove it by hand.
     *
     * @return bool True when nothing of them is left
     */
    function removeLegacyApiFiles() {
        $errors = array();
        if ((new LegacyApiCleanup($this->legacyApiDir()))->run($errors)) {
            return true;
        }

        error_log('[API Endpoints] Remove by hand (not used any more): '
            . implode('; ', $errors));
        return false;
    }

    /**
     * osTicket's api directory
     *
     * @return string
     */
    protected function legacyApiDir(): string {
        return INCLUDE_DIR . '../api/';
    }

    /**
     * Called by osTicket when the plugin is installed
     *
     * osTicket does not call it again on a disable/enable toggle or when
     * the plugin files are replaced; checkVersion() covers upgrades.
     */
    function enable() {
        $errors = array();

        // Auto-create instance for singleton plugin
        if ($this->isSingleton() && $this->getNumInstances() === 0) {
            $vars = array(
                'name' => $this->getName(),
                'isactive' => 1,
                'notes' => 'Auto-created singleton instance'
            );

            if (!$this->addInstance($vars, $errors)) {
                return $errors;
            }
        }

        // Extend API Key table with new permissions
        $this->extendApiKeyTable($errors);

        // osTicket removes a deleted plugin from the database only; an older
        // version's files in /api/ may still be there
        $this->removeLegacyApiFiles();

        return empty($errors) ? true : $errors;
    }

    /**
     * Helper: Add column to API key table if it doesn't exist
     *
     * @param string $columnName Column name to add
     * @param string $columnDefinition Full column definition (e.g., "TINYINT(1) UNSIGNED NOT NULL DEFAULT 0")
     * @param string $afterColumn Column to add after (optional)
     * @param array $errors Error messages array (by reference)
     * @return bool True on success
     */
    private function addColumnIfNotExists($columnName, $columnDefinition, $afterColumn = null, &$errors = array()) {
        $table = API_KEY_TABLE;

        // Secure: Escape column name for LIKE query
        $escapedColumnName = db_real_escape($columnName);
        $sql = sprintf("SHOW COLUMNS FROM `%s` LIKE '%s'", $table, $escapedColumnName);
        $result = db_query($sql);

        if (!$result || db_num_rows($result) == 0) {
            // Column doesn't exist, add it
            $alterSql = sprintf("ALTER TABLE `%s` ADD COLUMN `%s` %s",
                $table,
                $columnName,  // Column name in backticks for safety
                $columnDefinition
            );

            if ($afterColumn) {
                $alterSql .= sprintf(" AFTER `%s`", $afterColumn);
            }

            if (!db_query($alterSql)) {
                $errors[] = sprintf('Failed to add %s column to API key table', $columnName);
                return false;
            }
        }

        return true;
    }

    /**
     * Extend API Key table with new permissions
     *
     * @param array $errors Error messages array (by reference)
     * @return bool True on success
     */
    function extendApiKeyTable(&$errors) {
        $success = true;

        // Define columns to add with their definitions and position
        $columns = array(
            array(
                'name' => 'can_update_tickets',
                'definition' => 'TINYINT(1) UNSIGNED NOT NULL DEFAULT 0',
                'after' => 'can_create_tickets'
            ),
            array(
                'name' => 'can_read_tickets',
                'definition' => 'TINYINT(1) UNSIGNED NOT NULL DEFAULT 0',
                'after' => 'can_update_tickets'
            ),
            array(
                'name' => 'can_search_tickets',
                'definition' => 'TINYINT(1) UNSIGNED NOT NULL DEFAULT 0',
                'after' => 'can_read_tickets'
            ),
            array(
                'name' => 'can_delete_tickets',
                'definition' => 'TINYINT(1) UNSIGNED NOT NULL DEFAULT 0',
                'after' => 'can_search_tickets'
            ),
            array(
                'name' => 'can_read_stats',
                'definition' => 'TINYINT(1) UNSIGNED NOT NULL DEFAULT 0',
                'after' => 'can_delete_tickets'
            ),
            array(
                'name' => 'can_manage_subtickets',
                'definition' => 'TINYINT(1) UNSIGNED NOT NULL DEFAULT 0',
                'after' => 'can_read_stats'
            )
        );

        // Add each column using helper method
        foreach ($columns as $column) {
            if (!$this->addColumnIfNotExists(
                $column['name'],
                $column['definition'],
                $column['after'],
                $errors
            )) {
                $success = false;
            }
        }

        return $success;
    }

    /**
     * Helper: Remove column from API key table if it exists
     *
     * @param string $columnName Column name to remove
     * @return bool True on success
     */
    private function removeColumnIfExists($columnName) {
        $table = API_KEY_TABLE;

        // Secure: Escape column name for LIKE query
        $escapedColumnName = db_real_escape($columnName);
        $sql = sprintf("SHOW COLUMNS FROM `%s` LIKE '%s'", $table, $escapedColumnName);
        $result = db_query($sql);

        if ($result && db_num_rows($result) > 0) {
            // Column exists, remove it
            error_log('[API Endpoints] Removing column: ' . $columnName);
            $sql = sprintf("ALTER TABLE `%s` DROP COLUMN `%s`", $table, $columnName);
            if (!db_query($sql)) {
                error_log('[API Endpoints] FAILED to remove column: ' . $columnName);
                return false;
            }
            error_log('[API Endpoints] Successfully removed column: ' . $columnName);
        } else {
            error_log('[API Endpoints] Column does not exist (already removed?): ' . $columnName);
        }

        return true;
    }

    /**
     * Remove extended columns from API Key table
     *
     * @return bool True on success
     */
    function removeApiKeyTableExtensions() {
        error_log('[API Endpoints] Removing database columns from api_key table...');
        $success = true;
        $removed_count = 0;
        $failed_count = 0;

        // List of columns to remove (in reverse order of adding)
        $columnsToRemove = array(
            'can_manage_subtickets',
            'can_read_stats',
            'can_delete_tickets',
            'can_search_tickets',
            'can_read_tickets',
            'can_update_tickets'
        );

        // Remove each column using helper method
        foreach ($columnsToRemove as $columnName) {
            if ($this->removeColumnIfExists($columnName)) {
                $removed_count++;
            } else {
                $failed_count++;
                $success = false;
            }
        }

        error_log(sprintf('[API Endpoints] Database cleanup: %d columns removed, %d failed', $removed_count, $failed_count));

        return $success;
    }

    /**
     * Called when plugin is disabled in admin panel
     *
     * Note: We don't remove files here because the plugin might be temporarily disabled
     * for testing purposes. Files and database columns remain intact.
     */
    function disable() {
        // Do nothing - plugin can be re-enabled without losing configuration
        return true;
    }
}
