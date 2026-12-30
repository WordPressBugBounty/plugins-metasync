<?php
/**
 * MCP Tools: Settings Transfer (export/import plugin settings between sites)
 *
 * Lets an automation copy one "golden" plugin configuration across many
 * sites: export the token once, then dry-run and apply it per site.
 *
 * Red lines inherited from the plugin-settings guard posture: white-label
 * settings and plugin access roles are NEVER exported or imported through
 * MCP. An MCP credential holder (for example a client site operator) must
 * not be able to read branding or push it, and must not be able to widen
 * who can administer the plugin. Those groups stay in the password-gated
 * admin UI / whitelabel ZIP flow only.
 *
 * @package    MetaSync
 * @subpackage MCP_Server
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('MCP_Tool_Base')) {
    require_once dirname(__DIR__) . '/class-mcp-tool-base.php';
}

if (!class_exists('Metasync_Settings_Transfer')) {
    require_once dirname(__DIR__, 2) . '/includes/class-metasync-settings-transfer.php';
}

class MCP_Tool_Export_Plugin_Settings extends MCP_Tool_Base {

    public function get_name() {
        return 'wordpress_export_plugin_settings';
    }

    public function get_description() {
        return 'Export the plugin settings transfer token for this site: a self-contained string that can be imported on another site with wordpress_import_plugin_settings. Credentials (API keys, service accounts), redirect rules and other per-site data are never included. White-label settings and plugin access roles are not available through this tool.';
    }

    public function get_input_schema() {
        return [
            'type' => 'object',
            'properties' => [
                'groups' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'description' => 'Optional: group ids to include (default: every group eligible for MCP export). Eligible groups are returned by the dry run of wordpress_import_plugin_settings or by exporting once without this parameter.',
                ],
            ],
            'required' => [],
        ];
    }

    public function execute($params) {
        $this->require_capability('manage_options');
        $this->require_plugin_access();
        $this->validate_params($params);

        $groups = Metasync_Settings_Transfer::group_ids();
        if (!empty($params['groups']) && is_array($params['groups'])) {
            $requested = array_map('sanitize_key', array_map('strval', $params['groups']));
            $groups = array_values(array_intersect($groups, $requested));
        }
        // MCP red lines: never export whitelabel or access-roles groups.
        $groups = array_values(array_diff($groups, Metasync_Settings_Transfer::MCP_REFUSED_GROUPS));
        if ($groups === []) {
            throw new Exception('No eligible groups were requested. White-label settings and plugin access roles are not available through MCP.');
        }

        $payload = Metasync_Settings_Transfer::build_payload($groups);
        $token = Metasync_Settings_Transfer::encode_token($payload);
        if (is_wp_error($token)) {
            throw new Exception($token->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON-RPC error payload, JSON-encoded on output, never rendered as HTML; escaping here would corrupt message bytes
        }

        if (class_exists('Metasync_PostHog')) {
            Metasync_PostHog::feature('settings_export_generated', array(
                'groups' => array_keys($payload['groups']),
                'size_kb' => (int) ceil(strlen($token) / 1024),
                'has_whitelabel' => false,
                'format' => 'token',
                'channel' => 'mcp',
            ));
        }

        return $this->success(array(
            'token' => $token,
            'groups' => array_keys($payload['groups']),
            'size_kb' => (int) ceil(strlen($token) / 1024),
            'plugin_version' => $payload['plugin_version'],
        ), 'Settings export token generated. Credentials and per-site data are never included.');
    }
}

class MCP_Tool_Import_Plugin_Settings extends MCP_Tool_Base {

    public function get_name() {
        return 'wordpress_import_plugin_settings';
    }

    public function get_description() {
        return 'Import a settings transfer token produced by wordpress_export_plugin_settings on another site. With dry_run=true returns a per-group preview (changed/new/identical counts) and applies nothing; applying requires confirm=true. White-label settings and plugin access roles are refused through MCP by design.';
    }

    public function get_input_schema() {
        return [
            'type' => 'object',
            'properties' => [
                'token' => [
                    'type' => 'string',
                    'minLength' => 10,
                    'description' => 'The settings transfer token (MESYNC1. envelope).',
                ],
                'groups' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'description' => 'Optional: group ids to apply (default: every group present in the token).',
                ],
                'dry_run' => [
                    'type' => 'boolean',
                    'description' => 'When true, preview only; nothing is applied.',
                ],
                'confirm' => [
                    'type' => 'boolean',
                    'description' => 'Must be explicitly true to apply. A dry run never needs it.',
                ],
            ],
            'required' => ['token'],
        ];
    }

    public function execute($params) {
        $this->require_capability('manage_options');
        $this->require_plugin_access();
        $this->validate_params($params);

        $token = isset($params['token']) ? (string) $params['token'] : '';
        $validation = Metasync_Settings_Transfer::decode_input($token);
        if (is_wp_error($validation)) {
            throw new Exception($validation->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON-RPC error payload, JSON-encoded on output, never rendered as HTML; escaping here would corrupt message bytes
        }

        $known = Metasync_Settings_Transfer::group_ids();
        $selected = $known;
        if (!empty($params['groups']) && is_array($params['groups'])) {
            $requested = array_map('sanitize_key', array_map('strval', $params['groups']));
            $selected = array_values(array_intersect($known, $requested));
        }
        $refused = array_values(array_intersect($selected, Metasync_Settings_Transfer::MCP_REFUSED_GROUPS));
        $selected = array_values(array_diff($selected, Metasync_Settings_Transfer::MCP_REFUSED_GROUPS));

        $preview = Metasync_Settings_Transfer::compute_preview($validation);
        $preview_summary = array();
        foreach ($preview as $group) {
            if (!empty($group['absent']) || !in_array($group['id'], $selected, true)) {
                continue;
            }
            // Capped per-field diffs so a fleet operator can see WHAT moves
            // without a second tool call.
            $diffs = array();
            if (!empty($group['diffs'])) {
                foreach (array_slice($group['diffs'], 0, 25) as $diff) {
                    $diffs[] = array(
                        'grouping' => isset($diff['grouping']) ? $diff['grouping'] : '',
                        'field' => isset($diff['field']) ? $diff['field'] : '',
                        'old' => isset($diff['old']) ? $diff['old'] : null,
                        'new' => isset($diff['new']) ? $diff['new'] : null,
                    );
                }
            }
            $preview_summary[] = array(
                'id' => $group['id'],
                'label' => $group['label'],
                'changed' => $group['changed'],
                'new' => $group['new'],
                'identical' => $group['identical'],
                'dropped_unknown' => $group['dropped'],
                'diffs' => $diffs,
                'diffs_truncated' => !empty($group['diffs']) && count($group['diffs']) > 25,
            );
        }

        if (!empty($params['dry_run'])) {
            return $this->success(array(
                'dry_run' => true,
                'source' => array(
                    'site_url' => $validation['payload']['site_url'],
                    'exported_at' => $validation['payload']['exported_at'],
                    'plugin_version' => $validation['payload']['plugin_version'],
                ),
                'unknown_groups' => $validation['unknown_groups'],
                'unknown_keys' => $validation['unknown_keys'],
                'newer_version' => $validation['newer_version'],
                'groups' => $preview_summary,
                'refused_groups' => $refused,
            ), 'Dry run: nothing was applied. Re-run with confirm=true to apply.');
        }

        if (empty($params['confirm']) || $params['confirm'] !== true) {
            throw new Exception('Import refused: applying requires confirm=true (run dry_run=true first to review the preview).');
        }
        if ($selected === []) {
            throw new Exception('No eligible groups to import. White-label settings and plugin access roles are not available through MCP.');
        }

        if (class_exists('Metasync_PostHog')) {
            Metasync_PostHog::feature('settings_import_started', array('groups_selected' => $selected, 'channel' => 'mcp'));
        }

        $report = Metasync_Settings_Transfer::apply_groups($validation, $selected, array('channel' => 'mcp'));
        if (is_wp_error($report)) {
            if (class_exists('Metasync_PostHog')) {
                Metasync_PostHog::feature('settings_import_failed', array('reason' => $report->get_error_code(), 'stage' => 'apply', 'channel' => 'mcp'));
            }
            throw new Exception($report->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON-RPC error payload, JSON-encoded on output, never rendered as HTML; escaping here would corrupt message bytes
        }

        if (class_exists('Metasync_PostHog')) {
            Metasync_PostHog::feature('settings_import_completed', array(
                'applied_groups' => count(array_filter($report['groups'], static function ($g) {
                    return isset($g['status']) && $g['status'] === 'applied';
                })),
                'channel' => 'mcp',
                'snapshot_id' => $report['snapshot_id'],
            ));
        }

        $report['refused_groups'] = $refused;
        return $this->success($report, 'Settings import applied. An undo snapshot was kept for 24 hours (Metasync_Settings_Transfer::undo_import on this site).');
    }
}
