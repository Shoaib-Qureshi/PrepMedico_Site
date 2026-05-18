<?php
/**
 * Plugin Name: Drip Campaign – FluentCRM + AiSensy
 * Description: Watches for FluentCRM notes added via automations and fires matching AiSensy WhatsApp campaigns. Mappings managed via admin UI.
 * Version: 1.1.0
 * Author: Shoaib Qureshi - Tier2 Digital
 */

if (!defined('ABSPATH')) {
    exit;
}

class Drip_FluentCRM_AiSensy {

    private $aisensy_api_key = 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJpZCI6IjY5MzY2ZTgwNGEyMTU1MGQ1MGUyNjI1NiIsIm5hbWUiOiJQcmVwTWVkaWNvIEx0ZCIsImFwcE5hbWUiOiJBaVNlbnN5IiwiY2xpZW50SWQiOiI2OTM2NmU4MDRhMjE1NTBkNTBlMjYyNTEiLCJhY3RpdmVQbGFuIjoiRlJFRV9GT1JFVkVSIiwiaWF0IjoxNzY1MTc0OTEyfQ.PAB56Bbn5XxTtRf5xRb5A8MLanjW5U2BgABdH5zLELU';
    private $aisensy_api_url = 'https://backend.aisensy.com/campaign/t1/api/v2';

    private $opt_mappings    = 'drip_aisensy_mappings';
    private $opt_logs        = 'drip_aisensy_logs';
    private $opt_last_check  = 'drip_aisensy_last_note_id';
    private $log_prefix      = '[DRIP-LOG]';

    // Available contact fields for template params
    private $available_params = [
        'first_name' => 'First Name',
        'last_name'  => 'Last Name',
        'full_name'  => 'Full Name (First + Last)',
        'email'      => 'Email',
        'phone'      => 'Phone',
    ];

    public function __construct() {
        add_action('admin_menu', [$this, 'add_admin_menu']);
        add_action('admin_init', [$this, 'handle_admin_actions']);
        add_filter('cron_schedules', [$this, 'add_cron_interval']);
        add_action('drip_aisensy_check_notes', [$this, 'check_new_notes']);

        if (!wp_next_scheduled('drip_aisensy_check_notes')) {
            wp_schedule_event(time(), 'every_30_seconds', 'drip_aisensy_check_notes');
        }

        add_action('fluentcrm_contact_note_added', [$this, 'handle_note_hook'], 10, 2);
        add_action('fluent_crm/note_added', [$this, 'handle_note_hook'], 10, 2);
    }

    public function add_cron_interval($schedules) {
        $schedules['every_30_seconds'] = ['interval' => 30, 'display' => 'Every 30 Seconds'];
        return $schedules;
    }

    // =========================================================================
    // CORE: Check for new notes (WP Cron — every minute)
    // =========================================================================

    public function check_new_notes() {
        global $wpdb;
        $notes_table = $wpdb->prefix . 'fc_subscriber_notes';

        if ($wpdb->get_var("SHOW TABLES LIKE '{$notes_table}'") !== $notes_table) {
            return;
        }

        $mappings = $this->get_mappings();
        if (empty($mappings)) {
            return;
        }

        $last_id = (int) get_option($this->opt_last_check, 0);

        if ($last_id === 0) {
            $max_id = (int) $wpdb->get_var("SELECT MAX(id) FROM {$notes_table}");
            update_option($this->opt_last_check, $max_id ?: 0);
            $this->log_activity('INIT: Set starting note ID to ' . ($max_id ?: 0));
            return;
        }

        $new_notes = $wpdb->get_results($wpdb->prepare(
            "SELECT id, subscriber_id, title FROM {$notes_table} WHERE id > %d ORDER BY id ASC LIMIT 50",
            $last_id
        ));

        if (empty($new_notes)) {
            return;
        }

        $highest_id = $last_id;

        foreach ($new_notes as $note) {
            $highest_id = max($highest_id, (int) $note->id);
            $title = trim($note->title ?? '');

            if (strpos($title, $this->log_prefix) === 0) {
                continue;
            }

            if (!isset($mappings[$title])) {
                continue;
            }

            $mapping    = $mappings[$title];
            $campaign   = is_array($mapping) ? ($mapping['campaign'] ?? '') : $mapping;
            $params     = is_array($mapping) ? ($mapping['params'] ?? ['first_name']) : ['first_name'];
            $contact_id = (int) $note->subscriber_id;

            if (empty($campaign)) {
                continue;
            }

            $transient_key = 'drip_wa_' . $contact_id . '_' . sanitize_key($campaign);
            if (get_transient($transient_key)) {
                $this->log_activity('SKIP: Duplicate — ' . $campaign . ' already sent to contact #' . $contact_id . ' recently');
                continue;
            }

            $contact = $this->get_contact($contact_id);
            if (!$contact) {
                $this->log_activity('ERROR: Contact #' . $contact_id . ' not found');
                continue;
            }

            $this->fire_campaign($contact, $campaign, $title, $params);
            set_transient($transient_key, true, 120);
        }

        update_option($this->opt_last_check, $highest_id);
    }

    /**
     * Real-time hook fallback
     */
    public function handle_note_hook($note, $subscriber = null) {
        $title = trim($note->title ?? '');

        if (strpos($title, $this->log_prefix) === 0) {
            return;
        }

        $mappings = $this->get_mappings();
        if (!isset($mappings[$title])) {
            return;
        }

        $mapping    = $mappings[$title];
        $campaign   = is_array($mapping) ? ($mapping['campaign'] ?? '') : $mapping;
        $params     = is_array($mapping) ? ($mapping['params'] ?? ['first_name']) : ['first_name'];
        $contact_id = $note->subscriber_id ?? ($subscriber->id ?? 0);

        if (!$contact_id || empty($campaign)) {
            return;
        }

        $transient_key = 'drip_wa_' . $contact_id . '_' . sanitize_key($campaign);
        if (get_transient($transient_key)) {
            return;
        }

        $contact = $this->get_contact($contact_id);
        if (!$contact) {
            return;
        }

        $this->fire_campaign($contact, $campaign, $title, $params);
        set_transient($transient_key, true, 120);

        $note_id = $note->id ?? 0;
        if ($note_id) {
            $current_last = (int) get_option($this->opt_last_check, 0);
            if ($note_id > $current_last) {
                update_option($this->opt_last_check, $note_id);
            }
        }
    }

    // =========================================================================
    // CAMPAIGN SENDING
    // =========================================================================

    private function fire_campaign($contact, $campaign_name, $note_title, $param_fields = ['first_name']) {
        $email      = $contact->email ?? 'unknown';
        $phone      = $this->format_phone($contact->phone ?? '');
        $first_name = $contact->first_name ?: 'user';
        $last_name  = $contact->last_name ?: '';
        $full_name  = trim($first_name . ' ' . $last_name);
        $contact_id = $contact->id ?? 0;

        if (empty($phone)) {
            $this->log_activity('SKIP: No phone — ' . $email . ' (Note: ' . $note_title . ')');
            return;
        }

        // Build template params dynamically from configured fields
        $template_params = [];
        foreach ($param_fields as $field) {
            switch ($field) {
                case 'first_name':
                    $template_params[] = $first_name;
                    break;
                case 'last_name':
                    $template_params[] = $last_name ?: 'user';
                    break;
                case 'full_name':
                    $template_params[] = $full_name ?: 'user';
                    break;
                case 'email':
                    $template_params[] = $email;
                    break;
                case 'phone':
                    $template_params[] = $phone;
                    break;
                default:
                    $template_params[] = $first_name;
                    break;
            }
        }

        if (empty($param_fields)) {
            $template_params = [];
        }

        $this->log_activity('SENDING: ' . $campaign_name . ' → ' . $email . ' (' . $phone . ') | Note: ' . $note_title . ' | Params: [' . implode(', ', $template_params) . ']');

        $payload = [
            'apiKey'         => $this->aisensy_api_key,
            'campaignName'   => $campaign_name,
            'destination'    => $phone,
            'userName'       => $full_name,
            'templateParams' => $template_params,
            'source'         => 'FluentCRM-Drip',
            'media'          => new stdClass(),
            'buttons'        => [],
            'carouselCards'  => [],
            'location'       => new stdClass(),
            'attributes'     => [
                'email'      => $email,
                'first_name' => $first_name,
                'last_name'  => $last_name,
                'source'     => 'FluentCRM-Drip'
            ],
            'paramsFallbackValue' => [
                'FirstName' => 'user'
            ]
        ];

        $result = $this->send_to_aisensy($payload);

        if ($result['success']) {
            $this->log_activity('✅ SENT: ' . $campaign_name . ' → ' . $email . ' | MsgID: ' . $result['message_id']);
            $this->add_contact_note($contact_id,
                $this->log_prefix . ' 📱 Drip WA Sent: ' . $campaign_name,
                "✅ <strong>Drip WhatsApp Sent</strong><br><br>"
                . "<strong>📋 Campaign:</strong> " . esc_html($campaign_name) . "<br>"
                . "<strong>📝 Trigger Note:</strong> " . esc_html($note_title) . "<br>"
                . "<strong>📞 To:</strong> " . esc_html($phone) . "<br>"
                . "<strong>📊 Params:</strong> " . esc_html(implode(', ', $template_params)) . "<br>"
                . "<strong>🆔 Message ID:</strong> " . esc_html($result['message_id']) . "<br>"
                . "<strong>🕐 Time:</strong> " . current_time('Y-m-d H:i:s')
            );
        } else {
            $this->log_activity('❌ FAILED: ' . $campaign_name . ' → ' . $email . ' | Error: ' . $result['error']);
            $this->add_contact_note($contact_id,
                $this->log_prefix . ' ❌ Drip WA Failed: ' . $campaign_name,
                "❌ <strong>Drip WhatsApp Failed</strong><br><br>"
                . "<strong>📋 Campaign:</strong> " . esc_html($campaign_name) . "<br>"
                . "<strong>📝 Trigger Note:</strong> " . esc_html($note_title) . "<br>"
                . "<strong>📞 To:</strong> " . esc_html($phone) . "<br>"
                . "<strong>⚠️ Error:</strong> " . esc_html($result['error']) . "<br>"
                . "<strong>🕐 Time:</strong> " . current_time('Y-m-d H:i:s')
            );
        }
    }

    // =========================================================================
    // HELPERS
    // =========================================================================

    private function get_contact($contact_id) {
        if (function_exists('FluentCrmApi')) {
            try {
                return FluentCrmApi('contacts')->getContact($contact_id);
            } catch (Exception $e) { /* fall through */ }
        }
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}fc_subscribers WHERE id = %d", $contact_id
        ));
    }

    private function send_to_aisensy($payload) {
        $response = wp_remote_post($this->aisensy_api_url, [
            'headers' => ['Content-Type' => 'application/json'],
            'body'    => json_encode($payload),
            'timeout' => 30,
        ]);

        if (is_wp_error($response)) {
            return ['success' => false, 'error' => $response->get_error_message()];
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);

        if (isset($body['success']) && $body['success'] === 'true') {
            return ['success' => true, 'message_id' => $body['submitted_message_id'] ?? 'N/A'];
        }

        return ['success' => false, 'error' => $body['error'] ?? $body['message'] ?? $body['msg'] ?? wp_remote_retrieve_body($response)];
    }

    private function format_phone($phone) {
        if (empty($phone)) return '';
        $phone = preg_replace('/[^0-9+]/', '', $phone);
        if (strpos($phone, '+') !== 0 && strlen($phone) >= 10) {
            $phone = (strpos($phone, '0') === 0) ? '+44' . substr($phone, 1) : '+' . $phone;
        }
        return $phone;
    }

    private function add_contact_note($contact_id, $title, $description) {
        global $wpdb;
        $table = $wpdb->prefix . 'fc_subscriber_notes';
        if ($wpdb->get_var("SHOW TABLES LIKE '{$table}'") !== $table) return;

        $wpdb->insert($table, [
            'subscriber_id' => $contact_id,
            'parent_id'     => null,
            'created_by'    => get_current_user_id() ?: 1,
            'status'        => 'open',
            'type'          => 'note',
            'title'         => $title,
            'description'   => '<div style="line-height:1.6;">' . $description . '</div>',
            'created_at'    => current_time('mysql'),
            'updated_at'    => current_time('mysql'),
        ], ['%d', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s']);
    }

    private function get_mappings() {
        return get_option($this->opt_mappings, []);
    }

    private function log_activity($message) {
        $logs   = get_option($this->opt_logs, []);
        $logs[] = ['time' => current_time('Y-m-d H:i:s'), 'message' => $message];
        if (count($logs) > 200) $logs = array_slice($logs, -200);
        update_option($this->opt_logs, $logs);
    }

    // =========================================================================
    // ADMIN UI
    // =========================================================================

    public function add_admin_menu() {
        add_menu_page(
            'Drip Campaigns',
            'Drip Campaigns',
            'manage_options',
            'drip-aisensy',
            [$this, 'render_admin_page'],
            'dashicons-megaphone',
            31
        );
    }

    public function handle_admin_actions() {
        // Add mapping
        if (isset($_POST['drip_add_mapping']) && wp_verify_nonce($_POST['_wpnonce'], 'drip_add_mapping')) {
            $note_title = sanitize_text_field($_POST['note_title'] ?? '');
            $campaign   = sanitize_text_field($_POST['campaign_name'] ?? '');
            $params     = isset($_POST['template_params']) ? array_map('sanitize_text_field', (array) $_POST['template_params']) : [];

            // Validate params against allowed list
            $params = array_values(array_filter($params, function($p) {
                return array_key_exists($p, $this->available_params);
            }));

            if (!empty($note_title) && !empty($campaign)) {
                $mappings = $this->get_mappings();
                $mappings[$note_title] = [
                    'campaign' => $campaign,
                    'params'   => $params,
                ];
                update_option($this->opt_mappings, $mappings);

                $param_labels = array_map(function($p) { return $this->available_params[$p] ?? $p; }, $params);
                add_settings_error('drip_messages', 'mapping_added',
                    'Mapping added: ' . $note_title . ' → ' . $campaign . ' | Params: ' . (empty($param_labels) ? 'None' : implode(', ', $param_labels)),
                    'success'
                );
            } else {
                add_settings_error('drip_messages', 'mapping_error', 'Note Title and Campaign Name are required.', 'error');
            }
        }

        // Delete mapping
        if (isset($_POST['drip_delete_mapping']) && wp_verify_nonce($_POST['_wpnonce'], 'drip_delete_mapping')) {
            $delete_key = sanitize_text_field($_POST['delete_key'] ?? '');
            if (!empty($delete_key)) {
                $mappings = $this->get_mappings();
                unset($mappings[$delete_key]);
                update_option($this->opt_mappings, $mappings);
                add_settings_error('drip_messages', 'mapping_deleted', 'Mapping deleted: ' . $delete_key, 'success');
            }
        }

        // Clear logs
        if (isset($_POST['drip_clear_logs']) && wp_verify_nonce($_POST['_wpnonce'], 'drip_clear_logs')) {
            delete_option($this->opt_logs);
            add_settings_error('drip_messages', 'logs_cleared', 'Logs cleared.', 'success');
        }

        // Reset note pointer
        if (isset($_POST['drip_reset_pointer']) && wp_verify_nonce($_POST['_wpnonce'], 'drip_reset_pointer')) {
            global $wpdb;
            $notes_table = $wpdb->prefix . 'fc_subscriber_notes';
            $max_id = (int) $wpdb->get_var("SELECT MAX(id) FROM {$notes_table}");
            update_option($this->opt_last_check, $max_id ?: 0);
            add_settings_error('drip_messages', 'pointer_reset', 'Note pointer reset to ID ' . $max_id . '. Future notes will be tracked from here.', 'success');
        }

        // Manual cron trigger
        if (isset($_POST['drip_run_now']) && wp_verify_nonce($_POST['_wpnonce'], 'drip_run_now')) {
            $this->check_new_notes();
            add_settings_error('drip_messages', 'cron_run', 'Manual check completed. See logs below.', 'success');
        }
    }

    public function render_admin_page() {
        $mappings    = $this->get_mappings();
        $logs        = get_option($this->opt_logs, []);
        $last_id     = get_option($this->opt_last_check, 0);
        $next_cron   = wp_next_scheduled('drip_aisensy_check_notes');
        $cron_status = $next_cron ? 'Scheduled — next run: ' . date('Y-m-d H:i:s', $next_cron + (get_option('gmt_offset', 0) * 3600)) : 'Not scheduled';
        ?>
        <div class="wrap">
            <h1 style="display:flex;align-items:center;gap:10px;">
                <span class="dashicons dashicons-megaphone" style="font-size:30px;width:30px;height:30px;"></span>
                Drip Campaign — FluentCRM + AiSensy <span style="font-size:13px;color:#999;font-weight:normal;">v1.1</span>
            </h1>

            <?php settings_errors('drip_messages'); ?>

            <!-- How it works -->
            <div class="card" style="max-width:900px;padding:20px;margin-top:20px;background:#e8f5e9;border-left:4px solid #4caf50;">
                <h2 style="margin-top:0;">📋 How It Works</h2>
                <ol style="margin-bottom:0;">
                    <li>Your FluentCRM automation reaches an <strong>"Add Note"</strong> step</li>
                    <li>Every 30 seconds, this plugin checks for new notes</li>
                    <li>If the note title matches a mapping below, the AiSensy WhatsApp campaign fires with your configured template params</li>
                    <li>A log note (prefixed <code>[DRIP-LOG]</code>) is added to the contact — these are always ignored</li>
                </ol>
            </div>

            <!-- Status -->
            <div class="card" style="max-width:900px;padding:20px;margin-top:20px;">
                <h2 style="margin-top:0;">⚙️ Status</h2>
                <table class="form-table">
                    <tr><th>Cron Job</th><td><?php echo esc_html($cron_status); ?></td></tr>
                    <tr><th>Last Processed Note ID</th><td><code><?php echo esc_html($last_id); ?></code></td></tr>
                    <tr><th>Active Mappings</th><td><strong><?php echo count($mappings); ?></strong></td></tr>
                </table>
                <div style="display:flex;gap:10px;margin-top:10px;">
                    <form method="post" style="display:inline;">
                        <?php wp_nonce_field('drip_run_now'); ?>
                        <input type="hidden" name="drip_run_now" value="1">
                        <button type="submit" class="button button-primary">▶ Run Check Now</button>
                    </form>
                    <form method="post" style="display:inline;">
                        <?php wp_nonce_field('drip_reset_pointer'); ?>
                        <input type="hidden" name="drip_reset_pointer" value="1">
                        <button type="submit" class="button" onclick="return confirm('This will skip all existing notes and only track new ones. Continue?');">🔄 Reset Note Pointer</button>
                    </form>
                </div>
            </div>

            <!-- Add Mapping -->
            <div class="card" style="max-width:900px;padding:20px;margin-top:20px;">
                <h2 style="margin-top:0;">➕ Add New Mapping</h2>
                <form method="post">
                    <?php wp_nonce_field('drip_add_mapping'); ?>
                    <table class="form-table">
                        <tr>
                            <th><label for="note_title">FluentCRM Note Title</label></th>
                            <td>
                                <input type="text" id="note_title" name="note_title" class="regular-text" placeholder="e.g. SCFHS_Email_day0" required>
                                <p class="description">Must match the exact title in your automation's "Add Note" step (case-sensitive).</p>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="campaign_name">AiSensy Campaign Name</label></th>
                            <td>
                                <input type="text" id="campaign_name" name="campaign_name" class="regular-text" placeholder="e.g. SCFHS_WA_day0" required>
                                <p class="description">The exact campaign name in AiSensy.</p>
                            </td>
                        </tr>
                        <tr>
                            <th>Template Parameters</th>
                            <td>
                                <fieldset>
                                    <p class="description" style="margin-bottom:10px;">
                                        Select which contact fields to send as template params (in order).<br>
                                        These map to <code>{{1}}</code>, <code>{{2}}</code>, etc. in your AiSensy template.<br>
                                        Leave all unchecked if your template has no dynamic params.
                                    </p>
                                    <?php foreach ($this->available_params as $key => $label): ?>
                                        <label style="display:block;margin-bottom:8px;padding:6px 10px;background:#f9f9f9;border:1px solid #eee;border-radius:4px;">
                                            <input type="checkbox" name="template_params[]" value="<?php echo esc_attr($key); ?>"
                                                <?php echo ($key === 'first_name') ? 'checked' : ''; ?>>
                                            <strong><?php echo esc_html($label); ?></strong>
                                            <code style="color:#666;margin-left:6px;font-size:12px;"><?php echo esc_html($key); ?></code>
                                        </label>
                                    <?php endforeach; ?>
                                    <p class="description" style="margin-top:10px;color:#b45309;background:#fff8ee;padding:8px 12px;border-radius:4px;border:1px solid #fde68a;">
                                        ⚠️ <strong>Order matters:</strong> First checked = <code>{{1}}</code>, second = <code>{{2}}</code>, etc.
                                    </p>
                                </fieldset>
                            </td>
                        </tr>
                    </table>
                    <p>
                        <button type="submit" name="drip_add_mapping" value="1" class="button button-primary" style="padding:4px 20px;">Add Mapping</button>
                    </p>
                </form>
            </div>

            <!-- Current Mappings -->
            <div class="card" style="max-width:900px;padding:20px;margin-top:20px;">
                <h2 style="margin-top:0;">🗺️ Active Mappings</h2>
                <?php if (empty($mappings)): ?>
                    <p style="color:#999;">No mappings configured yet. Add one above.</p>
                <?php else: ?>
                    <table class="widefat striped">
                        <thead>
                            <tr>
                                <th>FluentCRM Note Title</th>
                                <th>AiSensy Campaign</th>
                                <th>Template Params</th>
                                <th>Media</th>
                                <th style="width:80px;">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($mappings as $note_title => $mapping):
                                if (is_array($mapping)) {
                                    $campaign = $mapping['campaign'] ?? '';
                                    $params   = $mapping['params'] ?? [];
                                } else {
                                    // Backward compat with old string format
                                    $campaign = $mapping;
                                    $params   = ['first_name'];
                                }

                                if (empty($params)) {
                                    $params_display = '<em style="color:#999;">None</em>';
                                } else {
                                    $param_parts = [];
                                    foreach ($params as $i => $p) {
                                        $label = $this->available_params[$p] ?? $p;
                                        $param_parts[] = '<code style="background:#eef;padding:2px 6px;border-radius:3px;">{{' . ($i + 1) . '}}</code> = <strong>' . esc_html($label) . '</strong>';
                                    }
                                    $params_display = implode('<br>', $param_parts);
                                }
                            ?>
                                <tr>
                                    <td><code style="background:#f0f7ff;padding:3px 8px;border-radius:3px;"><?php echo esc_html($note_title); ?></code></td>
                                    <td><code style="background:#f0fff0;padding:3px 8px;border-radius:3px;"><?php echo esc_html($campaign); ?></code></td>
                                    <td><?php echo $params_display; ?></td>
                                    <td>Text only</td>
                                    <td>
                                        <form method="post" style="display:inline;">
                                            <?php wp_nonce_field('drip_delete_mapping'); ?>
                                            <input type="hidden" name="delete_key" value="<?php echo esc_attr($note_title); ?>">
                                            <button type="submit" name="drip_delete_mapping" value="1" class="button button-small" style="color:#a00;" onclick="return confirm('Delete mapping: <?php echo esc_js($note_title); ?>?');">Delete</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>

            <!-- Logs -->
            <div class="card" style="max-width:900px;padding:20px;margin-top:20px;">
                <h2 style="margin-top:0;">📜 Activity Logs</h2>
                <?php if (empty($logs)): ?>
                    <p style="color:#999;">No activity yet.</p>
                <?php else: ?>
                    <div style="max-height:450px;overflow-y:auto;border:1px solid #ddd;border-radius:4px;">
                        <table class="widefat striped" style="margin:0;">
                            <thead>
                                <tr>
                                    <th style="width:160px;">Time</th>
                                    <th>Message</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach (array_reverse(array_slice($logs, -100)) as $log): ?>
                                    <tr>
                                        <td><code style="font-size:12px;"><?php echo esc_html($log['time']); ?></code></td>
                                        <td><?php
                                            $msg = esc_html($log['message']);
                                            if (strpos($msg, '✅') !== false || strpos($msg, 'SENT') !== false) {
                                                echo '<span style="color:#2e7d32;">' . $msg . '</span>';
                                            } elseif (strpos($msg, '❌') !== false || strpos($msg, 'ERROR') !== false || strpos($msg, 'FAILED') !== false) {
                                                echo '<span style="color:#c62828;">' . $msg . '</span>';
                                            } elseif (strpos($msg, 'SKIP') !== false) {
                                                echo '<span style="color:#ef6c00;">' . $msg . '</span>';
                                            } elseif (strpos($msg, 'SENDING') !== false) {
                                                echo '<span style="color:#1565c0;">' . $msg . '</span>';
                                            } else {
                                                echo $msg;
                                            }
                                        ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <form method="post" style="margin-top:10px;">
                        <?php wp_nonce_field('drip_clear_logs'); ?>
                        <input type="hidden" name="drip_clear_logs" value="1">
                        <button type="submit" class="button">Clear Logs</button>
                    </form>
                <?php endif; ?>
            </div>

            <!-- Testing -->
            <div class="card" style="max-width:900px;padding:20px;margin-top:20px;background:#fff3e0;border-left:4px solid #ff9800;">
                <h2 style="margin-top:0;">🧪 Testing</h2>
                <ol>
                    <li>Add a mapping above (e.g. <code>SCFHS_Email_day0</code> → <code>SCFHS_WA_day0</code> with First Name param)</li>
                    <li>In FluentCRM, open a contact with a valid phone number</li>
                    <li>Add a note with the exact title: <code>SCFHS_Email_day0</code></li>
                    <li>Click <strong>"▶ Run Check Now"</strong> above (or wait up to 1 minute for cron)</li>
                    <li>Check the logs — you should see SENDING → SENT entries with the params used</li>
                </ol>
                <p><strong>Tip:</strong> Notes created by this plugin start with <code>[DRIP-LOG]</code> and are always ignored — no infinite loops.</p>
            </div>

        </div>
        <?php
    }
}

register_deactivation_hook(__FILE__, function() {
    wp_clear_scheduled_hook('drip_aisensy_check_notes');
});

new Drip_FluentCRM_AiSensy();