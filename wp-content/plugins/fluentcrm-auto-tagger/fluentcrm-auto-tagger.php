<?php
/**
 * Plugin Name: FluentCRM Auto-Tagger 
 * Description: Auto-tag FluentCRM contacts based on enrollfor field AND WooCommerce product categories.
 * Version: 1.5.0
 * Author: Shoaib Qureshi - Tier2 Digital
 */

if (!defined('ABSPATH')) exit;

use FluentCrm\App\Models\Subscriber;
use FluentCrm\App\Models\Tag;

class FluentCRM_Enrollfor_AutoTagger {

    private $enrollfor_mapping = [
        'frcophth_p1_frcs_p1_revision'      => 'frcophth_p1_frcs_p1_revision',
        'frcophth_p2_frcs_p3_viva_revision' => 'frcophth_p2_frcs_p3_viva_revision',
        'SCFHS'                             => 'SCFHS_leads',
        'FRCS (Gen Surgery)'                => 'frcs_gen_surgery_leads',
        'FRCVASC'                           => 'frcs_vascular_leads',
    ];

    private $category_mapping = [
        // FRCS General Surgery
        'frcs'                                   => 'frcs_gen_surgery_leads',
        'frcs-rapid-review-lecture-series'       => 'frcs_gen_surgery_leads',
        'library-subscription'                   => 'frcs_gen_surgery_leads',
        'mock-viva'                              => 'frcs_gen_surgery_leads',
        'sba-q-bank'                             => 'frcs_gen_surgery_leads',
        'speciality-based-weekend-viva-sessions' => 'frcs_gen_surgery_leads',
        
        // FRCS Vascular
        'frcs-vasc'                                  => 'frcs_vascular_leads',
        'frcs-vasc-individual-weekend-viva-sessions' => 'frcs_vascular_leads',
        'frcs-vasc-library-subscription'             => 'frcs_vascular_leads',
        
        // SCFHS
        'scfhs'                           => 'SCFHS_leads',
        'scfhs-participation-for-1-topic' => 'SCFHS_leads',
        
        // FRCOphth Part 1 -> frcophth_p1_frcs_p1_revision
        'frcophth-part-1'                         => 'frcophth_p1_frcs_p1_revision',
        'frcophth-individual-weekend-viva-part-1' => 'frcophth_p1_frcs_p1_revision',
        
        // FRCOphth Part 2 -> frcophth_p2_frcs_p3_viva_revision
        'frcophth-part-2'                         => 'frcophth_p2_frcs_p3_viva_revision',
        'frcophth-individual-weekend-viva-part-2' => 'frcophth_p2_frcs_p3_viva_revision',
    ];

    public function __construct() {
        add_action('admin_menu', [$this, 'menu']);
        
        // WooCommerce order hooks
        add_action('woocommerce_order_status_completed', [$this, 'tag_on_order_complete'], 10, 1);
        add_action('woocommerce_order_status_processing', [$this, 'tag_on_order_complete'], 10, 1);
        
        // FluentCRM subscriber hooks for auto-tagging new contacts
        add_action('fluentcrm_subscriber_created', [$this, 'tag_on_subscriber_created'], 10, 1);
        add_action('fluent_crm/subscriber_created', [$this, 'tag_on_subscriber_created'], 10, 1);
        
        // Also hook into subscriber update in case enrollfor is added later
        add_action('fluentcrm_subscriber_updated', [$this, 'tag_on_subscriber_updated'], 10, 1);
        add_action('fluent_crm/subscriber_updated', [$this, 'tag_on_subscriber_updated'], 10, 1);
        
        // Hook into form submissions
        add_action('fluentform_submission_inserted', [$this, 'tag_on_form_submission'], 20, 3);
        add_action('fluent_crm/contact_added_by_fluentform', [$this, 'tag_on_subscriber_created'], 10, 1);
    }

    public function menu() {
        add_management_page(
            'FluentCRM Auto-Tagger',
            'Auto Tagger',
            'manage_options',
            'fluentcrm-auto-tagger',
            [$this, 'page']
        );
    }

    private function fluentcrm_active() {
        return class_exists(Subscriber::class);
    }

    private function get_tag_ids() {
        $ids = [];
        $all_tags = array_unique(array_merge(
            array_values($this->enrollfor_mapping),
            array_values($this->category_mapping)
        ));
        
        foreach ($all_tags as $slug) {
            $tag = Tag::where('slug', $slug)->first();
            if (!$tag) {
                $tag = Tag::where('title', $slug)->first();
            }
            if ($tag) {
                $ids[$slug] = $tag->id;
            }
        }
        return $ids;
    }

    private function get_enrollfor($subscriber) {
        // Try custom_fields first
        $custom = $subscriber->custom_fields();
        if (!empty($custom['enrollfor'])) {
            return trim($custom['enrollfor']);
        }

        // Try direct meta
        $meta = $subscriber->getMeta('enrollfor');
        if (!empty($meta)) {
            return trim($meta);
        }

        // Try form_entries
        $entries = $subscriber->getMeta('form_entries');
        if ($entries && is_array($entries)) {
            foreach ($entries as $entry) {
                if (isset($entry['enrollfor'])) {
                    return trim($entry['enrollfor']);
                }
            }
        }
        
        // Try to get from custom_values
        if (method_exists($subscriber, 'custom_values')) {
            $custom_values = $subscriber->custom_values();
            if (!empty($custom_values['enrollfor'])) {
                return trim($custom_values['enrollfor']);
            }
        }

        return null;
    }

    private function get_tag_for_product($product_id) {
        if (!$product_id) {
            return null;
        }

        $terms = get_the_terms($product_id, 'product_cat');
        
        if (!$terms || is_wp_error($terms)) {
            return null;
        }

        foreach ($terms as $term) {
            $slug = $term->slug;
            if (isset($this->category_mapping[$slug])) {
                return $this->category_mapping[$slug];
            }
        }
        
        return null;
    }

    /**
     * Tag subscriber when they are created
     */
    public function tag_on_subscriber_created($subscriber) {
        if (!$this->fluentcrm_active()) {
            return;
        }

        try {
            // Handle both object and ID
            if (is_numeric($subscriber)) {
                $subscriber = Subscriber::find($subscriber);
            }
            
            if (!$subscriber) {
                return;
            }

            $this->apply_enrollfor_tag($subscriber);
            
        } catch (\Throwable $e) {
            error_log("FluentCRM Auto-Tagger (subscriber_created) Error: " . $e->getMessage());
        }
    }

    /**
     * Tag subscriber when they are updated (in case enrollfor is added/changed)
     */
    public function tag_on_subscriber_updated($subscriber) {
        if (!$this->fluentcrm_active()) {
            return;
        }

        try {
            // Handle both object and ID
            if (is_numeric($subscriber)) {
                $subscriber = Subscriber::find($subscriber);
            }
            
            if (!$subscriber) {
                return;
            }

            $this->apply_enrollfor_tag($subscriber);
            
        } catch (\Throwable $e) {
            error_log("FluentCRM Auto-Tagger (subscriber_updated) Error: " . $e->getMessage());
        }
    }

    /**
     * Tag on FluentForms submission
     */
    public function tag_on_form_submission($insertId, $formData, $form) {
        if (!$this->fluentcrm_active()) {
            return;
        }

        try {
            // Check if there's an email in the form data
            $email = null;
            $enrollfor = null;
            
            foreach ($formData as $key => $value) {
                if (strpos($key, 'email') !== false && is_email($value)) {
                    $email = $value;
                }
                if ($key === 'enrollfor' || strpos($key, 'enrollfor') !== false) {
                    $enrollfor = $value;
                }
            }
            
            if (!$email) {
                return;
            }
            
            // Wait a moment for FluentCRM to create the subscriber
            // Then find and tag them
            $subscriber = Subscriber::where('email', $email)->first();
            
            if ($subscriber) {
                $this->apply_enrollfor_tag($subscriber, $enrollfor);
            }
            
        } catch (\Throwable $e) {
            error_log("FluentCRM Auto-Tagger (form_submission) Error: " . $e->getMessage());
        }
    }

    /**
     * Apply enrollfor-based tag to a subscriber
     */
    private function apply_enrollfor_tag($subscriber, $enrollfor_override = null) {
        $tag_ids = $this->get_tag_ids();
        
        $enrollfor = $enrollfor_override ?: $this->get_enrollfor($subscriber);
        
        if (!$enrollfor) {
            return false;
        }

        if (!isset($this->enrollfor_mapping[$enrollfor])) {
            return false;
        }

        $tag_slug = $this->enrollfor_mapping[$enrollfor];
        
        if (!isset($tag_ids[$tag_slug])) {
            error_log("FluentCRM Auto-Tagger: Tag '{$tag_slug}' not found in FluentCRM");
            return false;
        }

        $existing = $subscriber->tags ? $subscriber->tags->pluck('id')->toArray() : [];

        if (in_array($tag_ids[$tag_slug], $existing)) {
            return false; // Already tagged
        }

        $subscriber->attachTags([$tag_ids[$tag_slug]]);
        
        error_log("FluentCRM Auto-Tagger: Tagged subscriber {$subscriber->email} with {$tag_slug}");
        
        return true;
    }

    public function tag_on_order_complete($order_id) {
        if (!$this->fluentcrm_active()) {
            return;
        }

        try {
            $order = wc_get_order($order_id);
            if (!$order || $order->get_type() === 'shop_order_refund') {
                return;
            }

            $email = $order->get_billing_email();
            if (!$email) {
                return;
            }

            $subscriber = Subscriber::where('email', $email)->first();
            if (!$subscriber) {
                return;
            }

            $tag_ids = $this->get_tag_ids();
            $existing_tags = $subscriber->tags ? $subscriber->tags->pluck('id')->toArray() : [];
            $tags_to_add = [];

            foreach ($order->get_items() as $item) {
                $product_id = $item->get_product_id();
                $tag_slug = $this->get_tag_for_product($product_id);
                
                if ($tag_slug && isset($tag_ids[$tag_slug])) {
                    $tag_id = $tag_ids[$tag_slug];
                    if (!in_array($tag_id, $existing_tags) && !in_array($tag_id, $tags_to_add)) {
                        $tags_to_add[] = $tag_id;
                    }
                }
            }

            if (!empty($tags_to_add)) {
                $subscriber->attachTags($tags_to_add);
            }
        } catch (\Throwable $e) {
            error_log("FluentCRM Auto-Tagger Error: " . $e->getMessage());
        }
    }

    private function migrate_enrollfor() {
        $tag_ids = $this->get_tag_ids();

        $stats = [
            'processed' => 0,
            'tagged' => 0,
            'skipped' => 0,
            'no_enrollfor' => 0,
            'not_mapped' => 0,
            'already_tagged' => 0,
            'errors' => [],
        ];

        Subscriber::chunk(200, function ($subs) use (&$stats, $tag_ids) {
            foreach ($subs as $subscriber) {
                $stats['processed']++;

                try {
                    $enrollfor = $this->get_enrollfor($subscriber);

                    if (!$enrollfor) {
                        $stats['no_enrollfor']++;
                        $stats['skipped']++;
                        continue;
                    }

                    if (!isset($this->enrollfor_mapping[$enrollfor])) {
                        $stats['not_mapped']++;
                        $stats['skipped']++;
                        continue;
                    }

                    $tag_slug = $this->enrollfor_mapping[$enrollfor];
                    if (!isset($tag_ids[$tag_slug])) {
                        $stats['skipped']++;
                        continue;
                    }

                    $existing = $subscriber->tags ? $subscriber->tags->pluck('id')->toArray() : [];

                    if (in_array($tag_ids[$tag_slug], $existing)) {
                        $stats['already_tagged']++;
                        $stats['skipped']++;
                        continue;
                    }

                    $subscriber->attachTags([$tag_ids[$tag_slug]]);
                    $stats['tagged']++;

                } catch (\Throwable $e) {
                    $stats['errors'][] = "ID {$subscriber->id}: {$e->getMessage()}";
                }
            }
        });

        return $stats;
    }

    private function migrate_woocommerce() {
        if (!function_exists('wc_get_orders')) {
            return ['error' => 'WooCommerce not active'];
        }

        $tag_ids = $this->get_tag_ids();

        $stats = [
            'orders_processed' => 0,
            'customers_tagged' => 0,
            'tags_added' => 0,
            'skipped' => 0,
            'already_tagged' => 0,
            'no_contact' => 0,
            'no_category_match' => 0,
            'errors' => [],
            'tagged_details' => [],
        ];

        $customer_tags = [];
        $page = 1;
        $per_page = 50;

        do {
            $orders = wc_get_orders([
                'status'  => ['completed', 'processing'],
                'limit'   => $per_page,
                'page'    => $page,
                'orderby' => 'ID',
                'order'   => 'ASC',
            ]);

            if (empty($orders)) {
                break;
            }

            foreach ($orders as $order) {
                $stats['orders_processed']++;

                try {
                    if ($order->get_type() === 'shop_order_refund') {
                        continue;
                    }

                    $email = $order->get_billing_email();
                    if (!$email) {
                        continue;
                    }

                    if (!isset($customer_tags[$email])) {
                        $subscriber = Subscriber::where('email', $email)->first();
                        
                        if (!$subscriber) {
                            $stats['no_contact']++;
                            $customer_tags[$email] = ['skip' => true];
                            continue;
                        }

                        $existing_tags = $subscriber->tags ? $subscriber->tags->pluck('id')->toArray() : [];
                        
                        $customer_tags[$email] = [
                            'subscriber_id' => $subscriber->id,
                            'existing' => $existing_tags,
                            'to_add' => [],
                            'skip' => false,
                        ];
                    }

                    if ($customer_tags[$email]['skip']) {
                        continue;
                    }

                    foreach ($order->get_items() as $item) {
                        $product_id = $item->get_product_id();
                        $product_name = $item->get_name();
                        
                        if (!$product_id) {
                            continue;
                        }

                        $tag_slug = $this->get_tag_for_product($product_id);

                        if (!$tag_slug) {
                            $stats['no_category_match']++;
                            continue;
                        }

                        if (!isset($tag_ids[$tag_slug])) {
                            continue;
                        }

                        $tag_id = $tag_ids[$tag_slug];
                        
                        if (in_array($tag_id, $customer_tags[$email]['existing'])) {
                            continue;
                        }
                        if (in_array($tag_id, $customer_tags[$email]['to_add'])) {
                            continue;
                        }
                        
                        $customer_tags[$email]['to_add'][] = $tag_id;
                        $stats['tagged_details'][] = [
                            'email' => $email,
                            'product' => $product_name,
                            'tag' => $tag_slug,
                        ];
                    }

                } catch (\Throwable $e) {
                    $stats['errors'][] = "Order {$order->get_id()}: {$e->getMessage()}";
                }
            }

            $page++;

            if ($page > 100) {
                break;
            }

        } while (count($orders) === $per_page);

        foreach ($customer_tags as $email => $data) {
            if ($data['skip'] || empty($data['to_add'])) {
                $stats['skipped']++;
                continue;
            }

            try {
                $subscriber = Subscriber::find($data['subscriber_id']);
                if ($subscriber) {
                    $subscriber->attachTags($data['to_add']);
                    $stats['customers_tagged']++;
                    $stats['tags_added'] += count($data['to_add']);
                }
            } catch (\Throwable $e) {
                $stats['errors'][] = "{$email}: {$e->getMessage()}";
            }
        }

        return $stats;
    }

    public function page() {
        if (!$this->fluentcrm_active()) {
            echo '<div class="notice notice-error"><p>FluentCRM not active.</p></div>';
            return;
        }

        // Handle form submissions
        if (isset($_POST['run_enrollfor']) && check_admin_referer('run_migration')) {
            $enrollfor_results = $this->migrate_enrollfor();
            update_option('fluentcrm_enrollfor_results', $enrollfor_results);
            update_option('fluentcrm_enrollfor_completed', current_time('mysql'));
        }

        if (isset($_POST['run_woocommerce']) && check_admin_referer('run_migration')) {
            $woo_results = $this->migrate_woocommerce();
            update_option('fluentcrm_woo_results', $woo_results);
            update_option('fluentcrm_woo_completed', current_time('mysql'));
        }

        if (isset($_POST['reset_all']) && check_admin_referer('run_migration')) {
            delete_option('fluentcrm_enrollfor_results');
            delete_option('fluentcrm_enrollfor_completed');
            delete_option('fluentcrm_woo_results');
            delete_option('fluentcrm_woo_completed');
        }

        $enrollfor_done = get_option('fluentcrm_enrollfor_completed');
        $enrollfor_data = get_option('fluentcrm_enrollfor_results');
        $woo_done = get_option('fluentcrm_woo_completed');
        $woo_data = get_option('fluentcrm_woo_results');

        $tag_ids = $this->get_tag_ids();
        $required_tags = [
            'frcs_gen_surgery_leads', 
            'SCFHS_leads', 
            'frcs_vascular_leads', 
            'frcophth_p1_frcs_p1_revision',
            'frcophth_p2_frcs_p3_viva_revision'
        ];

        ?>
        <style>
            .at-wrap { max-width: 1200px; margin: 20px auto; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
            .at-header { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: #fff; padding: 30px; border-radius: 12px; margin-bottom: 25px; }
            .at-header h1 { margin: 0 0 8px 0; font-size: 28px; font-weight: 600; }
            .at-header p { margin: 0; opacity: 0.9; font-size: 14px; }
            
            .at-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom: 20px; }
            @media (max-width: 960px) { .at-grid { grid-template-columns: 1fr; } }
            
            .at-card { background: #fff; border-radius: 12px; box-shadow: 0 2px 8px rgba(0,0,0,0.08); overflow: hidden; }
            .at-card-header { padding: 20px 24px; border-bottom: 1px solid #f0f0f0; display: flex; align-items: center; gap: 12px; }
            .at-card-header .icon { width: 40px; height: 40px; border-radius: 10px; display: flex; align-items: center; justify-content: center; font-size: 20px; }
            .at-card-header h2 { margin: 0; font-size: 16px; font-weight: 600; color: #1a1a1a; }
            .at-card-header .badge { margin-left: auto; padding: 4px 10px; border-radius: 20px; font-size: 11px; font-weight: 500; }
            .at-card-body { padding: 24px; }
            
            .at-icon-purple { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: #fff; }
            .at-icon-blue { background: linear-gradient(135deg, #4facfe 0%, #00f2fe 100%); color: #fff; }
            .at-icon-green { background: linear-gradient(135deg, #43e97b 0%, #38f9d7 100%); color: #fff; }
            .at-icon-orange { background: linear-gradient(135deg, #fa709a 0%, #fee140 100%); color: #fff; }
            
            .at-badge-success { background: #ecfdf5; color: #059669; }
            .at-badge-pending { background: #fef3c7; color: #d97706; }
            
            .at-tags-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 10px; }
            @media (max-width: 600px) { .at-tags-grid { grid-template-columns: 1fr; } }
            .at-tag-item { display: flex; align-items: center; justify-content: space-between; padding: 12px 16px; background: #f9fafb; border-radius: 8px; }
            .at-tag-item code { font-size: 11px; color: #6b7280; background: #fff; padding: 4px 8px; border-radius: 4px; word-break: break-all; }
            .at-tag-item .status { font-size: 18px; }
            
            .at-stats { display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; margin-bottom: 20px; }
            .at-stat { text-align: center; padding: 16px; background: #f9fafb; border-radius: 8px; }
            .at-stat .num { font-size: 28px; font-weight: 700; color: #1a1a1a; }
            .at-stat .num.green { color: #059669; }
            .at-stat .num.gray { color: #9ca3af; }
            .at-stat .label { font-size: 11px; color: #6b7280; text-transform: uppercase; letter-spacing: 0.5px; margin-top: 4px; }
            
            .at-btn { display: inline-flex; align-items: center; gap: 8px; padding: 12px 20px; border-radius: 8px; font-size: 14px; font-weight: 500; cursor: pointer; border: none; transition: all 0.2s; }
            .at-btn-primary { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: #fff; }
            .at-btn-primary:hover { transform: translateY(-1px); box-shadow: 0 4px 12px rgba(102, 126, 234, 0.4); }
            .at-btn-secondary { background: #f3f4f6; color: #374151; }
            .at-btn-secondary:hover { background: #e5e7eb; }
            
            .at-alert { padding: 14px 18px; border-radius: 8px; font-size: 13px; display: flex; align-items: center; gap: 10px; margin-bottom: 16px; }
            .at-alert-success { background: #ecfdf5; color: #059669; }
            .at-alert-info { background: #eff6ff; color: #2563eb; }
            .at-alert-warning { background: #fffbeb; color: #d97706; }
            
            .at-mapping-table { width: 100%; border-collapse: collapse; font-size: 13px; }
            .at-mapping-table th { text-align: left; padding: 10px 12px; background: #f9fafb; color: #6b7280; font-weight: 500; font-size: 11px; text-transform: uppercase; }
            .at-mapping-table td { padding: 10px 12px; border-bottom: 1px solid #f3f4f6; }
            .at-mapping-table code { background: #f3f4f6; padding: 2px 6px; border-radius: 4px; font-size: 11px; }
            
            .at-footer { background: #fff; border-radius: 12px; box-shadow: 0 2px 8px rgba(0,0,0,0.08); padding: 24px; margin-top: 20px; }
            .at-footer-flex { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 16px; }
            
            details summary { cursor: pointer; font-weight: 500; color: #4b5563; }
            details summary:hover { color: #1a1a1a; }
        </style>

        <div class="at-wrap">
            <!-- Header -->
            <div class="at-header">
                <h1>🏷️ FluentCRM Auto-Tagger</h1>
                <p>Automatically tag contacts based on form submissions and WooCommerce purchases (v1.5.0)</p>
            </div>

            <!-- Tags Status - Full Width -->
            <div class="at-card" style="margin-bottom: 20px;">
                <div class="at-card-header">
                    <div class="icon at-icon-purple">📋</div>
                    <h2>Lead Tags Status</h2>
                    <span class="badge <?php echo count(array_filter($required_tags, fn($t) => isset($tag_ids[$t]))) === count($required_tags) ? 'at-badge-success' : 'at-badge-pending'; ?>">
                        <?php echo count(array_filter($required_tags, fn($t) => isset($tag_ids[$t]))); ?>/<?php echo count($required_tags); ?> Ready
                    </span>
                </div>
                <div class="at-card-body">
                    <div class="at-tags-grid">
                        <?php foreach ($required_tags as $slug): ?>
                        <div class="at-tag-item">
                            <code><?php echo esc_html($slug); ?></code>
                            <span class="status"><?php echo isset($tag_ids[$slug]) ? '✅' : '❌'; ?></span>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <!-- Main Grid -->
            <div class="at-grid">
                <!-- Enrollfor Migration -->
                <div class="at-card">
                    <div class="at-card-header">
                        <div class="icon at-icon-blue">📝</div>
                        <h2>Form Field Migration</h2>
                        <?php if ($enrollfor_done): ?>
                            <span class="badge at-badge-success">Completed</span>
                        <?php else: ?>
                            <span class="badge at-badge-pending">Pending</span>
                        <?php endif; ?>
                    </div>
                    <div class="at-card-body">
                        <p style="color:#6b7280;font-size:13px;margin:0 0 16px 0;">Tags contacts based on their <strong>enrollfor</strong> form field value.</p>
                        
                        <?php if ($enrollfor_done && $enrollfor_data): ?>
                            <div class="at-alert at-alert-success">
                                ✓ Last run: <?php echo esc_html($enrollfor_done); ?>
                            </div>
                            <div class="at-stats">
                                <div class="at-stat">
                                    <div class="num"><?php echo $enrollfor_data['processed']; ?></div>
                                    <div class="label">Processed</div>
                                </div>
                                <div class="at-stat">
                                    <div class="num green"><?php echo $enrollfor_data['tagged']; ?></div>
                                    <div class="label">Tagged</div>
                                </div>
                                <div class="at-stat">
                                    <div class="num gray"><?php echo $enrollfor_data['skipped']; ?></div>
                                    <div class="label">Skipped</div>
                                </div>
                                <div class="at-stat">
                                    <div class="num gray"><?php echo $enrollfor_data['already_tagged']; ?></div>
                                    <div class="label">Already Tagged</div>
                                </div>
                            </div>
                        <?php endif; ?>
                        
                        <details style="margin-bottom:16px">
                            <summary>View Mapping</summary>
                            <table class="at-mapping-table" style="margin-top:12px">
                                <tr><th>Field Value</th><th>Tag</th></tr>
                                <?php foreach ($this->enrollfor_mapping as $val => $tag): ?>
                                <tr><td><?php echo esc_html($val); ?></td><td><code><?php echo esc_html($tag); ?></code></td></tr>
                                <?php endforeach; ?>
                            </table>
                        </details>
                        
                        <div class="at-alert at-alert-info" style="margin-bottom:16px">
                            💡 New contacts are now auto-tagged when created or updated
                        </div>
                        
                        <form method="post">
                            <?php wp_nonce_field('run_migration'); ?>
                            <button type="submit" name="run_enrollfor" class="at-btn at-btn-primary">▶️ Run Migration</button>
                        </form>
                    </div>
                </div>

                <!-- WooCommerce Migration -->
                <div class="at-card">
                    <div class="at-card-header">
                        <div class="icon at-icon-green">🛒</div>
                        <h2>WooCommerce Migration</h2>
                        <?php if ($woo_done): ?>
                            <span class="badge at-badge-success">Completed</span>
                        <?php else: ?>
                            <span class="badge at-badge-pending">Pending</span>
                        <?php endif; ?>
                    </div>
                    <div class="at-card-body">
                        <p style="color:#6b7280;font-size:13px;margin:0 0 16px 0;">Tags customers based on <strong>product category</strong> from their orders.</p>
                        
                        <?php if (!function_exists('wc_get_orders')): ?>
                            <div class="at-alert at-alert-warning">⚠️ WooCommerce is not active</div>
                        <?php else: ?>
                        
                            <?php if ($woo_done && $woo_data && !isset($woo_data['error'])): ?>
                                <div class="at-alert at-alert-success">
                                    ✓ Last run: <?php echo esc_html($woo_done); ?>
                                </div>
                                <div class="at-stats">
                                    <div class="at-stat">
                                        <div class="num"><?php echo $woo_data['orders_processed']; ?></div>
                                        <div class="label">Orders</div>
                                    </div>
                                    <div class="at-stat">
                                        <div class="num green"><?php echo $woo_data['customers_tagged']; ?></div>
                                        <div class="label">Customers</div>
                                    </div>
                                    <div class="at-stat">
                                        <div class="num green"><?php echo $woo_data['tags_added']; ?></div>
                                        <div class="label">Tags Added</div>
                                    </div>
                                    <div class="at-stat">
                                        <div class="num gray"><?php echo $woo_data['no_contact']; ?></div>
                                        <div class="label">No Contact</div>
                                    </div>
                                </div>
                                
                                <?php if (!empty($woo_data['tagged_details'])): ?>
                                <details style="margin-bottom:16px">
                                    <summary>View Tagged Details (<?php echo count($woo_data['tagged_details']); ?>)</summary>
                                    <table class="at-mapping-table" style="margin-top:12px;max-height:200px;overflow:auto;display:block">
                                        <tr><th>Email</th><th>Product</th><th>Tag</th></tr>
                                        <?php foreach (array_slice($woo_data['tagged_details'], 0, 50) as $detail): ?>
                                        <tr>
                                            <td><?php echo esc_html($detail['email']); ?></td>
                                            <td><?php echo esc_html(substr($detail['product'], 0, 30)); ?></td>
                                            <td><code><?php echo esc_html($detail['tag']); ?></code></td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </table>
                                </details>
                                <?php endif; ?>
                                
                                <?php if (!empty($woo_data['errors'])): ?>
                                <details style="margin-bottom:16px">
                                    <summary style="color:#dc2626">View Errors (<?php echo count($woo_data['errors']); ?>)</summary>
                                    <pre style="background:#fef2f2;padding:10px;border-radius:6px;font-size:11px;margin-top:10px;overflow:auto"><?php echo esc_html(implode("\n", $woo_data['errors'])); ?></pre>
                                </details>
                                <?php endif; ?>
                            <?php endif; ?>
                            
                            <details style="margin-bottom:16px">
                                <summary>View Category Mapping</summary>
                                <table class="at-mapping-table" style="margin-top:12px">
                                    <tr><th>Category Slug</th><th>Tag</th></tr>
                                    <?php foreach ($this->category_mapping as $slug => $tag): ?>
                                    <tr><td><code><?php echo esc_html($slug); ?></code></td><td><code><?php echo esc_html($tag); ?></code></td></tr>
                                    <?php endforeach; ?>
                                </table>
                            </details>
                            
                            <div class="at-alert at-alert-info" style="margin-bottom:16px">
                                💡 Future orders are auto-tagged when status changes to Processing or Completed
                            </div>
                            
                            <form method="post">
                                <?php wp_nonce_field('run_migration'); ?>
                                <button type="submit" name="run_woocommerce" class="at-btn at-btn-primary">▶️ Run Migration</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Footer -->
            <div class="at-footer">
                <div class="at-footer-flex">
                    <div>
                        <strong style="color:#1a1a1a">Reset Migration Data</strong>
                        <p style="margin:4px 0 0 0;font-size:13px;color:#6b7280">Clear history to run again. This does NOT remove tags from contacts.</p>
                    </div>
                    <form method="post">
                        <?php wp_nonce_field('run_migration'); ?>
                        <button type="submit" name="reset_all" class="at-btn at-btn-secondary" onclick="return confirm('Reset all migration data?')">🔄 Reset Data</button>
                    </form>
                </div>
            </div>
        </div>
        <?php
    }
}

new FluentCRM_Enrollfor_AutoTagger();