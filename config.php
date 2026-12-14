<?php

use ApiEndpoints\Enums\Permission;

// Only include osTicket classes if they exist (not in test environment)
if (defined('INCLUDE_DIR') && file_exists(INCLUDE_DIR . 'class.plugin.php')) {
    require_once INCLUDE_DIR . 'class.plugin.php';
}

// Prevent redeclaration when config.php is loaded multiple times (e.g. via file.php)
if (class_exists('ApiEndpointsConfig')) {
    return;
}

require_once __DIR__ . '/lib/Enums/Permission.php';

/**
 * API Endpoints Plugin Configuration
 *
 * Configuration options for the API Endpoints plugin, allowing admins
 * to enable/disable individual API endpoints and control plugin behavior.
 */
class ApiEndpointsConfig extends PluginConfig
{
    /**
     * Hidden field rendered with the permission table. Its presence tells
     * pre_save() that the table was submitted, so cleared checkboxes (which
     * browsers do not send) are saved as revoked.
     */
    public const PERMISSIONS_FORM_MARKER = 'api_key_permissions_form';

    /** Hidden field listing the IDs of the API keys shown in the permission table */
    public const PERMISSIONS_SHOWN_KEYS = 'api_key_permissions_shown';


    /**
     * Translate strings (for i18n support)
     *
     * @param string $plugin Plugin identifier
     * @return array Translation functions
     */
    public static function translate($plugin = 'api-endpoints')
    {
        if (!method_exists('Plugin', 'translate')) {
            return array(
                function ($x) {
                    return $x;
                },
                function ($x, $y, $n) {
                    return $n != 1 ? $y : $x;
                },
            );
        }
        return Plugin::translate($plugin);
    }

    /**
     * Build configuration options
     *
     * @return array Configuration fields
     */
    public function getOptions()
    {
        list($__, $_N) = self::translate();

        return array(
            // Main enable/disable toggle
            'enabled' => new BooleanField(array(
                'id' => 'enabled',
                'label' => $__('Enable API Endpoints'),
                'configuration' => array(
                    'desc' => $__('When enabled, extended API endpoints will be available. Access control is managed via API Key Permissions below.')
                ),
                'default' => true
            )),

            // Section: Available API Endpoints (Info only)
            'section_endpoints' => new SectionBreakField(array(
                'label' => $__('Available API Endpoints'),
            )),

            'endpoints_info' => new FreeTextField(array(
                'id' => 'endpoints_info',
                'label' => '',
                'required' => false,
                'default' => '',
                'configuration' => array(
                    'html' => true,
                    'content' => '<div style="background: #f5f5f5; padding: 15px; border-left: 4px solid #2196F3; margin: 10px 0;"><p style="margin: 0 0 10px 0;"><strong>The following API endpoints are available:</strong></p><ul style="margin: 5px 0; padding-left: 20px; list-style: none;"><li style="margin: 5px 0;">✓ <strong>POST /api/tickets.json</strong> - Create tickets with format (markdown/html/text) and department<br><span style="color: #666; font-size: 11px;">Controlled by: <code>can_create_tickets</code> permission</span></li><li style="margin: 5px 0;">✓ <strong>PATCH/PUT /api/tickets/:number.json</strong> - Update tickets (department, topic, parent, priority, status, SLA, staff)<br><span style="color: #666; font-size: 11px;">Controlled by: <code>can_update_tickets</code> permission</span></li><li style="margin: 5px 0;">✓ <strong>GET /api/tickets/:number.json</strong> - Retrieve ticket by number with full details and thread<br><span style="color: #666; font-size: 11px;">Controlled by: <code>can_read_tickets</code> permission</span></li><li style="margin: 5px 0;">✓ <strong>GET /api/tickets/search.json</strong> - Search tickets by query, status, department with pagination<br><span style="color: #666; font-size: 11px;">Controlled by: <code>can_search_tickets</code> permission</span></li><li style="margin: 5px 0;">✓ <strong>DELETE /api/tickets/:number.json</strong> - Delete tickets with cascading cleanup<br><span style="color: #666; font-size: 11px;">Controlled by: <code>can_delete_tickets</code> permission</span></li><li style="margin: 5px 0;">✓ <strong>GET /api/tickets/stats.json</strong> - Retrieve ticket statistics for dashboards and reporting<br><span style="color: #666; font-size: 11px;">Controlled by: <code>can_read_stats</code> permission</span></li><li style="margin: 5px 0;">✓ <strong>Subticket Operations</strong> - Manage parent-child ticket relationships (get parent, list children, create/unlink)<br><span style="color: #666; font-size: 11px;">Controlled by: <code>can_manage_subtickets</code> permission (requires Subticket Manager Plugin)</span></li></ul><p style="margin: 15px 0 0 0; padding: 10px; background: #fff3e0; border-left: 3px solid #ff9800; font-size: 13px;"><strong>⚠ Important:</strong> Access to these endpoints is controlled individually per API Key using the permissions below.</p></div>'
                )
            )),

            // Section: API Key Permissions
            'section_permissions' => new SectionBreakField(array(
                'label' => $__('API Key Permissions'),
            )),

            'api_key_permissions_table' => new class extends FreeTextField {
                public function __construct()
                {
                    parent::__construct(array(
                        'id' => 'api_key_permissions_table',
                        'label' => '',
                        'configuration' => array(
                            'html' => true,
                            'content' => '' // Will be generated dynamically
                        )
                    ));
                }

                public function getConfiguration()
                {
                    // Generate table HTML dynamically on each render (not cached)
                    $config = parent::getConfiguration();
                    $config['content'] = ApiEndpointsConfig::renderApiKeyPermissionsTable();
                    return $config;
                }
            },

            // Section: Markdown Integration
            'section_markdown' => new SectionBreakField(array(
                'label' => $__('Markdown Integration'),
            )),

            'require_markdown_plugin' => new BooleanField(array(
                'id' => 'require_markdown_plugin',
                'label' => $__('Require Markdown Plugin'),
                'configuration' => array(
                    'desc' => $__('When enabled, API will reject ticket creation with format=markdown if Markdown Support plugin is not active. When disabled, format parameter is still validated but requests proceed as "html" fallback.')
                ),
                'default' => false // Lenient by default
            )),

            // Installed version (for auto-update tracking)
            'installed_version' => new TextboxField(array(
                'id' => 'installed_version',
                'label' => $__('Installed Version'),
                'configuration' => array(
                    'desc' => $__('⚠ Auto-managed by plugin - do not edit manually'),
                    'size' => 10,
                    'length' => 10,
                    'classes' => 'readonly-hint'
                ),
                'default' => '',
                'required' => false
            ))
        );
    }

    /**
     * The permissions whose column is in the API key table
     *
     * osTicket's own column always exists; the plugin's columns are missing
     * until the upgrade has added them.
     *
     * @return list<Permission> In table order
     */
    private static function availablePermissions(): array
    {
        return array_values(array_filter(
            Permission::cases(),
            fn(Permission $permission) => $permission->isCoreColumn()
                || self::columnExists($permission->value)
        ));
    }

    /**
     * Check if a column exists in the API key table
     *
     * @param string $columnName Column name to check
     * @return bool True if column exists
     */
    private static function columnExists($columnName)
    {
        // Validate column name against whitelist
        if (!in_array($columnName, Permission::columnNames(), true)) {
            return false;
        }

        // Use parameterized query with escaped column name
        $sql = sprintf(
            "SHOW COLUMNS FROM %s LIKE '%s'",
            API_KEY_TABLE,
            db_real_escape($columnName)
        );
        $result = db_query($sql);
        return ($result && db_num_rows($result) > 0);
    }

    /**
     * Name of a permission's checkbox array in the permission table
     *
     * @param Permission $permission
     * @return string
     */
    private static function checkboxName(Permission $permission)
    {
        return 'api_key_' . $permission->formKey() . '_permissions';
    }

    /**
     * Pre-save validation and processing
     *
     * @param array $config Configuration array (by reference)
     * @param array $errors Errors array (by reference)
     * @return bool True if valid
     */
    public function pre_save(&$config = [], &$errors = [])
    {
        // Handle API Key permissions from $_POST (not in $config because FreeTextField doesn't register fields)
        if (isset($_POST[self::PERMISSIONS_FORM_MARKER])) {
            $permissions = self::availablePermissions();

            // Only keys shown in the form; a key created after the form was
            // opened keeps its permissions
            $shownKeyIds = array_values(array_unique(array_filter(
                array_map('intval', array_filter(
                    (array)($_POST[self::PERMISSIONS_SHOWN_KEYS] ?? []),
                    'is_scalar'
                )),
                fn(int $id) => $id > 0
            )));

            foreach ($shownKeyIds as $apiKeyId) {
                // A cleared checkbox is not sent and is saved as revoked.
                // Column names come from the Permission enum, values are ints.
                $setClauses = array();
                foreach ($permissions as $permission) {
                    $checked = (array)($_POST[self::checkboxName($permission)] ?? []);
                    $setClauses[] = sprintf(
                        '`%s` = %d',
                        $permission->value,
                        isset($checked[$apiKeyId]) ? 1 : 0
                    );
                }

                // Execute UPDATE with properly validated and escaped values
                $sql = sprintf(
                    'UPDATE %s SET %s WHERE `id` = %d',
                    API_KEY_TABLE,
                    implode(', ', $setClauses),
                    (int)$apiKeyId
                );
                db_query($sql);
            }
        }

        // No validation needed - endpoints are always available when plugin is enabled
        // Access control is managed via API Key Permissions (not global enable/disable)
        return true;
    }

    /**
     * Render API Key Permissions Table
     *
     * Displays all API keys with one checkbox per permission (Permission
     * enum) whose column exists in the API key table.
     *
     * @return string HTML table with API key permissions
     */
    public static function renderApiKeyPermissionsTable()
    {
        // Only permissions whose column exists (whitelisted by the enum)
        $permissions = self::availablePermissions();

        // Query all API keys with the existing permission columns
        $columns = 'id, ipaddr, apikey, isactive, '
            . implode(', ', array_map(fn(Permission $p) => $p->value, $permissions))
            . ', created, updated';

        $sql = "SELECT $columns FROM " . API_KEY_TABLE . " ORDER BY created DESC";
        $result = db_query($sql);

        if (!$result || db_num_rows($result) == 0) {
            return '<div class="info-banner" style="padding: 10px; background: #f0f0f0; border-left: 4px solid #2196F3;">
                <strong>No API Keys found.</strong> Create API keys in the <a href="apikeys.php">API Keys</a> section first.
            </div>';
        }

        // No DEBUG banner - plugin detection is too risky in config context

        // Build HTML table with accordion-style permissions
        $html = '<div style="width: 100%; overflow-x: auto;">
        <style>
            .api-permissions-table { width: 100% !important; border-collapse: collapse; margin-top: 10px; table-layout: fixed; min-width: 100%; }
            .api-permissions-table th { background: #f5f5f5; padding: 10px; text-align: left; border-bottom: 2px solid #ddd; font-weight: 600; }
            .api-permissions-table td { padding: 10px; border-bottom: 1px solid #eee; }
            .api-permissions-table tr.main-row:hover { background: #fafafa; cursor: pointer; }
            .api-key-truncated { font-family: monospace; font-size: 11px; color: #666; }
            .status-active { color: #4caf50; font-weight: 600; }
            .status-inactive { color: #f44336; font-weight: 600; }
            .toggle-permissions { color: #2196F3; text-decoration: none; font-weight: 600; padding: 4px 12px; border: 1px solid #2196F3; border-radius: 3px; display: inline-block; background: white; }
            .toggle-permissions:hover { background: #2196F3; color: white; }
            .permissions-details { display: none; background: #f9f9f9; }
            .permissions-details.expanded { display: table-row; }
            .permissions-details td { padding: 20px; }
            .permissions-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(250px, 1fr)); gap: 12px; }
            .permission-item { display: flex; align-items: center; gap: 8px; padding: 8px; background: white; border-radius: 4px; border: 1px solid #e0e0e0; }
            .permission-item label { cursor: pointer; margin: 0; font-weight: normal; }
            .permission-checkbox { cursor: pointer; margin: 0; }
            .permission-endpoint { font-family: monospace; font-size: 11px; color: #666; display: block; margin-top: 2px; }
        </style>

        <script>
        function togglePermissions(apiKeyId) {
            var detailsRow = document.getElementById("permissions-" + apiKeyId);
            if (detailsRow.classList.contains("expanded")) {
                detailsRow.classList.remove("expanded");
            } else {
                detailsRow.classList.add("expanded");
            }
        }
        </script>';

        $html .= '<table class="api-permissions-table">
            <thead>
                <tr>
                    <th>IP Address</th>
                    <th>API Key</th>
                    <th>Status</th>
                    <th>Created</th>
                    <th style="text-align: right;">Actions</th>
                </tr>
            </thead>
            <tbody>';

        while ($row = db_fetch_array($result)) {
            $apiKeyId = (int)$row['id'];
            $ipAddr = htmlspecialchars($row['ipaddr']);
            $apiKeyFull = htmlspecialchars($row['apikey']);
            $apiKeyTruncated = substr($apiKeyFull, 0, 8) . '...' . substr($apiKeyFull, -8);
            $isActive = (int)$row['isactive'];
            $created = htmlspecialchars($row['created']);

            $statusClass = $isActive ? 'status-active' : 'status-inactive';
            $statusText = $isActive ? 'Active' : 'Inactive';

            // Main row; the hidden field marks the key as shown in this form
            $html .= '<tr class="main-row" onclick="togglePermissions(' . $apiKeyId . ')">';
            $html .= '<td>' . $ipAddr
                . '<input type="hidden" name="' . self::PERMISSIONS_SHOWN_KEYS . '[]" value="' . $apiKeyId . '" />'
                . '</td>';
            $html .= '<td><span class="api-key-truncated" title="' . $apiKeyFull . '">' . $apiKeyTruncated . '</span></td>';
            $html .= '<td><span class="' . $statusClass . '">' . $statusText . '</span></td>';
            $html .= '<td>' . $created . '</td>';
            $html .= '<td style="text-align: right;">';
            $html .= '<a href="javascript:void(0);" class="toggle-permissions" onclick="event.stopPropagation(); togglePermissions(' . $apiKeyId . ');">Manage Permissions</a>';
            $html .= '</td>';
            $html .= '</tr>';

            // Permissions details row (initially hidden)
            $html .= '<tr class="permissions-details" id="permissions-' . $apiKeyId . '">';
            $html .= '<td colspan="5">';
            $html .= '<strong style="display: block; margin-bottom: 12px;">API Endpoint Permissions:</strong>';
            $html .= '<div class="permissions-grid">';

            foreach ($permissions as $permission) {
                $id = $permission->formKey() . '_' . $apiKeyId;
                $checked = !empty($row[$permission->value]);
                $html .= '<div class="permission-item">';
                $html .= '<input type="checkbox" name="' . self::checkboxName($permission) . '[' . $apiKeyId . ']" '
                    . 'value="1" class="permission-checkbox" id="' . $id . '" '
                    . ($checked ? 'checked' : '') . ' />';
                $html .= '<label for="' . $id . '">';
                $html .= '<strong>' . htmlspecialchars($permission->label()) . '</strong>';
                $html .= '<span class="permission-endpoint">' . htmlspecialchars($permission->endpoint()) . '</span>';
                $html .= '</label>';
                $html .= '</div>';
            }

            $html .= '</div>'; // Close permissions-grid
            $html .= '</td>';
            $html .= '</tr>';
        }

        $html .= '</tbody></table>';
        $html .= '<input type="hidden" name="' . self::PERMISSIONS_FORM_MARKER . '" value="1" />';

        $html .= '</div>'; // Close wrapper div

        return $html;
    }
}
