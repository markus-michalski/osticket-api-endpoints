<?php

// Only include osTicket classes if they exist (not in test environment)
if (defined('INCLUDE_DIR') && file_exists(INCLUDE_DIR . 'class.plugin.php')) {
    require_once INCLUDE_DIR . 'class.plugin.php';
}

if (file_exists(__DIR__ . '/config.php')) {
    require_once __DIR__ . '/config.php';
}

// Response helper, routes and handlers of the API endpoints
require_once __DIR__ . '/lib/Http/ApiBootstrap.php';
require_once __DIR__ . '/lib/ApiEndpointHandlers.php';
require_once __DIR__ . '/lib/ApiEndpointRoutes.php';
require_once __DIR__ . '/lib/LegacyApiCleanup.php';
require_once __DIR__ . '/lib/ApiRequestParser.php';
require_once __DIR__ . '/lib/Enums/Permission.php';
require_once __DIR__ . '/lib/Exceptions.php';

use ApiEndpoints\ApiEndpointHandlers;
use ApiEndpoints\ApiEndpointRoutes;
use ApiEndpoints\ApiRequestParser;
use ApiEndpoints\Controllers\ExtendedTicketApiController;
use ApiEndpoints\Enums\Permission;
use ApiEndpoints\Exceptions\ValidationException;
use ApiEndpoints\Http\ApiBootstrap;
use ApiEndpoints\LegacyApiCleanup;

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
class ApiEndpointsPlugin extends Plugin
{
    public $config_class = 'ApiEndpointsConfig';

    /**
     * Seconds to wait before a failed upgrade is tried again
     */
    public const UPGRADE_RETRY_SECONDS = 300;

    /**
     * Client error statuses ticket creation keeps; other client errors of
     * its checks are answered with 400
     */
    private const CREATE_KEPT_CLIENT_STATUSES = [401, 403, 415, 422];

    // Static config cache for Signal callbacks
    // Signal callbacks get a new instance without proper config
    // So we cache config values statically during bootstrap
    public static $cached_config = null;


    /**
     * Only one instance of this plugin makes sense
     */
    public function isSingleton()
    {
        return true;
    }

    /**
     * Bootstrap plugin - called when osTicket initializes
     */
    public function bootstrap()
    {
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
     * Signal handler for API requests
     *
     * osTicket's api/http.php sends the 'api' signal with its dispatcher
     * before it resolves the URL. The plugin's routes go in front of the
     * core routes, in the order ApiEndpointRoutes defines, so its ticket
     * creation replaces core's POST /tickets.{xml|json|email}.
     *
     * The signal runs for every API request, osTicket's own endpoints
     * included. A failure here is logged and leaves the dispatcher as it
     * was, so osTicket's routes keep working without the plugin's.
     *
     * @param Dispatcher $dispatcher API route dispatcher
     */
    public function onApiRequest($dispatcher)
    {
        // Check if plugin is enabled (from cached config)
        if (!self::$cached_config || !self::$cached_config['enabled']) {
            return;
        }

        try {
            require_once __DIR__ . '/lib/Controllers/ExtendedTicketApiController.php';

            $handlers = $this->createEndpointHandlers();
            $routes = array_merge(
                [url_post('^/tickets\.(?P<format>xml|json|email)$', [$this, 'handleTicketCreation'])],
                ApiEndpointRoutes::build($handlers)
            );
            // The 405 answers for the other URLs go behind every other
            // route, so a route of another plugin for the same URL with
            // another method is still reached
            $fallbacks = ApiEndpointRoutes::buildFallbacks($handlers);
        } catch (Throwable $e) {
            error_log(sprintf(
                '[API-ENDPOINTS-ERROR] Routes not registered: %s: %s in %s:%d',
                get_class($e),
                $e->getMessage(),
                $e->getFile(),
                $e->getLine()
            ));
            return;
        }

        // The dispatcher has no prepend(); insert the whole list at once to
        // keep its order
        array_splice($dispatcher->urls, 0, 0, $routes);
        foreach ($fallbacks as $route) {
            $dispatcher->urls[] = $route;
        }
    }

    /**
     * Handlers of the endpoint routes
     *
     * @return object
     */
    protected function createEndpointHandlers(): object
    {
        return new ApiEndpointHandlers();
    }

    /**
     * Parser of the request body
     *
     * @return ApiRequestParser
     */
    protected function requestParser(): ApiRequestParser
    {
        return new ApiRequestParser();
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
     * Errors are answered by the plugin's error renderer in the format of
     * the URL (plain text for .email); osTicket's own checks (API key,
     * request body, core validation) report through the controller's
     * exerr(), which throws into the same path. A created ticket is answered
     * by osTicket's create() as before: 201 with the ticket number.
     *
     * @param string $format Response format (json|xml|email)
     * @return mixed API response
     */
    public function handleTicketCreation($format)
    {
        try {
            $controller = new ExtendedTicketApiController(null);

            // Authenticate before anything else: 401 without a valid key,
            // 403 for a key that may not create tickets
            $key = $controller->requireCreatePermission($controller->requireApiKey());

            // Parse the request body into $_POST. This route replaces
            // osTicket's own ^/tickets\.(xml|json|email)$ route, so it must
            // support the same body formats (JSON and XML); the parser applies
            // osTicket's own fixup. php://input is read exactly once; create()
            // below reads the parsed $_POST instead of parsing the body again.
            //
            // Not parsed here:
            // - 'email': its raw body is consumed by the core create() path
            //   (parent::create('email')), which must still read php://input.
            // - form-encoded and multipart bodies: PHP has already put them in
            //   $_POST. A form-encoded body that is JSON or XML is parsed
            //   (see ApiRequestParser::isFormBody()); it replaces what PHP's
            //   form parsing made of it.
            //
            // Core validation runs only after the plugin's checks below: the
            // body still contains the plugin's own keys, which core would log
            // as unexpected data, and core validation stores attachments.
            $bodyParsed = false;
            if (strcasecmp($format, 'email') !== 0) {
                $parser = $this->requestParser();
                if (!$parser->isFormBody($format)) {
                    $_POST = $parser->parse($format, false);
                    $bodyParsed = true;
                }
            }

            // 1. Validate format parameter (if provided)
            if (isset($_POST['format'])) {
                $format_param = $controller->validateFormat($this->scalarPostValue('format'));

                // Check if Markdown plugin is required and active
                if (
                    $format_param === 'markdown' &&
                    self::$cached_config['require_markdown_plugin']
                ) {
                    if (!$controller->isMarkdownPluginActive()) {
                        throw new ValidationException(
                            'Markdown Support plugin is required but not active'
                        );
                    }
                }
            }

            // 2. Validate departmentId parameter (if provided)
            if (isset($_POST['departmentId'])) {
                $deptId = $controller->validateDepartmentId($this->scalarPostValue('departmentId'));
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
                $controller->validateParentTicketId($this->scalarPostValue('parentTicketNumber'));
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

            return $ticketController->create($format);
        } catch (Throwable $e) {
            [$code, $message] = ApiBootstrap::publicError($e);
            // Client errors of the validation step are answered with 400, as
            // before; a missing key, a missing permission, an unsupported
            // body format and a merged parent ticket keep their status
            if ($code < 500 && !in_array($code, self::CREATE_KEPT_CLIENT_STATUSES, true)) {
                $code = 400;
            }
            ApiBootstrap::sendErrorResponse($code, $message, $format);
        }
    }

    /**
     * A request value that must be a number or a string
     *
     * An array, an object, a boolean or a float would end in a TypeError of
     * the validators and so in a 500 for what is a bad request.
     *
     * @return int|string
     * @throws ValidationException
     */
    private function scalarPostValue(string $name)
    {
        $value = $_POST[$name];
        if (!is_int($value) && !is_string($value)) {
            throw new ValidationException(sprintf("Invalid value for parameter '%s'", $name));
        }

        return $value;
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
    public function checkVersion()
    {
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
    protected function now(): int
    {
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
    protected function getPackagedVersion()
    {
        $info = (isset($this->info) && is_array($this->info)) ? $this->info : array();
        if (
            empty($info['version'])
                && class_exists('PluginManager')
                && method_exists('PluginManager', 'getInfoForPath')
        ) {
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
    public function performUpdate(&$errors)
    {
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
    public function removeLegacyApiFiles()
    {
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
    protected function legacyApiDir(): string
    {
        return INCLUDE_DIR . '../api/';
    }

    /**
     * Called by osTicket when the plugin is installed
     *
     * osTicket does not call it again on a disable/enable toggle or when
     * the plugin files are replaced; checkVersion() covers upgrades.
     */
    public function enable()
    {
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
    private function addColumnIfNotExists($columnName, $columnDefinition, $afterColumn = null, &$errors = array())
    {
        $table = API_KEY_TABLE;

        // Secure: Escape column name for LIKE query
        $escapedColumnName = db_real_escape($columnName);
        $sql = sprintf("SHOW COLUMNS FROM `%s` LIKE '%s'", $table, $escapedColumnName);
        $result = db_query($sql);

        if (!$result || db_num_rows($result) == 0) {
            // Column doesn't exist, add it
            $alterSql = sprintf(
                "ALTER TABLE `%s` ADD COLUMN `%s` %s",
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
    public function extendApiKeyTable(&$errors)
    {
        $success = true;

        // One column per permission of the plugin, each after the previous
        // one, so the table keeps the order of the Permission enum
        foreach (Permission::pluginColumns() as $permission) {
            if (
                !$this->addColumnIfNotExists(
                    $permission->value,
                    'TINYINT(1) UNSIGNED NOT NULL DEFAULT 0',
                    $permission->previous()->value,
                    $errors
                )
            ) {
                $success = false;
            }
        }

        return $success;
    }

    /**
     * Called when plugin is disabled in admin panel
     *
     * Note: We don't remove files here because the plugin might be temporarily disabled
     * for testing purposes. Files and database columns remain intact.
     */
    public function disable()
    {
        // Do nothing - plugin can be re-enabled without losing configuration
        return true;
    }
}
