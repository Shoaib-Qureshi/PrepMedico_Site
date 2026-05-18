<?php
/**
 * Plugin Name: FluentCRM AiSensy Integration
 * Description: Syncs FluentCRM contacts to AiSensy and logs WhatsApp activities back to FluentCRM. Fully manageable from the backend with per-campaign AiSensy tag control.
 * Version: 3.1.0
 * Author: Shoaib Qureshi - Tier2 Digital
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

class FluentCRM_AiSensy_Integration {

    // AiSensy API Configuration
    private $aisensy_api_key = 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJpZCI6IjY5MzY2ZTgwNGEyMTU1MGQ1MGUyNjI1NiIsIm5hbWUiOiJQcmVwTWVkaWNvIEx0ZCIsImFwcE5hbWUiOiJBaVNlbnN5IiwiY2xpZW50SWQiOiI2OTM2NmU4MDRhMjE1NTBkNTBlMjYyNTEiLCJhY3RpdmVQbGFuIjoiRlJFRV9GT1JFVkVSIiwiaWF0IjoxNzY1MTc0OTEyfQ.PAB56Bbn5XxTtRf5xRb5A8MLanjW5U2BgABdH5zLELU';
    
    private $aisensy_api_url = 'https://backend.aisensy.com/campaign/t1/api/v2';
    
    // Option keys used to store dynamic mappings in wp_options
    const OPT_CAMPAIGN_MAPPING = 'fluentcrm_aisensy_campaign_mapping';
    const OPT_SETTINGS         = 'fluentcrm_aisensy_settings';
    
    // Default campaign mapping
    // NEW in 3.1: each campaign has its own 'aisensy_tags' array — these are the ONLY tags
    // sent to AiSensy when this campaign fires.
    private $default_campaign_mapping = [
        'frcophth-part1' => [
            'campaign'     => 'FRCOphth_Part1_M1',
            'image'        => 'https://staging.prepmedico.com/wp-content/uploads/2025/04/2150801445.jpg',
            'has_params'   => true,
            'aisensy_tags' => ['frcophth_part1_leads']
        ],
        'frcophth-part2' => [
            'campaign'     => 'FRCOphth_Part2_M1',
            'image'        => 'https://staging.prepmedico.com/wp-content/uploads/2025/04/2150801445.jpg',
            'has_params'   => true,
            'aisensy_tags' => ['frcophth_part2_leads']
        ],
        'scfhs_meta_leads' => [
            'campaign'     => 'SCFHS_Gen_Surgery_M1',
            'image'        => 'https://staging.prepmedico.com/wp-content/uploads/2023/06/5f3a7748a1c18a34aa6d811a18276b90-scaled.jpg',
            'has_params'   => true,
            'aisensy_tags' => ['scfhs_meta_leads']
        ],
        'frcs_vascular_leads' => [
            'campaign'     => 'FRCS_Vasc_Surgery_M1_new',
            'image'        => 'https://staging.prepmedico.com/wp-content/uploads/2024/12/Untitled-design-12.jpg',
            'has_params'   => true,
            'aisensy_tags' => ['frcs_vascular_leads']
        ],
        'frcophth_webinar_3rd_may' => [
            'campaign'     => 'FRCOphth_webinar_3rd_may',
            'has_params'   => false,
            'aisensy_tags' => ['frcophth_webinar_leads']
        ],
        'frcs_gen_surgery_leads' => [
            'campaign'     => 'FRCS_Gen_Surgery_M1',
            'image'        => 'https://staging.prepmedico.com/wp-content/uploads/2025/04/image-1.jpg',
            'has_params'   => true,
            'aisensy_tags' => ['frcs_gen_surgery_leads']
        ]
    ];

    // Default settings
    private $default_settings = [
        'ignored_tags' => ['woocommerce'],
        'customer_tag' => 'customer'
    ];
    
    // Track sent messages to prevent duplicates (in same request)
    private $sent_messages = [];

    public function __construct() {
        add_action('fluentcrm_contact_created', [$this, 'handle_contact_created'], 10, 1);
        add_action('fluentcrm_contact_added_to_tags', [$this, 'handle_tag_added'], 10, 2);
        add_action('rest_api_init', [$this, 'register_aisensy_webhook']);
        add_action('admin_menu', [$this, 'add_admin_menu']);
        add_action('admin_init', [$this, 'handle_form_submissions']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_assets']);
        
        register_activation_hook(__FILE__, [$this, 'seed_defaults']);
        $this->maybe_seed_defaults();
    }

    public function seed_defaults() {
        if (get_option(self::OPT_CAMPAIGN_MAPPING) === false) {
            update_option(self::OPT_CAMPAIGN_MAPPING, $this->default_campaign_mapping);
        }
        if (get_option(self::OPT_SETTINGS) === false) {
            update_option(self::OPT_SETTINGS, $this->default_settings);
        }
    }

    private function maybe_seed_defaults() {
        if (get_option(self::OPT_CAMPAIGN_MAPPING) === false) {
            update_option(self::OPT_CAMPAIGN_MAPPING, $this->default_campaign_mapping);
        }
        if (get_option(self::OPT_SETTINGS) === false) {
            update_option(self::OPT_SETTINGS, $this->default_settings);
        }
    }

    private function get_campaign_mapping() {
        $mapping = get_option(self::OPT_CAMPAIGN_MAPPING, []);
        return is_array($mapping) ? $mapping : [];
    }

    private function get_settings() {
        $settings = get_option(self::OPT_SETTINGS, $this->default_settings);
        return wp_parse_args($settings, $this->default_settings);
    }

    /**
     * Handle when a new contact is created
     */
    public function handle_contact_created($contact) {
        $this->log_activity('DEBUG: Contact created event triggered for: ' . $contact->email);
        
        $contact_tags     = $this->get_contact_tags($contact);
        $campaign_mapping = $this->get_campaign_mapping();
        $settings         = $this->get_settings();
        $ignored_tags     = array_map('strtolower', (array) $settings['ignored_tags']);
        
        foreach ($contact_tags as $tag) {
            $tag_lower = strtolower(trim($tag));
            
            if (in_array($tag_lower, $ignored_tags)) {
                continue;
            }
            
            if (isset($campaign_mapping[$tag_lower])) {
                $this->send_campaign_for_tag($contact, $tag_lower);
                break;
            }
        }
    }

    /**
     * Handle when tag is added to a contact
     */
    public function handle_tag_added($tag_ids, $contact) {
        $this->log_activity('DEBUG: Tag added event triggered for contact: ' . $contact->email . ' with tag IDs: ' . implode(', ', $tag_ids));
        
        $new_tag_slugs    = $this->get_tag_slugs_by_ids($tag_ids);
        $campaign_mapping = $this->get_campaign_mapping();
        $settings         = $this->get_settings();
        $ignored_tags     = array_map('strtolower', (array) $settings['ignored_tags']);
        
        $this->log_activity('DEBUG: Newly added tag slugs: ' . implode(', ', $new_tag_slugs));
        
        foreach ($new_tag_slugs as $tag_slug) {
            $tag_lower = strtolower(trim($tag_slug));
            
            if (in_array($tag_lower, $ignored_tags)) {
                $this->log_activity('DEBUG: Skipping ignored tag: ' . $tag_lower);
                continue;
            }
            
            if (isset($campaign_mapping[$tag_lower])) {
                $this->log_activity('DEBUG: Found campaign mapping for new tag: ' . $tag_lower);
                $this->send_campaign_for_tag($contact, $tag_lower);
            } else {
                $this->log_activity('DEBUG: No campaign mapping for tag: ' . $tag_lower);
            }
        }
    }

    private function get_tag_slugs_by_ids($tag_ids) {
        $slugs = [];
        if (empty($tag_ids)) {
            return $slugs;
        }
        
        global $wpdb;
        $tags_table = $wpdb->prefix . 'fc_tags';
        
        if (!is_array($tag_ids)) {
            $tag_ids = [$tag_ids];
        }
        
        $placeholders = implode(',', array_fill(0, count($tag_ids), '%d'));
        
        $results = $wpdb->get_results($wpdb->prepare(
            "SELECT slug, title FROM {$tags_table} WHERE id IN ({$placeholders})",
            ...$tag_ids
        ));
        
        if ($results) {
            foreach ($results as $tag) {
                $slugs[] = $tag->slug ?: $tag->title;
            }
        }
        
        return $slugs;
    }

    /**
     * Send campaign for a specific tag
     */
    private function send_campaign_for_tag($contact, $tag_slug) {
        $contact_id       = $contact->id ?? 0;
        $email            = $contact->email ?? 'unknown';
        $campaign_mapping = $this->get_campaign_mapping();
        $settings         = $this->get_settings();
        $customer_tag     = $settings['customer_tag'];
        
        $all_contact_tags = $this->get_contact_tags($contact);
        $has_customer_tag = $this->contact_has_tag($all_contact_tags, $customer_tag);
        
        if ($has_customer_tag) {
            $this->log_activity('Skip: Contact ' . $email . ' has "' . $customer_tag . '" tag - blocking standard campaigns');
            
            $note_description = 
                "⏸️ <strong>Campaign Blocked</strong><br><br>" .
                "<strong>📋 Requested Campaign:</strong> " . ($campaign_mapping[$tag_slug]['campaign'] ?? 'Unknown') . "<br>" .
                "<strong>🏷️ Trigger Tag:</strong> " . $tag_slug . "<br>" .
                "<strong>🚫 Reason:</strong> Contact has '" . $customer_tag . "' tag - standard campaigns blocked<br>" .
                "<strong>🕐 Time:</strong> " . current_time('Y-m-d H:i:s');
            
            $this->add_fluentcrm_note(
                $contact->id,
                '🚫 Campaign Blocked: Customer Tag',
                $note_description,
                true
            );
            
            return;
        }
        
        $campaign_config = $campaign_mapping[$tag_slug] ?? null;
        
        if (!$campaign_config) {
            $this->log_activity('ERROR: No campaign config found for tag: ' . $tag_slug);
            return;
        }
        
        $campaign_name = $campaign_config['campaign'];
        $unique_key    = $contact_id . '_' . $campaign_name;
        
        if (isset($this->sent_messages[$unique_key])) {
            $this->log_activity('Skip: Already sent campaign ' . $campaign_name . ' to contact ID ' . $contact_id . ' in this request');
            return;
        }
        
        $recent_send_key = 'aisensy_send_' . $contact_id . '_' . sanitize_key($campaign_name);
        $last_send_time  = get_transient($recent_send_key);
        if ($last_send_time && (time() - $last_send_time) < 60) {
            $this->log_activity('Skip: Campaign ' . $campaign_name . ' already sent to contact ID ' . $contact_id . ' within last 60 seconds');
            return;
        }
        
        $this->log_activity('DEBUG: Processing contact - Phone: ' . ($contact->phone ?? 'NULL') . ', Email: ' . $email . ', Tag: ' . $tag_slug);
        
        $phone      = $this->format_phone_number($contact->phone ?? '');
        $first_name = $contact->first_name ?: 'user';
        $last_name  = $contact->last_name ?: '';
        $full_name  = trim($first_name . ' ' . $last_name);
        
        if (empty($phone)) {
            $this->log_activity('Skip: No phone number for contact ' . $email);
            return;
        }
        
        $this->log_activity('DEBUG: Sending campaign: ' . $campaign_name . ' for tag: ' . $tag_slug . ' to contact ' . $email);

        // Determine templateParams
        $has_params      = isset($campaign_config['has_params']) ? (bool) $campaign_config['has_params'] : true;
        $template_params = $has_params ? [$first_name] : [];
        
        $this->log_activity('DEBUG: Campaign has_params = ' . ($has_params ? 'true' : 'false') . ', templateParams = ' . json_encode($template_params));

        // NEW v3.1: Use ONLY the AiSensy tags defined for this specific campaign
        $aisensy_tags = isset($campaign_config['aisensy_tags']) && is_array($campaign_config['aisensy_tags'])
            ? array_values(array_filter($campaign_config['aisensy_tags']))
            : [];
        
        $this->log_activity('DEBUG: AiSensy tags for this campaign: ' . (empty($aisensy_tags) ? '(none)' : implode(', ', $aisensy_tags)));

        $payload = [
            'apiKey'         => $this->aisensy_api_key,
            'campaignName'   => $campaign_name,
            'destination'    => $phone,
            'userName'       => $full_name,
            'templateParams' => $template_params,
            'source'         => 'FluentCRM',
            'tags'           => $aisensy_tags,
            'buttons'        => [],
            'carouselCards'  => [],
            'location'       => new stdClass(),
            'attributes'     => [
                'email'      => $email,
                'first_name' => $first_name,
                'last_name'  => $last_name,
                'source'     => 'FluentCRM'
            ],
            'paramsFallbackValue' => [
                'FirstName' => 'user'
            ]
        ];

        if (!empty($campaign_config['image'])) {
            $payload['media'] = [
                'url'      => $campaign_config['image'],
                'filename' => 'prepmedico_course'
            ];
            $this->log_activity('DEBUG: Media attached: ' . $campaign_config['image']);
        } else {
            $this->log_activity('DEBUG: No media for this campaign');
        }

        $this->log_activity('DEBUG: Sending to AiSensy - Campaign: ' . $campaign_name . ', Destination: ' . $phone . ', Name: ' . $first_name . ', Trigger Tag: ' . $tag_slug . ', AiSensy Tags: ' . implode(', ', $aisensy_tags));

        $response = $this->send_to_aisensy($payload);
        
        if ($response['success']) {
            $this->sent_messages[$unique_key] = true;
            set_transient($recent_send_key, time(), 300);
            
            $note_description = 
                "✅ <strong>Message Sent Successfully</strong><br><br>" .
                "<strong>📋 Campaign:</strong> " . $campaign_name . "<br>" .
                "<strong>🏷️ Trigger Tag (FluentCRM):</strong> " . $tag_slug . "<br>" .
                "<strong>🏷️ AiSensy Tags Applied:</strong> " . (empty($aisensy_tags) ? '(none)' : implode(', ', $aisensy_tags)) . "<br>" .
                "<strong>📞 Recipient:</strong> " . $phone . "<br>" .
                "<strong>👤 Name:</strong> " . $first_name . "<br>" .
                "<strong>🔧 Params:</strong> " . ($has_params ? '[' . $first_name . ']' : '[] (no params)') . "<br>" .
                "<strong>🆔 Message ID:</strong> " . $response['message_id'] . "<br>" .
                "<strong>🕐 Sent at:</strong> " . current_time('Y-m-d H:i:s');
            
            $this->add_fluentcrm_note(
                $contact->id,
                '📱 WhatsApp Sent: ' . $campaign_name,
                $note_description,
                true
            );
            $this->log_activity('SUCCESS: Sent campaign ' . $campaign_name . ' (tag: ' . $tag_slug . ') to ' . $email . '. Message ID: ' . $response['message_id']);
        } else {
            $note_description = 
                "❌ <strong>Message Failed</strong><br><br>" .
                "<strong>📋 Campaign:</strong> " . $campaign_name . "<br>" .
                "<strong>🏷️ Trigger Tag:</strong> " . $tag_slug . "<br>" .
                "<strong>📞 Recipient:</strong> " . $phone . "<br>" .
                "<strong>⚠️ Error:</strong> " . $response['error'] . "<br>" .
                "<strong>🕐 Time:</strong> " . current_time('Y-m-d H:i:s');
            
            $this->add_fluentcrm_note(
                $contact->id,
                '❌ WhatsApp Failed: ' . $campaign_name,
                $note_description,
                true
            );
            $this->log_activity('ERROR: Failed to send campaign ' . $campaign_name . ' (tag: ' . $tag_slug . ') to ' . $email . '. Error: ' . $response['error']);
        }
    }

    private function contact_has_tag($contact_tags, $search_tag) {
        $search_tag_lower = strtolower(trim($search_tag));
        
        foreach ($contact_tags as $tag) {
            if (strtolower(trim($tag)) === $search_tag_lower) {
                return true;
            }
        }
        
        return false;
    }

    private function get_contact_tags($contact) {
        $tags = [];
        
        if (method_exists($contact, 'tags') && $contact->tags) {
            foreach ($contact->tags as $tag) {
                if (is_object($tag)) {
                    $tags[] = $tag->slug ?? $tag->title ?? '';
                } elseif (is_array($tag)) {
                    $tags[] = $tag['slug'] ?? $tag['title'] ?? '';
                }
            }
        }
        
        if (empty($tags)) {
            global $wpdb;
            $pivot_table = $wpdb->prefix . 'fc_subscriber_pivot';
            $tags_table  = $wpdb->prefix . 'fc_tags';
            
            $results = $wpdb->get_results($wpdb->prepare(
                "SELECT t.slug, t.title FROM {$tags_table} t 
                INNER JOIN {$pivot_table} p ON t.id = p.object_id 
                WHERE p.subscriber_id = %d AND p.object_type = 'FluentCrm\\App\\Models\\Tag'",
                $contact->id
            ));
            
            if ($results) {
                foreach ($results as $tag) {
                    $tags[] = $tag->slug ?: $tag->title;
                }
            }
        }
        
        if (empty($tags) && function_exists('FluentCrmApi')) {
            try {
                $contact_with_tags = FluentCrmApi('contacts')->getContact($contact->id);
                if ($contact_with_tags && isset($contact_with_tags->tags)) {
                    foreach ($contact_with_tags->tags as $tag) {
                        $tags[] = is_object($tag) ? ($tag->slug ?? $tag->title) : $tag;
                    }
                }
            } catch (Exception $e) {
                $this->log_activity('DEBUG: Error getting tags via API: ' . $e->getMessage());
            }
        }
        
        return array_filter($tags);
    }

    private function send_to_aisensy($payload) {
        $response = wp_remote_post($this->aisensy_api_url, [
            'headers' => [
                'Content-Type' => 'application/json',
            ],
            'body'    => json_encode($payload),
            'timeout' => 30,
        ]);

        if (is_wp_error($response)) {
            return [
                'success' => false,
                'error'   => 'WP Error: ' . $response->get_error_message()
            ];
        }

        $response_code = wp_remote_retrieve_response_code($response);
        $body_raw      = wp_remote_retrieve_body($response);
        $body          = json_decode($body_raw, true);
        
        $this->log_activity('DEBUG: AiSensy Response Code: ' . $response_code . ', Body: ' . $body_raw);
        
        if (isset($body['success']) && $body['success'] === 'true') {
            return [
                'success'    => true,
                'message_id' => $body['submitted_message_id'] ?? 'N/A'
            ];
        }

        $error_message = 'Unknown error';
        if (isset($body['error'])) {
            $error_message = $body['error'];
        } elseif (isset($body['message'])) {
            $error_message = $body['message'];
        } elseif (isset($body['msg'])) {
            $error_message = $body['msg'];
        } elseif (!empty($body_raw)) {
            $error_message = $body_raw;
        }

        return [
            'success' => false,
            'error'   => $error_message
        ];
    }

    private function format_phone_number($phone) {
        if (empty($phone)) {
            return '';
        }
        
        $phone = preg_replace('/[^0-9+]/', '', $phone);
        
        if (strpos($phone, '+') !== 0 && strlen($phone) >= 10) {
            if (strpos($phone, '0') === 0) {
                $phone = '+44' . substr($phone, 1);
            } else {
                $phone = '+' . $phone;
            }
        }
        
        return $phone;
    }

    private function add_fluentcrm_note($contact_id, $title, $description, $is_html = false) {
        global $wpdb;
        $table = $wpdb->prefix . 'fc_subscriber_notes';
        
        if ($wpdb->get_var("SHOW TABLES LIKE '$table'") === $table) {
            if ($is_html) {
                $formatted_description = '<div style="line-height: 1.6;">' . $description . '</div>';
            } else {
                $formatted_description = '<p>' . nl2br(esc_html($description)) . '</p>';
            }
            
            $result = $wpdb->insert(
                $table,
                [
                    'subscriber_id' => $contact_id,
                    'parent_id'     => null,
                    'created_by'    => get_current_user_id() ?: 1,
                    'status'        => 'open',
                    'type'          => 'note',
                    'title'         => $title,
                    'description'   => $formatted_description,
                    'created_at'    => current_time('mysql'),
                    'updated_at'    => current_time('mysql')
                ],
                ['%d', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s']
            );
            
            if ($result) {
                $this->log_activity('Note added successfully for contact ID: ' . $contact_id);
            } else {
                $this->log_activity('Note insert failed: ' . $wpdb->last_error);
            }
        }
    }

    public function register_aisensy_webhook() {
        register_rest_route('fluentcrm-aisensy/v1', '/webhook', [
            'methods'             => 'POST',
            'callback'            => [$this, 'handle_aisensy_webhook'],
            'permission_callback' => '__return_true'
        ]);
    }

    public function handle_aisensy_webhook($request) {
        $data = $request->get_json_params();
        
        $this->log_activity('AiSensy Webhook Received: ' . json_encode($data));
        
        $phone      = $data['destination'] ?? $data['phone'] ?? $data['to'] ?? '';
        $status     = $data['status'] ?? $data['event'] ?? 'unknown';
        $message_id = $data['messageId'] ?? $data['message_id'] ?? 'N/A';
        
        if (empty($phone)) {
            return new WP_REST_Response(['status' => 'error', 'message' => 'No phone number'], 400);
        }

        $contact = $this->find_contact_by_phone($phone);
        
        if ($contact) {
            $this->add_fluentcrm_note(
                $contact->id,
                'WhatsApp: ' . ucfirst($status),
                "Status: {$status}\nMessage ID: {$message_id}\nTime: " . current_time('mysql')
            );
            
            $this->log_activity("Webhook: Updated contact {$contact->email} with status: {$status}");
        } else {
            $this->log_activity("Webhook: No contact found for phone: {$phone}");
        }

        return new WP_REST_Response(['status' => 'success'], 200);
    }

    private function find_contact_by_phone($phone) {
        if (!function_exists('FluentCrmApi')) {
            return null;
        }

        $clean_phone    = preg_replace('/[^0-9]/', '', $phone);
        $last_10_digits = substr($clean_phone, -10);

        global $wpdb;
        $table = $wpdb->prefix . 'fc_subscribers';
        
        $contact_id = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$table} WHERE REPLACE(REPLACE(REPLACE(phone, '+', ''), ' ', ''), '-', '') LIKE %s LIMIT 1",
            '%' . $last_10_digits
        ));

        if ($contact_id) {
            return FluentCrmApi('contacts')->getContact($contact_id);
        }

        return null;
    }

    // ==========================================================================
    // ADMIN UI
    // ==========================================================================

    public function enqueue_admin_assets($hook) {
        if (strpos($hook, 'fluentcrm-aisensy') === false) {
            return;
        }
        $css = '
            .aisensy-wrap .button-danger{background:#dc3232 !important;border-color:#dc3232 !important;color:#fff !important;text-shadow:none !important;}
            .aisensy-wrap .button-danger:hover{background:#a00 !important;border-color:#a00 !important;}
            .aisensy-wrap .card{max-width:1100px;padding:20px;margin-top:20px;}
            .aisensy-wrap .form-row{margin-bottom:14px;}
            .aisensy-wrap .form-row label{display:block;font-weight:600;margin-bottom:6px;}
            .aisensy-wrap .form-row input[type=text],.aisensy-wrap .form-row input[type=url]{width:100%;max-width:500px;}
            .aisensy-wrap .status-chip{display:inline-block;padding:3px 10px;border-radius:12px;font-size:12px;font-weight:600;margin:2px 2px;}
            .aisensy-wrap .status-active{background:#d4edda;color:#155724;}
            .aisensy-wrap .status-optional{background:#fff3cd;color:#856404;}
            .aisensy-wrap .tag-chip{background:#e3edf7;color:#2c5282;padding:3px 8px;border-radius:10px;font-size:11px;font-family:monospace;margin:1px;display:inline-block;}
            .aisensy-wrap .notice-inline{margin:15px 0;}
            .aisensy-wrap .actions-cell .button{margin-right:4px;}
        ';
        wp_register_style('aisensy-admin', false);
        wp_enqueue_style('aisensy-admin');
        wp_add_inline_style('aisensy-admin', $css);
    }

    public function add_admin_menu() {
        add_menu_page(
            'AiSensy Integration',
            'AiSensy Sync',
            'manage_options',
            'fluentcrm-aisensy',
            [$this, 'render_dashboard_page'],
            'dashicons-whatsapp',
            30
        );

        add_submenu_page('fluentcrm-aisensy', 'Dashboard', 'Dashboard', 'manage_options', 'fluentcrm-aisensy', [$this, 'render_dashboard_page']);
        add_submenu_page('fluentcrm-aisensy', 'Campaigns', 'Campaigns', 'manage_options', 'fluentcrm-aisensy-campaigns', [$this, 'render_campaigns_page']);
        add_submenu_page('fluentcrm-aisensy', 'Settings', 'Settings', 'manage_options', 'fluentcrm-aisensy-settings', [$this, 'render_settings_page']);
        add_submenu_page('fluentcrm-aisensy', 'Activity Logs', 'Activity Logs', 'manage_options', 'fluentcrm-aisensy-logs', [$this, 'render_logs_page']);
    }

    public function handle_form_submissions() {
        if (!current_user_can('manage_options')) {
            return;
        }
        if (!isset($_POST['aisensy_action'], $_POST['_aisensy_nonce'])) {
            return;
        }

        $action = sanitize_key($_POST['aisensy_action']);
        $nonce  = $_POST['_aisensy_nonce'];

        switch ($action) {
            case 'save_campaign':
                if (wp_verify_nonce($nonce, 'save_campaign')) {
                    $this->save_campaign_from_post();
                }
                break;
            case 'delete_campaign':
                if (wp_verify_nonce($nonce, 'delete_campaign')) {
                    $this->delete_campaign_from_post();
                }
                break;
            case 'save_settings':
                if (wp_verify_nonce($nonce, 'save_settings')) {
                    $this->save_settings_from_post();
                }
                break;
            case 'clear_logs':
                if (wp_verify_nonce($nonce, 'clear_logs')) {
                    delete_option('fluentcrm_aisensy_logs');
                    $this->redirect_with_notice('fluentcrm-aisensy-logs', 'logs_cleared');
                }
                break;
            case 'reset_defaults':
                if (wp_verify_nonce($nonce, 'reset_defaults')) {
                    update_option(self::OPT_CAMPAIGN_MAPPING, $this->default_campaign_mapping);
                    update_option(self::OPT_SETTINGS, $this->default_settings);
                    $this->redirect_with_notice('fluentcrm-aisensy-settings', 'defaults_restored');
                }
                break;
        }
    }

    private function save_campaign_from_post() {
        $original_slug  = isset($_POST['original_slug']) ? sanitize_text_field($_POST['original_slug']) : '';
        $slug           = isset($_POST['fluentcrm_slug']) ? strtolower(trim(sanitize_text_field($_POST['fluentcrm_slug']))) : '';
        $campaign_name  = isset($_POST['campaign_name']) ? sanitize_text_field($_POST['campaign_name']) : '';
        $image_url      = isset($_POST['image_url']) ? esc_url_raw(trim($_POST['image_url'])) : '';
        $has_params     = isset($_POST['has_params']) && $_POST['has_params'] === '1';
        $aisensy_tags_raw = isset($_POST['aisensy_tags']) ? sanitize_text_field($_POST['aisensy_tags']) : '';

        if (empty($slug) || empty($campaign_name)) {
            $this->redirect_with_notice('fluentcrm-aisensy-campaigns', 'missing_fields');
            return;
        }

        // Parse comma-separated AiSensy tags
        $aisensy_tags = array_filter(array_map('trim', explode(',', $aisensy_tags_raw)));
        $aisensy_tags = array_values(array_unique($aisensy_tags));

        $mapping = $this->get_campaign_mapping();

        if (!empty($original_slug) && $original_slug !== $slug && isset($mapping[$original_slug])) {
            unset($mapping[$original_slug]);
        }

        $entry = [
            'campaign'     => $campaign_name,
            'has_params'   => $has_params,
            'aisensy_tags' => $aisensy_tags
        ];
        if (!empty($image_url)) {
            $entry['image'] = $image_url;
        }

        $mapping[$slug] = $entry;
        update_option(self::OPT_CAMPAIGN_MAPPING, $mapping);

        $this->log_activity('ADMIN: Campaign saved - Slug: ' . $slug . ', Campaign: ' . $campaign_name . ', AiSensy Tags: ' . implode(', ', $aisensy_tags));
        $this->redirect_with_notice('fluentcrm-aisensy-campaigns', 'campaign_saved');
    }

    private function delete_campaign_from_post() {
        $slug = isset($_POST['slug']) ? sanitize_text_field($_POST['slug']) : '';
        if (empty($slug)) {
            return;
        }

        $mapping = $this->get_campaign_mapping();
        if (isset($mapping[$slug])) {
            unset($mapping[$slug]);
            update_option(self::OPT_CAMPAIGN_MAPPING, $mapping);
            $this->log_activity('ADMIN: Campaign deleted - Slug: ' . $slug);
        }

        $this->redirect_with_notice('fluentcrm-aisensy-campaigns', 'campaign_deleted');
    }

    private function save_settings_from_post() {
        $ignored_raw  = isset($_POST['ignored_tags']) ? sanitize_textarea_field($_POST['ignored_tags']) : '';
        $customer_tag = isset($_POST['customer_tag']) ? strtolower(trim(sanitize_text_field($_POST['customer_tag']))) : 'customer';

        $ignored_tags = array_filter(array_map('trim', explode(',', strtolower($ignored_raw))));

        update_option(self::OPT_SETTINGS, [
            'ignored_tags' => array_values($ignored_tags),
            'customer_tag' => $customer_tag
        ]);

        $this->log_activity('ADMIN: Settings updated');
        $this->redirect_with_notice('fluentcrm-aisensy-settings', 'settings_saved');
    }

    private function redirect_with_notice($page, $notice) {
        wp_safe_redirect(add_query_arg([
            'page'   => $page,
            'notice' => $notice
        ], admin_url('admin.php')));
        exit;
    }

    private function render_admin_notice() {
        if (!isset($_GET['notice'])) {
            return;
        }

        $notices = [
            'campaign_saved'    => ['success', 'Campaign saved successfully.'],
            'campaign_deleted'  => ['success', 'Campaign deleted.'],
            'settings_saved'    => ['success', 'Settings saved.'],
            'logs_cleared'      => ['success', 'Activity logs cleared.'],
            'defaults_restored' => ['success', 'All mappings restored to defaults.'],
            'missing_fields'    => ['error', 'Please fill in all required fields.'],
        ];

        $key = sanitize_key($_GET['notice']);
        if (!isset($notices[$key])) {
            return;
        }

        list($type, $message) = $notices[$key];
        printf(
            '<div class="notice notice-%s is-dismissible notice-inline"><p>%s</p></div>',
            esc_attr($type),
            esc_html($message)
        );
    }

    public function render_dashboard_page() {
        $campaigns   = $this->get_campaign_mapping();
        $settings    = $this->get_settings();
        $webhook_url = rest_url('fluentcrm-aisensy/v1/webhook');
        $logs        = get_option('fluentcrm_aisensy_logs', []);
        ?>
        <div class="wrap aisensy-wrap">
            <h1>FluentCRM - AiSensy Integration v3.1</h1>
            <?php $this->render_admin_notice(); ?>
            
            <div class="card">
                <h2>📊 Overview</h2>
                <table class="widefat">
                    <tr>
                        <td><strong>Active Campaigns</strong></td>
                        <td><?php echo count($campaigns); ?></td>
                    </tr>
                    <tr>
                        <td><strong>Ignored Tags</strong></td>
                        <td><code><?php echo esc_html(implode(', ', (array) $settings['ignored_tags'])); ?></code></td>
                    </tr>
                    <tr>
                        <td><strong>Customer Block Tag</strong></td>
                        <td><code><?php echo esc_html($settings['customer_tag']); ?></code></td>
                    </tr>
                    <tr>
                        <td><strong>Total Log Entries</strong></td>
                        <td><?php echo count($logs); ?></td>
                    </tr>
                </table>

                <p style="margin-top:20px;">
                    <a href="<?php echo esc_url(admin_url('admin.php?page=fluentcrm-aisensy-campaigns')); ?>" class="button button-primary">Manage Campaigns</a>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=fluentcrm-aisensy-settings')); ?>" class="button">Settings</a>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=fluentcrm-aisensy-logs')); ?>" class="button">Activity Logs</a>
                </p>
            </div>

            <div class="card">
                <h2>🔗 Webhook URL (for AiSensy)</h2>
                <code style="display:block;padding:10px;background:#f0f0f0;"><?php echo esc_html($webhook_url); ?></code>
                <p class="description">Add this URL in your AiSensy webhook settings to receive delivery updates.</p>
            </div>

            <div class="card" style="background:#fff9e6;border-left:4px solid #f39c12;">
                <h2>🚫 Customer Tag Protection</h2>
                <p>Contacts with the <code><?php echo esc_html($settings['customer_tag']); ?></code> tag will NOT receive any configured campaigns. This ensures existing customers don't get lead nurture messages.</p>
            </div>
        </div>
        <?php
    }

    public function render_campaigns_page() {
        $campaigns = $this->get_campaign_mapping();
        $edit_slug = isset($_GET['edit']) ? sanitize_text_field($_GET['edit']) : '';
        $editing   = !empty($edit_slug) && isset($campaigns[$edit_slug]);
        $new       = isset($_GET['action']) && $_GET['action'] === 'new';
        $show_form = $editing || $new;

        $form_slug            = $editing ? $edit_slug : '';
        $form_campaign        = $editing ? ($campaigns[$edit_slug]['campaign'] ?? '') : '';
        $form_image           = $editing ? ($campaigns[$edit_slug]['image'] ?? '') : '';
        $form_has_params      = $editing ? (bool) ($campaigns[$edit_slug]['has_params'] ?? true) : true;
        $form_aisensy_tags    = '';
        if ($editing && isset($campaigns[$edit_slug]['aisensy_tags']) && is_array($campaigns[$edit_slug]['aisensy_tags'])) {
            $form_aisensy_tags = implode(', ', $campaigns[$edit_slug]['aisensy_tags']);
        }
        ?>
        <div class="wrap aisensy-wrap">
            <h1>
                Campaigns
                <?php if (!$show_form): ?>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=fluentcrm-aisensy-campaigns&action=new')); ?>" class="page-title-action">Add New</a>
                <?php endif; ?>
            </h1>
            <?php $this->render_admin_notice(); ?>

            <?php if ($show_form): ?>
                <div class="card">
                    <h2><?php echo $editing ? 'Edit Campaign' : 'Add New Campaign'; ?></h2>
                    <form method="post" action="">
                        <?php wp_nonce_field('save_campaign', '_aisensy_nonce'); ?>
                        <input type="hidden" name="aisensy_action" value="save_campaign">
                        <input type="hidden" name="original_slug" value="<?php echo esc_attr($form_slug); ?>">

                        <div class="form-row">
                            <label for="fluentcrm_slug">FluentCRM Tag Slug <span style="color:#dc3232;">*</span></label>
                            <input type="text" id="fluentcrm_slug" name="fluentcrm_slug" value="<?php echo esc_attr($form_slug); ?>" required placeholder="e.g. frcophth_webinar_3rd_may">
                            <p class="description">The exact FluentCRM tag slug that triggers this campaign. Case-insensitive, stored as lowercase.</p>
                        </div>

                        <div class="form-row">
                            <label for="campaign_name">AiSensy Campaign Name <span style="color:#dc3232;">*</span></label>
                            <input type="text" id="campaign_name" name="campaign_name" value="<?php echo esc_attr($form_campaign); ?>" required placeholder="e.g. FRCOphth_webinar_3rd_may">
                            <p class="description">The exact campaign name as set up in AiSensy.</p>
                        </div>

                        <div class="form-row">
                            <label for="aisensy_tags">AiSensy Tags</label>
                            <input type="text" id="aisensy_tags" name="aisensy_tags" value="<?php echo esc_attr($form_aisensy_tags); ?>" placeholder="e.g. frcophth_webinar_leads, webinar_may_2026">
                            <p class="description">Comma-separated list of tag names to apply on the AiSensy contact when this campaign fires. These <strong>must already exist as tags in your AiSensy account</strong>. Leave empty to send no tags.</p>
                        </div>

                        <div class="form-row">
                            <label for="image_url">Image URL (optional)</label>
                            <input type="url" id="image_url" name="image_url" value="<?php echo esc_attr($form_image); ?>" placeholder="https://...">
                            <p class="description">Header image for the WhatsApp template. <strong>Leave empty</strong> if the template has no media.</p>
                        </div>

                        <div class="form-row">
                            <label>
                                <input type="checkbox" name="has_params" value="1" <?php checked($form_has_params, true); ?>>
                                Template uses <code>{{1}}</code> (first name will be passed as param)
                            </label>
                            <p class="description">Uncheck this if the AiSensy template has NO dynamic placeholders like <code>{{1}}</code>.</p>
                        </div>

                        <p>
                            <button type="submit" class="button button-primary"><?php echo $editing ? 'Update Campaign' : 'Add Campaign'; ?></button>
                            <a href="<?php echo esc_url(admin_url('admin.php?page=fluentcrm-aisensy-campaigns')); ?>" class="button">Cancel</a>
                        </p>
                    </form>
                </div>
            <?php else: ?>
                <div class="card">
                    <?php if (empty($campaigns)): ?>
                        <p>No campaigns configured yet. <a href="<?php echo esc_url(admin_url('admin.php?page=fluentcrm-aisensy-campaigns&action=new')); ?>">Add your first campaign</a>.</p>
                    <?php else: ?>
                        <table class="widefat striped">
                            <thead>
                                <tr>
                                    <th>FluentCRM Tag</th>
                                    <th>AiSensy Campaign</th>
                                    <th>AiSensy Tags Applied</th>
                                    <th>Params</th>
                                    <th>Media</th>
                                    <th style="width:180px;">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($campaigns as $slug => $cfg): 
                                    $has_params   = isset($cfg['has_params']) ? (bool) $cfg['has_params'] : true;
                                    $has_media    = !empty($cfg['image']);
                                    $aisensy_tags = isset($cfg['aisensy_tags']) && is_array($cfg['aisensy_tags']) ? $cfg['aisensy_tags'] : [];
                                ?>
                                    <tr>
                                        <td><code><?php echo esc_html($slug); ?></code></td>
                                        <td><code><?php echo esc_html($cfg['campaign']); ?></code></td>
                                        <td>
                                            <?php if (empty($aisensy_tags)): ?>
                                                <span class="status-chip status-optional">None</span>
                                            <?php else: ?>
                                                <?php foreach ($aisensy_tags as $t): ?>
                                                    <span class="tag-chip"><?php echo esc_html($t); ?></span>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </td>
                                        <td><?php echo $has_params ? '<span class="status-chip status-active">first_name</span>' : '<span class="status-chip status-optional">none</span>'; ?></td>
                                        <td><?php echo $has_media ? '<span class="status-chip status-active">🖼️ Yes</span>' : '<span class="status-chip status-optional">None</span>'; ?></td>
                                        <td class="actions-cell">
                                            <a href="<?php echo esc_url(admin_url('admin.php?page=fluentcrm-aisensy-campaigns&edit=' . urlencode($slug))); ?>" class="button button-small">Edit</a>
                                            <form method="post" style="display:inline;" onsubmit="return confirm('Delete campaign for tag: <?php echo esc_js($slug); ?>?');">
                                                <?php wp_nonce_field('delete_campaign', '_aisensy_nonce'); ?>
                                                <input type="hidden" name="aisensy_action" value="delete_campaign">
                                                <input type="hidden" name="slug" value="<?php echo esc_attr($slug); ?>">
                                                <button type="submit" class="button button-small button-danger">Delete</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>

                <div class="card" style="background:#e8f4fd;border-left:4px solid #2980b9;">
                    <h3>ℹ️ How Campaigns Work</h3>
                    <ul style="list-style:disc;margin-left:20px;">
                        <li>When a FluentCRM tag matching the <strong>slug</strong> is added to a contact, the corresponding AiSensy campaign fires.</li>
                        <li><strong>AiSensy Tags</strong>: these exact tag names are applied to the contact on AiSensy when the campaign fires. Only these tags are sent — nothing else. Make sure the tag names exist in your AiSensy account first.</li>
                        <li>If <strong>Params</strong> is enabled, the contact's <code>first_name</code> is sent as <code>{{1}}</code>.</li>
                        <li>If <strong>Media</strong> is set, the image URL is attached to the template header.</li>
                        <li>Contacts with the customer tag are blocked from ALL campaigns (see Settings).</li>
                    </ul>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }

    public function render_settings_page() {
        $settings    = $this->get_settings();
        $ignored_csv = implode(', ', (array) $settings['ignored_tags']);
        ?>
        <div class="wrap aisensy-wrap">
            <h1>Settings</h1>
            <?php $this->render_admin_notice(); ?>

            <div class="card">
                <h2>General Settings</h2>
                <form method="post" action="">
                    <?php wp_nonce_field('save_settings', '_aisensy_nonce'); ?>
                    <input type="hidden" name="aisensy_action" value="save_settings">

                    <div class="form-row">
                        <label for="ignored_tags">Ignored Tags</label>
                        <input type="text" id="ignored_tags" name="ignored_tags" value="<?php echo esc_attr($ignored_csv); ?>" placeholder="woocommerce, newsletter">
                        <p class="description">Comma-separated list of tag slugs to ignore (they won't trigger campaigns, but won't block other tags either).</p>
                    </div>

                    <div class="form-row">
                        <label for="customer_tag">Customer Block Tag</label>
                        <input type="text" id="customer_tag" name="customer_tag" value="<?php echo esc_attr($settings['customer_tag']); ?>" placeholder="customer">
                        <p class="description">Contacts with this tag will NOT receive any standard campaigns. Useful for blocking existing customers from lead nurture flows.</p>
                    </div>

                    <p><button type="submit" class="button button-primary">Save Settings</button></p>
                </form>
            </div>

            <div class="card" style="background:#fff4f4;border-left:4px solid #dc3232;">
                <h2>⚠️ Reset to Defaults</h2>
                <p>This will overwrite all your campaigns and settings with the factory defaults. <strong>This cannot be undone.</strong></p>
                <form method="post" action="" onsubmit="return confirm('Are you absolutely sure? This will overwrite ALL your custom campaigns.');">
                    <?php wp_nonce_field('reset_defaults', '_aisensy_nonce'); ?>
                    <input type="hidden" name="aisensy_action" value="reset_defaults">
                    <button type="submit" class="button button-danger">Reset All to Defaults</button>
                </form>
            </div>
        </div>
        <?php
    }

    public function render_logs_page() {
        $logs = get_option('fluentcrm_aisensy_logs', []);
        ?>
        <div class="wrap aisensy-wrap">
            <h1>Activity Logs</h1>
            <?php $this->render_admin_notice(); ?>

            <div class="card">
                <?php if (empty($logs)): ?>
                    <p>No activity yet.</p>
                <?php else: ?>
                    <p><?php echo count($logs); ?> entries (showing most recent):</p>
                    <div style="max-height:600px;overflow-y:auto;">
                        <table class="widefat striped">
                            <thead>
                                <tr>
                                    <th style="width:160px;">Time</th>
                                    <th>Message</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach (array_reverse($logs) as $log): ?>
                                    <tr>
                                        <td><?php echo esc_html($log['time']); ?></td>
                                        <td><?php echo esc_html($log['message']); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>

                <form method="post" style="margin-top:15px;">
                    <?php wp_nonce_field('clear_logs', '_aisensy_nonce'); ?>
                    <input type="hidden" name="aisensy_action" value="clear_logs">
                    <button type="submit" class="button">Clear All Logs</button>
                </form>
            </div>
        </div>
        <?php
    }

    private function log_activity($message) {
        $logs   = get_option('fluentcrm_aisensy_logs', []);
        $logs[] = [
            'time'    => current_time('Y-m-d H:i:s'),
            'message' => $message
        ];
        
        if (count($logs) > 100) {
            $logs = array_slice($logs, -100);
        }
        
        update_option('fluentcrm_aisensy_logs', $logs);
    }
}

// Initialize the plugin
new FluentCRM_AiSensy_Integration();