<?php
/**
 * Plugin Name: Hide Billing Fields
 * Description: Conditionally hides the billing_specialities and billing_exam_date fields for selected product categories (managed dynamically from WP Dashboard)
 * Version: 2.0.0
 * Author: Shoaib Qureshi - Tier2 Digital
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

// Check if WooCommerce is active
if (!in_array('woocommerce/woocommerce.php', apply_filters('active_plugins', get_option('active_plugins')))) {
    return;
}

/**
 * Option name used to store excluded categories in wp_options
 */
define('HBS_OPTION_NAME', 'hbs_excluded_categories');
define('HBS_FIELDS_OPTION_NAME', 'hbs_fields_to_hide');

/**
 * ============================================================
 * ADMIN SETTINGS PAGE
 * ============================================================
 */

/**
 * Add admin menu under WooCommerce
 */
add_action('admin_menu', 'hbs_add_admin_menu');
function hbs_add_admin_menu() {
    add_submenu_page(
        'woocommerce',
        'Hide Billing Fields',
        'Hide Billing Fields',
        'manage_options',
        'hide-billing-fields',
        'hbs_admin_page_html'
    );
}

/**
 * Register settings
 */
add_action('admin_init', 'hbs_register_settings');
function hbs_register_settings() {
    register_setting('hbs_settings_group', HBS_OPTION_NAME, array(
        'type' => 'array',
        'sanitize_callback' => 'hbs_sanitize_categories',
        'default' => array(),
    ));
    
    register_setting('hbs_settings_group', HBS_FIELDS_OPTION_NAME, array(
        'type' => 'array',
        'sanitize_callback' => 'hbs_sanitize_fields',
        'default' => array('billing_specialities', 'billing_exam_date'),
    ));
}

/**
 * Sanitize categories - accept category IDs only
 */
function hbs_sanitize_categories($input) {
    if (!is_array($input)) {
        return array();
    }
    return array_map('intval', array_filter($input));
}

/**
 * Sanitize field names
 */
function hbs_sanitize_fields($input) {
    if (!is_array($input)) {
        return array();
    }
    return array_map('sanitize_text_field', array_filter($input));
}

/**
 * Render the admin settings page
 */
function hbs_admin_page_html() {
    if (!current_user_can('manage_options')) {
        return;
    }
    
    // Get all product categories
    $all_categories = get_terms(array(
        'taxonomy' => 'product_cat',
        'hide_empty' => false,
        'orderby' => 'name',
        'order' => 'ASC',
    ));
    
    $selected_categories = get_option(HBS_OPTION_NAME, array());
    if (!is_array($selected_categories)) {
        $selected_categories = array();
    }
    
    $selected_fields = get_option(HBS_FIELDS_OPTION_NAME, array('billing_specialities', 'billing_exam_date'));
    if (!is_array($selected_fields)) {
        $selected_fields = array('billing_specialities', 'billing_exam_date');
    }
    ?>
    <div class="wrap">
        <h1>Hide Billing Fields Settings</h1>
        <p>Select the product categories for which billing fields (e.g. <em>Specialities</em>, <em>Exam Date</em>) should be hidden on checkout. Child categories are included automatically.</p>
        
        <?php settings_errors(); ?>
        
        <form method="post" action="options.php">
            <?php settings_fields('hbs_settings_group'); ?>
            
            <h2 class="title">Fields to Hide</h2>
            <p class="description">Enter the billing field names (one per line) that should be hidden for the selected categories.</p>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="hbs_fields_to_hide">Billing Field Names</label></th>
                    <td>
                        <textarea 
                            name="<?php echo esc_attr(HBS_FIELDS_OPTION_NAME); ?>_raw" 
                            id="hbs_fields_to_hide" 
                            rows="5" 
                            cols="50" 
                            class="large-text code"
                        ><?php echo esc_textarea(implode("\n", $selected_fields)); ?></textarea>
                        <p class="description">Example: <code>billing_specialities</code>, <code>billing_exam_date</code></p>
                        <?php
                        // Hidden inputs for array submission
                        foreach ($selected_fields as $field) {
                            echo '<input type="hidden" name="' . esc_attr(HBS_FIELDS_OPTION_NAME) . '[]" value="' . esc_attr($field) . '" class="hbs-field-hidden-input" />';
                        }
                        ?>
                    </td>
                </tr>
            </table>
            
            <h2 class="title">Excluded Categories</h2>
            <p class="description">Select categories from the list below. When a product from any of these categories (or their subcategories) is in the cart, the fields listed above will be hidden on checkout.</p>
            
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row">Search Categories</th>
                    <td>
                        <input type="text" id="hbs-category-search" class="regular-text" placeholder="Type to filter categories..." />
                    </td>
                </tr>
                <tr>
                    <th scope="row">Select Categories</th>
                    <td>
                        <div style="max-height: 400px; overflow-y: auto; border: 1px solid #ccd0d4; padding: 12px; background: #fff; border-radius: 4px;">
                            <?php if (!empty($all_categories) && !is_wp_error($all_categories)) : ?>
                                <p style="margin-top: 0;">
                                    <label>
                                        <input type="checkbox" id="hbs-select-all" />
                                        <strong>Select / Deselect All</strong>
                                    </label>
                                </p>
                                <hr />
                                <ul id="hbs-category-list" style="list-style: none; margin: 0; padding: 0;">
                                    <?php foreach ($all_categories as $category) : ?>
                                        <li class="hbs-category-item" style="padding: 4px 0;">
                                            <label>
                                                <input 
                                                    type="checkbox" 
                                                    name="<?php echo esc_attr(HBS_OPTION_NAME); ?>[]" 
                                                    value="<?php echo esc_attr($category->term_id); ?>"
                                                    class="hbs-category-checkbox"
                                                    <?php checked(in_array($category->term_id, $selected_categories)); ?>
                                                />
                                                <span class="hbs-category-name"><?php echo esc_html($category->name); ?></span>
                                                <span style="color: #888; font-size: 12px;">
                                                    (slug: <code><?php echo esc_html($category->slug); ?></code>, ID: <?php echo esc_html($category->term_id); ?>, products: <?php echo esc_html($category->count); ?>)
                                                </span>
                                            </label>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php else : ?>
                                <p>No product categories found.</p>
                            <?php endif; ?>
                        </div>
                        <p class="description" style="margin-top: 8px;">
                            <strong><?php echo count($selected_categories); ?></strong> categor<?php echo count($selected_categories) === 1 ? 'y' : 'ies'; ?> currently selected.
                            Child categories of selected parents are automatically included.
                        </p>
                    </td>
                </tr>
            </table>
            
            <?php submit_button('Save Changes'); ?>
        </form>
        
        <hr style="margin: 40px 0;" />
        
        <h2>Current Configuration Summary</h2>
        <table class="widefat striped" style="max-width: 800px;">
            <thead>
                <tr>
                    <th>Selected Category</th>
                    <th>Slug</th>
                    <th>ID</th>
                    <th>Child Categories Included</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($selected_categories)) : ?>
                    <?php foreach ($selected_categories as $cat_id) : 
                        $term = get_term($cat_id, 'product_cat');
                        if (!$term || is_wp_error($term)) continue;
                        $children = get_term_children($cat_id, 'product_cat');
                        $children_count = is_wp_error($children) ? 0 : count($children);
                    ?>
                    <tr>
                        <td><strong><?php echo esc_html($term->name); ?></strong></td>
                        <td><code><?php echo esc_html($term->slug); ?></code></td>
                        <td><?php echo esc_html($term->term_id); ?></td>
                        <td><?php echo esc_html($children_count); ?></td>
                    </tr>
                    <?php endforeach; ?>
                <?php else : ?>
                    <tr>
                        <td colspan="4" style="text-align: center; padding: 16px;">
                            <em>No categories selected. The fields will be shown for all products.</em>
                        </td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    
    <script>
    jQuery(document).ready(function($) {
        // Search filter
        $('#hbs-category-search').on('keyup', function() {
            var search = $(this).val().toLowerCase();
            $('.hbs-category-item').each(function() {
                var name = $(this).find('.hbs-category-name').text().toLowerCase();
                var slug = $(this).find('code').text().toLowerCase();
                if (name.indexOf(search) !== -1 || slug.indexOf(search) !== -1) {
                    $(this).show();
                } else {
                    $(this).hide();
                }
            });
        });
        
        // Select all / deselect all
        $('#hbs-select-all').on('change', function() {
            var checked = $(this).is(':checked');
            $('.hbs-category-item:visible .hbs-category-checkbox').prop('checked', checked);
        });
        
        // Sync textarea to hidden inputs for fields
        $('#hbs_fields_to_hide').on('input change', function() {
            var lines = $(this).val().split('\n');
            $('.hbs-field-hidden-input').remove();
            var container = $(this).closest('td');
            $.each(lines, function(i, line) {
                line = line.trim();
                if (line.length > 0) {
                    container.append(
                        $('<input>', {
                            type: 'hidden',
                            name: '<?php echo esc_js(HBS_FIELDS_OPTION_NAME); ?>[]',
                            value: line,
                            class: 'hbs-field-hidden-input'
                        })
                    );
                }
            });
        });
        
        // Trigger on form submit to ensure sync
        $('form').on('submit', function() {
            $('#hbs_fields_to_hide').trigger('input');
        });
    });
    </script>
    <?php
}

/**
 * Add "Settings" link on plugin list page
 */
add_filter('plugin_action_links_' . plugin_basename(__FILE__), 'hbs_add_settings_link');
function hbs_add_settings_link($links) {
    $settings_link = '<a href="' . admin_url('admin.php?page=hide-billing-fields') . '">Settings</a>';
    array_unshift($links, $settings_link);
    return $links;
}

/**
 * ============================================================
 * CORE LOGIC (reads from database instead of hardcoded arrays)
 * ============================================================
 */

/**
 * Get parent category IDs configured from the dashboard
 */
function hbs_get_configured_category_ids() {
    $ids = get_option(HBS_OPTION_NAME, array());
    if (!is_array($ids)) {
        return array();
    }
    return array_map('intval', $ids);
}

/**
 * Get field names to hide (configured from dashboard)
 */
function hbs_get_fields_to_hide() {
    $fields = get_option(HBS_FIELDS_OPTION_NAME, array('billing_specialities', 'billing_exam_date'));
    if (!is_array($fields) || empty($fields)) {
        return array('billing_specialities', 'billing_exam_date');
    }
    return $fields;
}

/**
 * Get all excluded category IDs including children
 */
function hbs_get_all_excluded_category_ids() {
    $parent_ids = hbs_get_configured_category_ids();
    $all_category_ids = array();
    
    foreach ($parent_ids as $parent_id) {
        $term = get_term($parent_id, 'product_cat');
        
        if ($term && !is_wp_error($term)) {
            $all_category_ids[] = $term->term_id;
            
            $children = get_term_children($term->term_id, 'product_cat');
            
            if (!is_wp_error($children) && !empty($children)) {
                $all_category_ids = array_merge($all_category_ids, $children);
            }
        }
    }
    
    return array_unique(array_map('intval', $all_category_ids));
}

/**
 * Check if a product belongs to any excluded category
 */
function hbs_product_in_excluded_category($product_id) {
    $excluded_category_ids = hbs_get_all_excluded_category_ids();
    
    if (empty($excluded_category_ids)) {
        return false;
    }
    
    $product_category_ids = wp_get_post_terms($product_id, 'product_cat', array('fields' => 'ids'));
    
    if (is_wp_error($product_category_ids) || empty($product_category_ids)) {
        return false;
    }
    
    $intersection = array_intersect($product_category_ids, $excluded_category_ids);
    
    return !empty($intersection);
}

/**
 * Check if cart contains products from excluded categories
 */
function hbs_cart_contains_excluded_category_products() {
    if (!function_exists('WC') || !WC()->cart || WC()->cart->is_empty()) {
        return false;
    }
    
    foreach (WC()->cart->get_cart() as $cart_item) {
        $product_id = $cart_item['product_id'];
        
        if (hbs_product_in_excluded_category($product_id)) {
            return true;
        }
    }
    
    return false;
}

/**
 * Check if order contains products from excluded categories
 */
function hbs_order_contains_excluded_category_products($order) {
    if (!$order) {
        return false;
    }
    
    foreach ($order->get_items() as $item) {
        $product_id = $item->get_product_id();
        
        if (hbs_product_in_excluded_category($product_id)) {
            return true;
        }
    }
    
    return false;
}

/**
 * ============================================================
 * CHECKOUT FIELD HANDLING (same as before but dynamic)
 * ============================================================
 */

/**
 * Modify checkout fields - make optional and hide when excluded category products present
 */
add_filter('woocommerce_checkout_fields', 'hbs_modify_hidden_billing_fields', 15);
function hbs_modify_hidden_billing_fields($fields) {
    if (hbs_cart_contains_excluded_category_products()) {
        $fields_to_hide = hbs_get_fields_to_hide();
        
        foreach ($fields_to_hide as $field_name) {
            if (isset($fields['billing'][$field_name])) {
                $fields['billing'][$field_name]['required'] = false;
                $fields['billing'][$field_name]['class'][] = 'hbs-hidden-field';
                unset($fields['billing'][$field_name]['validate']);
            }
        }
    }
    
    return $fields;
}

/**
 * Add CSS to hide the fields when they should be hidden
 */
add_action('wp_head', 'hbs_add_fields_hiding_css');
function hbs_add_fields_hiding_css() {
    if (!is_checkout()) {
        return;
    }
    
    $fields_to_hide = hbs_get_fields_to_hide();
    $selectors = array('.hbs-hidden-field');
    
    foreach ($fields_to_hide as $field_name) {
        $selectors[] = '#' . esc_attr($field_name) . '_field.hbs-hidden-field';
    }
    ?>
    <style>
        <?php echo implode(', ', $selectors); ?> {
            display: none !important;
            visibility: hidden !important;
        }
    </style>
    <?php
}

/**
 * Clear the field values from POST data when they should be hidden
 */
add_action('woocommerce_after_checkout_validation', 'hbs_clear_hidden_fields_data', 10, 2);
function hbs_clear_hidden_fields_data($data, $errors) {
    if (hbs_cart_contains_excluded_category_products()) {
        $fields_to_hide = hbs_get_fields_to_hide();
        
        foreach ($fields_to_hide as $field_name) {
            if (isset($_POST[$field_name])) {
                $_POST[$field_name] = '';
            }
            
            if (isset($data[$field_name])) {
                $data[$field_name] = '';
            }
        }
    }
}

/**
 * Prevent the fields from being saved to order meta when they should be hidden
 */
add_action('woocommerce_checkout_update_order_meta', 'hbs_prevent_hidden_fields_save', 10, 1);
function hbs_prevent_hidden_fields_save($order_id) {
    if (hbs_cart_contains_excluded_category_products()) {
        $fields_to_hide = hbs_get_fields_to_hide();
        $order = wc_get_order($order_id);
        
        foreach ($fields_to_hide as $field_name) {
            delete_post_meta($order_id, '_' . $field_name);
            delete_post_meta($order_id, $field_name);
            
            if ($order) {
                $order->delete_meta_data('_' . $field_name);
                $order->delete_meta_data($field_name);
            }
        }
        
        if ($order) {
            $order->save();
        }
    }
}

/**
 * Remove fields from emails
 */
add_filter('woocommerce_email_order_meta_fields', 'hbs_remove_hidden_fields_from_emails', 10, 3);
function hbs_remove_hidden_fields_from_emails($fields, $sent_to_admin, $order) {
    if (hbs_order_contains_excluded_category_products($order)) {
        $fields_to_hide = hbs_get_fields_to_hide();
        
        foreach ($fields_to_hide as $field_name) {
            unset($fields[$field_name]);
            unset($fields['_' . $field_name]);
            
            $field_without_prefix = str_replace('billing_', '', $field_name);
            unset($fields[$field_without_prefix]);
        }
    }
    
    return $fields;
}

/**
 * Remove from formatted billing address
 */
add_filter('woocommerce_order_formatted_billing_address', 'hbs_remove_hidden_fields_from_billing_address', 10, 2);
function hbs_remove_hidden_fields_from_billing_address($address, $order) {
    if (hbs_order_contains_excluded_category_products($order)) {
        $fields_to_hide = hbs_get_fields_to_hide();
        
        foreach ($fields_to_hide as $field_name) {
            unset($address[$field_name]);
            
            $field_without_prefix = str_replace('billing_', '', $field_name);
            unset($address[$field_without_prefix]);
        }
    }
    return $address;
}

/**
 * Remove from admin order display
 */
add_filter('woocommerce_admin_billing_fields', 'hbs_remove_hidden_fields_from_admin_display', 10, 1);
function hbs_remove_hidden_fields_from_admin_display($fields) {
    global $theorder;
    
    if ($theorder && hbs_order_contains_excluded_category_products($theorder)) {
        $fields_to_hide = hbs_get_fields_to_hide();
        
        foreach ($fields_to_hide as $field_name) {
            unset($fields[$field_name]);
            
            $field_without_prefix = str_replace('billing_', '', $field_name);
            unset($fields[$field_without_prefix]);
        }
    }
    
    return $fields;
}

/**
 * Dynamically handle field processing during checkout to prevent errors
 * Uses a generic hook instead of hardcoding field names
 */
add_action('init', 'hbs_register_field_processing_filters');
function hbs_register_field_processing_filters() {
    $fields_to_hide = hbs_get_fields_to_hide();
    foreach ($fields_to_hide as $field_name) {
        add_filter('woocommerce_process_checkout_field_' . $field_name, 'hbs_process_hidden_field_value', 10, 1);
    }
}

function hbs_process_hidden_field_value($value) {
    if (hbs_cart_contains_excluded_category_products()) {
        return '';
    }
    return $value;
}

/**
 * Additional cleanup - remove from order confirmation display
 */
add_action('woocommerce_order_details_after_customer_details', 'hbs_hide_fields_in_order_confirmation');
function hbs_hide_fields_in_order_confirmation() {
    if (!is_wc_endpoint_url('order-received') && !is_wc_endpoint_url('view-order')) {
        return;
    }
    
    $order_id = get_query_var('order-received') ?: get_query_var('view-order');
    
    if (!$order_id) {
        return;
    }
    
    $order = wc_get_order($order_id);
    if (!$order || !hbs_order_contains_excluded_category_products($order)) {
        return;
    }
    
    $fields_to_hide = hbs_get_fields_to_hide();
    // Build JS keywords dynamically from field names
    $js_keywords = array();
    foreach ($fields_to_hide as $field_name) {
        $clean = str_replace('billing_', '', $field_name);
        $js_keywords[] = strtolower($clean);
        $js_keywords[] = strtolower(str_replace('_', ' ', $clean));
    }
    $js_keywords = array_unique($js_keywords);
    ?>
    <script>
    jQuery(document).ready(function($) {
        var fieldsToHide = <?php echo json_encode(array_values($js_keywords)); ?>;
        
        $('.woocommerce-customer-details p').each(function() {
            var text = $(this).text().toLowerCase();
            for (var i = 0; i < fieldsToHide.length; i++) {
                if (text.indexOf(fieldsToHide[i]) !== -1) {
                    $(this).hide();
                    break;
                }
            }
        });
        
        $('.woocommerce-customer-details dt').each(function() {
            var text = $(this).text().toLowerCase();
            for (var i = 0; i < fieldsToHide.length; i++) {
                if (text.indexOf(fieldsToHide[i]) !== -1) {
                    $(this).hide();
                    $(this).next('dd').hide();
                    break;
                }
            }
        });
        
        $('.woocommerce-customer-details th').each(function() {
            var text = $(this).text().toLowerCase();
            for (var i = 0; i < fieldsToHide.length; i++) {
                if (text.indexOf(fieldsToHide[i]) !== -1) {
                    $(this).closest('tr').hide();
                    break;
                }
            }
        });
    });
    </script>
    <?php
}

/**
 * One-time migration: on activation, if legacy hardcoded slugs exist but no option is saved,
 * seed the option with those categories for backward compatibility.
 */
register_activation_hook(__FILE__, 'hbs_plugin_activate');
function hbs_plugin_activate() {
    $existing = get_option(HBS_OPTION_NAME, false);
    
    // Only seed if option has never been set
    if ($existing === false) {
        $legacy_slugs = array(
            'frcophth-part-2',
            'frcs-vasc',
            'scfhs',
            'frcophth-part-1',
            'frcophth-refraction-certificate',
        );
        
        $ids = array();
        foreach ($legacy_slugs as $slug) {
            $term = get_term_by('slug', $slug, 'product_cat');
            if ($term && !is_wp_error($term)) {
                $ids[] = $term->term_id;
            }
        }
        
        update_option(HBS_OPTION_NAME, $ids);
    }
    
    // Seed default fields if not set
    if (get_option(HBS_FIELDS_OPTION_NAME, false) === false) {
        update_option(HBS_FIELDS_OPTION_NAME, array('billing_specialities', 'billing_exam_date'));
    }
}