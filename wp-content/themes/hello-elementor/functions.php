<?php
/**
 * Theme functions and definitions
 *
 * @package HelloElementor
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

define( 'HELLO_ELEMENTOR_VERSION', '3.4.4' );
define( 'EHP_THEME_SLUG', 'hello-elementor' );

define( 'HELLO_THEME_PATH', get_template_directory() );
define( 'HELLO_THEME_URL', get_template_directory_uri() );
define( 'HELLO_THEME_ASSETS_PATH', HELLO_THEME_PATH . '/assets/' );
define( 'HELLO_THEME_ASSETS_URL', HELLO_THEME_URL . '/assets/' );
define( 'HELLO_THEME_SCRIPTS_PATH', HELLO_THEME_ASSETS_PATH . 'js/' );
define( 'HELLO_THEME_SCRIPTS_URL', HELLO_THEME_ASSETS_URL . 'js/' );
define( 'HELLO_THEME_STYLE_PATH', HELLO_THEME_ASSETS_PATH . 'css/' );
define( 'HELLO_THEME_STYLE_URL', HELLO_THEME_ASSETS_URL . 'css/' );
define( 'HELLO_THEME_IMAGES_PATH', HELLO_THEME_ASSETS_PATH . 'images/' );
define( 'HELLO_THEME_IMAGES_URL', HELLO_THEME_ASSETS_URL . 'images/' );

if ( ! isset( $content_width ) ) {
	$content_width = 800; // Pixels.
}

if ( ! function_exists( 'hello_elementor_setup' ) ) {
	/**
	 * Set up theme support.
	 *
	 * @return void
	 */
	function hello_elementor_setup() {
		if ( is_admin() ) {
			hello_maybe_update_theme_version_in_db();
		}

		if ( apply_filters( 'hello_elementor_register_menus', true ) ) {
			register_nav_menus( [ 'menu-1' => esc_html__( 'Header', 'hello-elementor' ) ] );
			register_nav_menus( [ 'menu-2' => esc_html__( 'Footer', 'hello-elementor' ) ] );
		}

		if ( apply_filters( 'hello_elementor_post_type_support', true ) ) {
			add_post_type_support( 'page', 'excerpt' );
		}

		if ( apply_filters( 'hello_elementor_add_theme_support', true ) ) {
			add_theme_support( 'post-thumbnails' );
			add_theme_support( 'automatic-feed-links' );
			add_theme_support( 'title-tag' );
			add_theme_support(
				'html5',
				[
					'search-form',
					'comment-form',
					'comment-list',
					'gallery',
					'caption',
					'script',
					'style',
					'navigation-widgets',
				]
			);
			add_theme_support(
				'custom-logo',
				[
					'height'      => 100,
					'width'       => 350,
					'flex-height' => true,
					'flex-width'  => true,
				]
			);
			add_theme_support( 'align-wide' );
			add_theme_support( 'responsive-embeds' );

			/*
			 * Editor Styles
			 */
			add_theme_support( 'editor-styles' );
			add_editor_style( 'editor-styles.css' );

			/*
			 * WooCommerce.
			 */
			if ( apply_filters( 'hello_elementor_add_woocommerce_support', true ) ) {
				// WooCommerce in general.
				add_theme_support( 'woocommerce' );
				// Enabling WooCommerce product gallery features (are off by default since WC 3.0.0).
				// zoom.
				add_theme_support( 'wc-product-gallery-zoom' );
				// lightbox.
				add_theme_support( 'wc-product-gallery-lightbox' );
				// swipe.
				add_theme_support( 'wc-product-gallery-slider' );
			}
		}
	}
}
add_action( 'after_setup_theme', 'hello_elementor_setup' );

function hello_maybe_update_theme_version_in_db() {
	$theme_version_option_name = 'hello_theme_version';
	// The theme version saved in the database.
	$hello_theme_db_version = get_option( $theme_version_option_name );

	// If the 'hello_theme_version' option does not exist in the DB, or the version needs to be updated, do the update.
	if ( ! $hello_theme_db_version || version_compare( $hello_theme_db_version, HELLO_ELEMENTOR_VERSION, '<' ) ) {
		update_option( $theme_version_option_name, HELLO_ELEMENTOR_VERSION );
	}
}

if ( ! function_exists( 'hello_elementor_display_header_footer' ) ) {
	/**
	 * Check whether to display header footer.
	 *
	 * @return bool
	 */
	function hello_elementor_display_header_footer() {
		$hello_elementor_header_footer = true;

		return apply_filters( 'hello_elementor_header_footer', $hello_elementor_header_footer );
	}
}

if ( ! function_exists( 'hello_elementor_scripts_styles' ) ) {
	/**
	 * Theme Scripts & Styles.
	 *
	 * @return void
	 */
	function hello_elementor_scripts_styles() {
		if ( apply_filters( 'hello_elementor_enqueue_style', true ) ) {
			wp_enqueue_style(
				'hello-elementor',
				HELLO_THEME_STYLE_URL . 'reset.css',
				[],
				HELLO_ELEMENTOR_VERSION
			);
		}

		if ( apply_filters( 'hello_elementor_enqueue_theme_style', true ) ) {
			wp_enqueue_style(
				'hello-elementor-theme-style',
				HELLO_THEME_STYLE_URL . 'theme.css',
				[],
				HELLO_ELEMENTOR_VERSION
			);
		}

		if ( hello_elementor_display_header_footer() ) {
			wp_enqueue_style(
				'hello-elementor-header-footer',
				HELLO_THEME_STYLE_URL . 'header-footer.css',
				[],
				HELLO_ELEMENTOR_VERSION
			);
		}
	}
}
add_action( 'wp_enqueue_scripts', 'hello_elementor_scripts_styles' );

if ( ! function_exists( 'hello_elementor_register_elementor_locations' ) ) {
	/**
	 * Register Elementor Locations.
	 *
	 * @param ElementorPro\Modules\ThemeBuilder\Classes\Locations_Manager $elementor_theme_manager theme manager.
	 *
	 * @return void
	 */
	function hello_elementor_register_elementor_locations( $elementor_theme_manager ) {
		if ( apply_filters( 'hello_elementor_register_elementor_locations', true ) ) {
			$elementor_theme_manager->register_all_core_location();
		}
	}
}
add_action( 'elementor/theme/register_locations', 'hello_elementor_register_elementor_locations' );

if ( ! function_exists( 'hello_elementor_content_width' ) ) {
	/**
	 * Set default content width.
	 *
	 * @return void
	 */
	function hello_elementor_content_width() {
		$GLOBALS['content_width'] = apply_filters( 'hello_elementor_content_width', 800 );
	}
}
add_action( 'after_setup_theme', 'hello_elementor_content_width', 0 );

if ( ! function_exists( 'hello_elementor_add_description_meta_tag' ) ) {
	/**
	 * Add description meta tag with excerpt text.
	 *
	 * @return void
	 */
	function hello_elementor_add_description_meta_tag() {
		if ( ! apply_filters( 'hello_elementor_description_meta_tag', true ) ) {
			return;
		}

		if ( ! is_singular() ) {
			return;
		}

		$post = get_queried_object();
		if ( empty( $post->post_excerpt ) ) {
			return;
		}

		echo '<meta name="description" content="' . esc_attr( wp_strip_all_tags( $post->post_excerpt ) ) . '">' . "\n";
	}
}
add_action( 'wp_head', 'hello_elementor_add_description_meta_tag' );

// Settings page
require get_template_directory() . '/includes/settings-functions.php';

// Header & footer styling option, inside Elementor
require get_template_directory() . '/includes/elementor-functions.php';

if ( ! function_exists( 'hello_elementor_customizer' ) ) {
	// Customizer controls
	function hello_elementor_customizer() {
		if ( ! is_customize_preview() ) {
			return;
		}

		if ( ! hello_elementor_display_header_footer() ) {
			return;
		}

		require get_template_directory() . '/includes/customizer-functions.php';
	}
}
add_action( 'init', 'hello_elementor_customizer' );

if ( ! function_exists( 'hello_elementor_check_hide_title' ) ) {
	/**
	 * Check whether to display the page title.
	 *
	 * @param bool $val default value.
	 *
	 * @return bool
	 */
	function hello_elementor_check_hide_title( $val ) {
		if ( defined( 'ELEMENTOR_VERSION' ) ) {
			$current_doc = Elementor\Plugin::instance()->documents->get( get_the_ID() );
			if ( $current_doc && 'yes' === $current_doc->get_settings( 'hide_title' ) ) {
				$val = false;
			}
		}
		return $val;
	}
}
add_filter( 'hello_elementor_page_title', 'hello_elementor_check_hide_title' );

/**
 * BC:
 * In v2.7.0 the theme removed the `hello_elementor_body_open()` from `header.php` replacing it with `wp_body_open()`.
 * The following code prevents fatal errors in child themes that still use this function.
 */
if ( ! function_exists( 'hello_elementor_body_open' ) ) {
	function hello_elementor_body_open() {
		wp_body_open();
	}
}

require HELLO_THEME_PATH . '/theme.php';

HelloTheme\Theme::instance();




// phone number validation for elementor 

// add_action( 'elementor_pro/forms/validation/tel', function( $field, $record, $ajax_handler ) {
// // Match this format 123-456-7890
// if ( preg_match( '/^\d{6,14}$/', $field['value'] ) !== 1 ) {
// $ajax_handler->add_error( $field['id'], 'Please enter a valid Phone number' );
// }
// }, 10, 3 );

// Remove Quanity Selector from woommerece
function custom_remove_all_quantity_fields( $return, $product ) {return true;}
add_filter( 'woocommerce_is_sold_individually','custom_remove_all_quantity_fields', 10, 2 );

// Change the Buy Now text to Enroll Now
function change_buy_now_button_text( $button_text ) {
    return 'Enrol Now'; // Replace 'New Button Text' with your desired text
}
add_filter( 'woocommerce_product_single_add_to_cart_text', 'change_buy_now_button_text' );
add_filter( 'woocommerce_product_add_to_cart_text', 'change_buy_now_button_text' );


 add_filter( 'woocommerce_get_price_html','maybe_hide_price',10,2);
function maybe_hide_price($price_html, $product){
     if( $product->get_price() == 0 && !is_admin() ){
          return ''; //or return 'Any text'
     }
     return $price_html;
 } 
// //Make Woocommerce Email to be send in BCC and CC
// add_filter( 'woocommerce_email_headers', 'codeamend_email_add_cc_bcc', 9999, 3 );
 
// function codeamend_email_add_cc_bcc( $headers, $email_id, $order ) {
//     if ( 'customer_completed_order' == $email_id ) {
//         $headers .= "Cc: Name <mk@staging.prepmedico.com>\r\n"; // Remove if not needed
//         $headers .= "Bcc: Name <karthik@tier2.digital,>\r\n"; // Remove if not needed
// 		  $headers .= "Bcc: Name <priya@tier2.digital>\r\n"; // Remove if not needed
//     }
//     return $headers;
// } 
// 
// 
// hide woocommerce price for vaeration
//Hide “From:$X”
add_filter('woocommerce_get_price_html', 'lw_hide_variation_price', 10, 2);
function lw_hide_variation_price( $v_price, $v_product ) {
$v_product_types = array( 'variable');
if ( in_array ( $v_product->product_type, $v_product_types ) && !(is_shop()) ) {
return '';
}
// return regular price
return $v_price;
}

// Allow alphanumeric characters in WooCommerce pin code fields
function custom_allow_alphanumeric_postcode($fields) {
    $fields['postcode']['validate'] = array('alphanumeric');
    $fields['shipping_postcode']['validate'] = array('alphanumeric');

    return $fields;
}
add_filter('woocommerce_default_address_fields', 'custom_allow_alphanumeric_postcode');

// Add alphanumeric validation rule for post code in woocommerce
function custom_validate_alphanumeric($valid, $value) {
    if ($valid && !preg_match('/^[a-zA-Z0-9]+$/', $value)) {
        $valid = false;
    }
    
    return $valid;
}
add_filter('woocommerce_form_field_valid_alphanumeric', 'custom_validate_alphanumeric', 10, 2);




//make the error come below the text fields
add_filter( 'woocommerce_form_field', 'bbloomer_checkout_fields_in_label_error', 10, 4 );
 
function bbloomer_checkout_fields_in_label_error( $field, $key, $args, $value ) {
   if ( strpos( $field, '</label>' ) !== false && $args['required'] ) {
      $error = '<span class="error" style="display:none">';
      $error .= sprintf( __( '%s is a required field.', 'woocommerce' ), $args['label'] );
      $error .= '</span>';
      $field = substr_replace( $field, $error, strpos( $field, '</label>' ), 0);
   }
   return $field;
}


// change the text of "product" to course in the product table in the Email 
function change_woocommerce_email_text( $translated_text, $text, $domain ) {
    switch ( $translated_text ) {
        case 'Product':
            $translated_text = 'Course/Session';
            break;
    }
    return $translated_text;
}
add_filter( 'gettext', 'change_woocommerce_email_text', 20, 3 );



add_filter( 'woocommerce_email_customer_details_fields', 'custom_email_customer_details_fields', 10, 3 );
function custom_email_customer_details_fields( $fields, $sent_to_admin, $order ) {
    // Change 'billing_address_1' to 'billing_address_2' if needed
    $fields['billing']['address_1']['label'] = 'Billing Address';
    return $fields;
}


//Disable the new user notification sent to the site admin
function smartwp_disable_new_user_notifications() {
 //Remove original use created emails
 remove_action( 'register_new_user', 'wp_send_new_user_notifications' );
 remove_action( 'edit_user_created_user', 'wp_send_new_user_notifications', 10, 2 );
 
 //Add new function to take over email creation
 add_action( 'register_new_user', 'smartwp_send_new_user_notifications' );
 add_action( 'edit_user_created_user', 'smartwp_send_new_user_notifications', 10, 2 );
}
function smartwp_send_new_user_notifications( $user_id, $notify = 'user' ) {
 if ( empty($notify) || $notify == 'admin' ) {
 return;
 }elseif( $notify == 'both' ){
 //Only send the new user their email, not the admin
 $notify = 'user';
 }
 wp_send_new_user_notifications( $user_id, $notify );
}
add_action( 'init', 'smartwp_disable_new_user_notifications' );






add_filter( 'gettext', 'change_woocommerce_return_to_shop_text', 20, 3 );

function change_woocommerce_return_to_shop_text( $translated_text, $text, $domain ) {

        switch ( $translated_text ) {

            case 'Return to shop' :

                $translated_text = __( 'Return to courses', 'woocommerce' );
                break;

        }

    return $translated_text;
}

function hide_libb_if_not_logged_in() {
    if (!is_user_logged_in()) {
        echo '<style>#libb { display: none; }</style>';
    }
}
add_action('wp_head', 'hide_libb_if_not_logged_in');







// function hide_payment_method_based_on_product_css_bank_1() {
//     // Specify the target product IDs
//     $target_product_ids = array(20483, 20475, 20470, 20423, 20418, 20411, 20406, 20814, 20564);

//     // Check if any of the target products are in the cart
//     $cart_has_target_product = false;
//     foreach (WC()->cart->get_cart() as $cart_item_key => $cart_item) {
//         if (in_array($cart_item['product_id'], $target_product_ids)) {
//             $cart_has_target_product = true;
//             break;
//         }
//     }

//     // Output custom CSS to hide the payment method class
//     if ($cart_has_target_product) {
//         echo '<style>.payment_method_bacs { display: none !important; }</style>';
//     }
// }
// add_action('wp_head', 'hide_payment_method_based_on_product_css_bank_1');


function show_register_button_based_on_product() {
    global $product;

    // Check if the current page is a single product page
    if (is_product()) {
        $product_id = $product->get_id();
        $product_categories = wp_get_post_terms($product_id, 'product_cat', array('fields' => 'slugs'));

        // Check if the product belongs to the category "Speciality Based Weekend Viva Sessions"
        if (in_array('speciality-based-weekend-viva-sessions', $product_categories, true)) {
            ?>
            <script type="text/javascript">
                jQuery(document).ready(function ($) {
                    // Show the button with the specific ID for the category
                    $('#CPD_text').show();
                });
            </script>
            <?php
        }
    }
}

add_action('wp_footer', 'show_register_button_based_on_product');




// to make the trems and condtion open in new tab in checkout page
function reialesa_woocommerce_checkout_terms_and_conditions() {
  remove_action( 'woocommerce_checkout_terms_and_conditions', 'wc_terms_and_conditions_page_content', 30 );
}
add_action( 'wp', 'reialesa_woocommerce_checkout_terms_and_conditions' );




function show_session_say_based_on_product_id() {
    global $product;

    // Check if the current page is a single product page and the product ID is 24827
    if (is_product() && $product->get_id() === 20814 ) {
        ?>
        <script type="text/javascript">
            jQuery(document).ready(function ($) {
                // Show the button with ID "register-btn-24827"
                $('#section-say').show();
            });
        </script>
        <?php
    }
}

add_action('wp_footer', 'show_session_say_based_on_product_id');




function show_session_video_based_on_product_id() {
    global $product;

    // Check if the current page is a single product page and the product ID is 24827
    if (is_product() && $product->get_id() === 24827 ) {
        ?>
        <script type="text/javascript">
            jQuery(document).ready(function ($) {
                // Show the button with ID "register-btn-24827"
                $('#section-video').show();
            });
        </script>
        <?php
    }
}

add_action('wp_footer', 'show_session_video_based_on_product_id');






// Country code for United Kingdom defaukt to UK
add_filter( 'default_checkout_billing_country', 'set_default_checkout_country' );

function set_default_checkout_country() {
    return 'GB'; // Country code for United Kingdom
}

add_filter('woocommerce_get_availability_text', 'themeprefix_change_soldout', 10, 2 );



/**
* Change Sold Out Text to Something Else
*/
function themeprefix_change_soldout ( $text, $product) {
if ( !$product->is_in_stock() ) {
$text = '<div class="Registration">Registration opening soon </div>';
}
return $text;
}

///////// End here //////////////////

// Custom code to calculate tax only for IN
add_action('wp_footer', 'custom_calculate_price_including_tax_script');

function custom_calculate_price_including_tax_script() {
    if (is_checkout() && !is_wc_endpoint_url()) { ?>
        <script type="text/javascript">
            jQuery(function($) {
                // Function to recalculate cart totals when country is changed
                $('select#billing_country').change(function(){
                    var country = $(this).val();
                    if(country === 'IN') {
                        $('body').trigger('update_checkout');
                    }
                });
            });
        </script>
    <?php }
}






// change subject of admin 
// Hook into the WooCommerce new order email subject

add_filter( 'woocommerce_email_subject_new_order', 'custom_new_order_email_subject', 10, 2 );

function custom_new_order_email_subject( $subject, $order ) {
    // Ensure we have a valid order object
    if ( ! is_a( $order, 'WC_Order' ) ) {
        return $subject;
    }

    $products = array();

    // Loop through each item in the order
    foreach ( $order->get_items() as $item_id => $item ) {
        $product = $item->get_product();

        if ( $product ) {
            // Get the product name and strip HTML tags
            $product_name = wp_strip_all_tags( $product->get_name() );
            $products[] = $product_name;
        }
    }

    // Remove duplicate product names
    $products = array_unique( $products );

    if ( ! empty( $products ) ) {
        // Convert the products array to a comma-separated string
        $products_list = implode( ', ', $products );

        // Customize the subject line format
        // Example: "New Order (#1234) - Product A, Product B"
        $subject .= ' - ' . $products_list;
    }

    return $subject;
}

// Ends Here





// // Email for New Orders Brochure 
// add_filter( 'woocommerce_email_attachments', 'custom_attach_pdf_to_emails', 10, 4 );

// function custom_attach_pdf_to_emails( $attachments, $email_id, $order, $email ) {
//     // Ensure $order is a valid WC_Order object
//     if ( ! $order instanceof WC_Order ) {
//         return $attachments;
//     }

//     // List of email IDs for customer notifications
//     $customer_emails = array( 
//         'customer_on_hold_order', 
//         'customer_processing_order', 
//         'customer_completed_order', 
//         'customer_invoice', 
//         'customer_refunded_order'
//     );

//     // Exit if it's not a customer email
//     if ( ! in_array( $email_id, $customer_emails ) ) {
//         return $attachments;
//     }

//     // Initialize variables
//     $upload_dir = wp_upload_dir();
//     $frcs_vasc_pdf = $upload_dir['basedir'] . "/2024/12/9th-FRCS-JCIE_JSCFE-General-Surgery-Section-2-Course-Brochure.pdf"; // Update the path for "FRCS – VASC"
//     $default_pdf = $upload_dir['basedir'] . "/2024/08/8th-FRCS-Course-Brochure-2.pdf";

//     // Check products in the order
//     $has_frcs_vasc_product = false;

//     foreach ( $order->get_items() as $item ) {
//         $product_id = $item->get_product_id();
//         $product_categories = wp_get_post_terms( $product_id, 'product_cat', array( 'fields' => 'names' ) );

//         if ( in_array( 'FRCS – VASC', $product_categories ) ) {
//             $has_frcs_vasc_product = true;
//             break;
//         }
//     }

//     // Attach appropriate PDF based on product category
//     if ( $has_frcs_vasc_product ) {
//         $attachments[] = $frcs_vasc_pdf;
//     } else {
//         $attachments[] = $default_pdf;
//     }

//     return $attachments;
// }

// Email Ends Here 



// Custom code to added to Close Regisrtations on added Date
// Hook to check product expiration on each page load
add_action('woocommerce_before_single_product', 'check_product_expiration_status');
function check_product_expiration_status() {
    global $post;
    if (!$post || $post->post_type !== 'product') {
        return;
    }

    // Get the expiration date for the product
    $expiration_date = get_post_meta($post->ID, '_expiration_date', true);
    
    if ($expiration_date) {
        // Convert dates to timestamps for accurate comparison
        $current_timestamp = strtotime(current_time('Y-m-d')); // Use WP's current_time instead of PHP's date
        $expiration_timestamp = strtotime($expiration_date);

        // Only mark out of stock if current date is after the expiration date
        if ($current_timestamp > $expiration_timestamp) {
            // Product has expired
            $product = wc_get_product($post->ID);
            if ($product->is_type('variable')) {
                // For variable product, get all variations and update each one to out of stock
                $variations = $product->get_children();
                foreach ($variations as $variation_id) {
                    wc_update_product_stock_status($variation_id, 'outofstock');
                }
            }
            wc_update_product_stock_status($post->ID, 'outofstock');
        } else {
            // Product has not expired yet
            $product = wc_get_product($post->ID);
            if ($product->is_type('variable')) {
                // For variable product, get all variations and update each one to in stock
                $variations = $product->get_children();
                foreach ($variations as $variation_id) {
                    wc_update_product_stock_status($variation_id, 'instock');
                }
            }
            wc_update_product_stock_status($post->ID, 'instock');
        }
    }
}

// Add custom field to set Expiration Date
add_action('woocommerce_product_options_general_product_data', 'custom_expiration_date_field');
function custom_expiration_date_field() {
    woocommerce_wp_text_input([
        'id'          => '_expiration_date',
        'label'       => __('Expiration Date', 'woocommerce'),
        'placeholder' => 'YYYY-MM-DD',
        'desc_tip'    => true,
        'description' => __('Set the date when this product should be marked as sold out.'),
        'type'        => 'date',
    ]);
}

// Save the expiration date with validation
add_action('woocommerce_process_product_meta', 'save_custom_expiration_date_field');
function save_custom_expiration_date_field($post_id) {
    $expiration_date = isset($_POST['_expiration_date']) ? sanitize_text_field($_POST['_expiration_date']) : '';
    
    // Validate date format
    if (!empty($expiration_date) && strtotime($expiration_date) === false) {
        return; // Invalid date format
    }
    
    update_post_meta($post_id, '_expiration_date', $expiration_date);
}



///////////// Ends Here Custom code to added to Close Regisrtations on added Date /////////////////


//to make frcs products add to cart work as  product deatils page 
add_filter('woocommerce_loop_add_to_cart_link', 'custom_change_add_to_cart_button', 10, 2);

function custom_change_add_to_cart_button($button, $product) {
    // Check if the current page is "/frcs-general-surgery-new/"
    if (is_page() && get_queried_object()->post_name === 'frcs-general-surgery-new' || get_queried_object()->post_name === '8th-frcs-course'  ) {
        // Get the product's details page URL
        $product_url = get_permalink($product->get_id());

        // Create a "View Details" button
        $button = '<a class="button view-details" href="' . esc_url($product_url) . '">View Details</a>';
    }

    return $button;
}



//biling Category for checkout
add_action('woocommerce_after_checkout_form', 'add_categories_to_input_field');
function add_categories_to_input_field() {
    if (is_checkout() && WC()->cart) {
        $categories = array();

        // Get cart items
        foreach (WC()->cart->get_cart() as $cart_item) {
            $product_id = $cart_item['product_id'];

            // Get categories for each product
            $product_categories = wp_get_post_terms($product_id, 'product_cat', array('fields' => 'names'));
            $categories = array_merge($categories, $product_categories);
        }

        // Remove duplicate categories
        $categories = array_unique($categories);

        // Create comma-separated list
        $categories_string = implode(', ', $categories);

        // Add JavaScript to populate the input field
        ?>
        <script type="text/javascript">
            document.addEventListener('DOMContentLoaded', function() {
                var categoriesField = document.getElementById('categories');
                if (categoriesField) {
                    categoriesField.value = <?php echo json_encode($categories_string); ?>;
                }
            });
        </script>
        <?php
    }
}


//Email for FRCS VASC Admin
// add_filter('woocommerce_email_headers', 'add_cc_to_new_order_email', 10, 3);

// function add_cc_to_new_order_email($headers, $email_id, $order) {
//     // Only add CC for the new order email
//     if ($email_id === 'new_order') {
//         // Check if the order contains a product from the category 'FRCS – VASC'
//         $has_target_category = false;
//         foreach ($order->get_items() as $item) {
//             $product_id = $item->get_product_id();
//             if (has_term('FRCS – VASC', 'product_cat', $product_id)) {
//                 $has_target_category = true;
//                 break;
//             }
//         }

//         // Add CC email if the category matches
//         if ($has_target_category) {
//             $cc_email = 'Shoaib.saq@gmail.com';
//             $headers .= 'Cc: ' . $cc_email . "\r\n";
//         }
//     }
//     return $headers;
// }







// INSTA Carousel //////////////////////////////////////////////

// Flag to track if shortcode is used on this page

/////////////////////////// Ends here //////////////////////////

// Enqueue FontAwesome CSS from CDN properly
function enqueue_fontawesome_css() {
    wp_enqueue_style(
        'fontawesome-css',
        'https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css',
        array(),
        '6.4.0'
    );
}
add_action('wp_enqueue_scripts', 'enqueue_fontawesome_css');


// Output WhatsApp floating button with styles
function floating_whatsapp_button() {
    ?>
    <style>
        .whatsapp-float {
            position: fixed;
            bottom: 95px;
            right: 20px;
            background-color: #25d366;
            color: white !important;
            width: 50px;
            height: 50px;
            border-radius: 50%;
            display: flex;
            justify-content: center;
            align-items: center;
            box-shadow: 2px 2px 10px rgba(0, 0, 0, 0.3);
            text-decoration: none;
            font-size: 25px;
            z-index: 1000;
        }

        .whatsapp-float:hover {
            background-color: #1ebe57 !important;
        }
    </style>
    
    <a href="https://wa.me/+447927802018" class="whatsapp-float" target="_blank" rel="noopener noreferrer">
        <i class="fab fa-whatsapp"></i>
    </a>
    <?php
}
add_action('wp_footer', 'floating_whatsapp_button');




/**
 to Make the Order Confirmation mail to come as bcc for the admins 
 */
 
add_filter('woocommerce_email_headers', 'add_bcc_to_completed_order_email', 9999, 3);

function add_bcc_to_completed_order_email($headers, $email_id, $order) {
    // Only apply to "customer_completed_order" emails and not in admin
    if ('customer_completed_order' === $email_id && !is_admin()) {
        // List of BCC emails (comma-separated)
        $bcc_emails = 'mk@staging.prepmedico.com,shoaib@tier2.digital,support@staging.prepmedico.com';
        
        // Add BCC header
        $headers .= 'Bcc: ' . $bcc_emails . "\r\n";
    }
    return $headers;
}


/**
 * Remove Rank Math SEO Details column from WooCommerce products admin
 */
add_filter('manage_product_posts_columns', 'remove_rank_math_seo_column', 20);
function remove_rank_math_seo_column($columns) {
    if (isset($columns['rank_math_seo_details'])) {
        unset($columns['rank_math_seo_details']);
    }
    return $columns;
}






/**
 * Replace "not applicable to selected products" with
 * "Sorry, this code is valid only for the "<product name>""
 * Works for any coupon that has specific "Products" included.
 */
add_filter( 'woocommerce_coupon_error', function( $message, $error_code, $coupon ) {
    if ( ! $coupon instanceof WC_Coupon ) {
        return $message;
    }

    // Error codes WooCommerce uses when the coupon doesn't match cart items
    $not_applicable_codes = array(
        defined('WC_Coupon::E_WC_COUPON_NOT_APPLICABLE') ? WC_Coupon::E_WC_COUPON_NOT_APPLICABLE : null,
        // Fallbacks for older versions (keep these harmlessly in the list)
        'E_WC_COUPON_NOT_APPLICABLE',
        107,
    );
    $not_applicable_codes = array_filter( $not_applicable_codes );

    // Only change the message for "not applicable" errors AND when the coupon targets products
    if ( in_array( $error_code, $not_applicable_codes, true ) ) {
        $product_ids = array_filter( (array) $coupon->get_product_ids() );

        if ( ! empty( $product_ids ) ) {
            $names = array();
            foreach ( $product_ids as $pid ) {
                $product = wc_get_product( $pid );
                if ( $product ) {
                    $names[] = '"' . wp_strip_all_tags( $product->get_name() ) . '"';
                }
            }

            if ( ! empty( $names ) ) {
                // Show up to 3 names to keep it readable
                $list = count($names) <= 3
                    ? implode(', ', $names)
                    : implode(', ', array_slice($names, 0, 3)) . sprintf( _n( ' and %d other', ' and %d others', count($names) - 3, 'your-textdomain' ), count($names) - 3 );

                return sprintf( __( 'Sorry, this code is valid only for %s.', 'your-textdomain' ), $list );
            }
        }
    }

    return $message;
}, 10, 3 );




/**
 * Force regular price display when sale schedule has ended
 * Add this to your child theme's functions.php file
 */
add_filter('woocommerce_product_get_sale_price', 'force_regular_price_after_sale_end', 10, 2);
add_filter('woocommerce_product_get_price', 'force_regular_price_after_sale_end', 10, 2);

// For product variations
add_filter('woocommerce_product_variation_get_sale_price', 'force_regular_price_after_sale_end', 10, 2);
add_filter('woocommerce_product_variation_get_price', 'force_regular_price_after_sale_end', 10, 2);

function force_regular_price_after_sale_end($price, $product) {
    // Get sale price dates
    $sale_price_dates_from = $product->get_date_on_sale_from();
    $sale_price_dates_to = $product->get_date_on_sale_to();
    
    // Get current time
    $current_time = current_time('timestamp');
    
    // Check if sale has ended
    if ($sale_price_dates_to && $current_time > $sale_price_dates_to->getTimestamp()) {
        // Sale has ended, return regular price
        return $product->get_regular_price();
    }
    
    // Check if sale hasn't started yet
    if ($sale_price_dates_from && $current_time < $sale_price_dates_from->getTimestamp()) {
        // Sale hasn't started, return regular price
        return $product->get_regular_price();
    }
    
    return $price;
}

/**
 * Also clear the sale price from database after sale ends (optional but recommended)
 * This runs daily via WP-Cron
 */
add_action('init', 'schedule_clear_expired_sales');
function schedule_clear_expired_sales() {
    if (!wp_next_scheduled('clear_expired_sale_prices')) {
        wp_schedule_event(time(), 'daily', 'clear_expired_sale_prices');
    }
}

add_action('clear_expired_sale_prices', 'clear_expired_sale_prices_callback');
function clear_expired_sale_prices_callback() {
    $args = array(
        'post_type' => array('product', 'product_variation'),
        'posts_per_page' => -1,
        'meta_query' => array(
            array(
                'key' => '_sale_price_dates_to',
                'value' => current_time('timestamp'),
                'compare' => '<',
                'type' => 'NUMERIC'
            )
        )
    );
    
    $products = get_posts($args);
    
    foreach ($products as $post) {
        $product = wc_get_product($post->ID);
        if ($product) {
            // Clear sale price
            $product->set_sale_price('');
            $product->set_date_on_sale_from('');
            $product->set_date_on_sale_to('');
            $product->save();
        }
    }
}





// * Force regular price display when sale schedule has ended 
// Code ends here




/**
 * Enable menu order for posts and show the Order field in editor
 */
function wp_add_menu_order_to_posts() {
    // Add menu_order support to posts
    add_post_type_support( 'post', 'page-attributes' );
}
add_action( 'init', 'wp_add_menu_order_to_posts' );

/**
 * Add the 'Order' field in Gutenberg (block editor) sidebar for posts
 */
function wp_show_menu_order_in_post_editor() {
    add_meta_box(
        'pageparentdiv',
        __('Page Attributes'),
        'page_attributes_meta_box',
        'post',
        'side',
        'default'
    );
}
add_action( 'add_meta_boxes', 'wp_show_menu_order_in_post_editor' );


// Send fatal error notification emails to multiple admins
add_action( 'wp_fatal_error_handler_enabled', function() {
    add_action( 'shutdown', function() {
        $error = error_get_last();
        if ( $error !== null && $error['type'] === E_ERROR ) {
            $emails = array(
                'shoaib@tier2.digital',
                'sourav@tier2.digital',
                'karthik@tier2.digital',
            );

            $subject = '⚠️ WordPress Fatal Error on ' . get_bloginfo( 'name' );
            $message = "A fatal error occurred on your site:\n\n" . print_r( $error, true ) . "\n\nURL: " . home_url();

            wp_mail( $emails, $subject, $message );
        }
    });
});



// to make the add to cart btn to open the product deatils page 
add_filter('woocommerce_loop_add_to_cart_link', 'redirect_add_to_cart_to_product_page', 10, 2);

function redirect_add_to_cart_to_product_page($button, $product) {
    // Check if we are NOT on a single product page
    if (!is_product()) {
        $product_url = get_permalink($product->get_id());

        // Replace the button with a link to the product page
        $button = '<a href="' . esc_url($product_url) . '" class="button add_to_cart_button">Enrol Now</a>';
    }

    return $button;
}




// Hide all menus except FluentCRM for Authors
add_action('admin_menu', function() {
    if (current_user_can('author') && !current_user_can('editor')) {
        remove_menu_page('hostinger');                      // Hostinger
        remove_menu_page('index.php');                      // Dashboard
        remove_menu_page('edit.php');                       // Posts
        remove_menu_page('upload.php');                     // Media
        remove_menu_page('edit-comments.php');              // Comments
        remove_menu_page('edit.php?post_type=elementor_library'); // Elementor Library
        remove_menu_page('edit.php?post_type=careers');     // Careers
        remove_menu_page('edit.php?post_type=faculty');     // Faculty
        remove_menu_page('tools.php');                      // Tools
        remove_menu_page('profile.php');                    // Profile
    }
}, 999);

// Hide admin bar for Authors
add_filter('show_admin_bar', function($show) {
    if (current_user_can('author') && !current_user_can('editor')) {
        return false;
    }
    return $show;
});

// Hide admin bar with CSS
add_action('admin_head', function() {
    if (current_user_can('author') && !current_user_can('editor')) {
        echo '<style>#wpadminbar { display: none !important; } html.wp-toolbar { padding-top: 0 !important; }</style>';
    }
});







add_action('template_redirect', function () {
    if ( is_product_category() || is_author() ) {
        wp_redirect(home_url(), 301);
        exit;
    }
});






// Function to calculate price including tax for India
add_action('woocommerce_before_calculate_totals', 'custom_calculate_price_including_tax');

function custom_calculate_price_including_tax($cart) {
    
 $cart = WC()->cart;
	// Get the customer's billing address country
    $customer_country = WC()->customer->get_billing_country();

    // Check if the customer's country is India
    if ($customer_country === 'IN') {
        foreach ($cart->get_cart() as $cart_item_key => $cart_item) {
            $product = $cart_item['data'];
            $price_excluding_tax = $product->get_price(); // Get the price exclusive of tax
            
            // Calculate the price including tax (considering 18% tax rate for India)
            $price_including_tax = $price_excluding_tax /(1+ 0.18); // 18% tax rate
            
            // Set the new price including tax
            $cart_item['data']->set_price($price_including_tax);

		
        }
    }
}
add_action('woocommerce_save_cart_action','custom_calculate_price_including_tax');

/**
 * Enable menu order for posts and faculty CPT
 */
function wp_add_menu_order_to_cpt() {
    // Add menu_order support to posts
    add_post_type_support( 'post', 'page-attributes' );
    
    // Add menu_order support to faculty CPT
    add_post_type_support( 'faculty', 'page-attributes' );
}
add_action( 'init', 'wp_add_menu_order_to_cpt' );

/**
 * Add the 'Order' field in Gutenberg (block editor) sidebar for posts and faculty
 */
function wp_show_menu_order_in_editor() {
    add_meta_box(
        'pageparentdiv',
        __('Page Attributes'),
        'page_attributes_meta_box',
        'post',
        'side',
        'default'
    );
    
    add_meta_box(
        'pageparentdiv',
        __('Page Attributes'),
        'page_attributes_meta_box',
        'faculty',
        'side',
        'default'
    );
}
add_action( 'add_meta_boxes', 'wp_show_menu_order_in_editor' );

add_action('template_redirect', function () {

    $redirects = [
        'posterior-segment-osce-investigation-2' => '/product/posterior-segment/',
        'neuro-ophthalmology-investigations-1'   => '/product/neuro-ophthalmology/',
        'orbit-attitudes-ethics-health-promotion' => '/product/orbit-strabismus/',
        'anterior-segment-glaucoma-and-lids-communication' => '/product/anterior-segment/',
		
    ];

    $request_uri = trim($_SERVER['REQUEST_URI'], '/');

    if (isset($redirects[$request_uri])) {
        wp_redirect(home_url($redirects[$request_uri]), 301);
        exit;
    }

});

add_filter('elementor/query/query_args', function($query_args, $widget) {
    if ($widget->get_name() === 'loop-grid') {
        $query_args['orderby'] = array(
            'menu_order' => 'ASC',
            'date'       => 'DESC'
        );
    }
    return $query_args;
}, 10, 2);

