<?php
header('X-PrepMedico-Dropin: loaded');


/**
 * PrepMedico Advanced Cache Drop-in
 * Version: 6.17.0
 *
 * LOCATION: wp-content/advanced-cache.php  (NOT the plugin folder)
 *
 * This file is loaded by WordPress very early — before wp-settings.php defines
 * ABSPATH or WP_CONTENT_DIR. That is why:
 *   - We use __DIR__ instead of WP_CONTENT_DIR
 *   - We do NOT check defined('ABSPATH') — it is always false at this stage
 *   - We do NOT use any WordPress functions
 *
 * Bug history (documented in prepmedico-performance-optimization.md):
 *   v5.x: had `if (!defined('ABSPATH')) return;` — killed every cache hit
 *   v6.3: removed ABSPATH check, replaced WP_CONTENT_DIR with __DIR__
 *
 * HOW IT WORKS:
 *   1. Build a cache key from scheme + host + URI + device type (mobile/desktop)
 *   2. Look for a matching .html file in wp-content/cache/prepmedico/
 *   3. If found and not stale (1 hour TTL): serve it directly and exit
 *   4. If not found: let WordPress boot normally; the plugin will write cache
 *
 * Cache files are written by the plugin's save_to_cache() method.
 * Cache files are invalidated by the plugin's purge_all_cache() method.
 */

// ── Safety: only run on GET requests with no query string ────────────────────
if (
    ! isset( $_SERVER['REQUEST_METHOD'] ) ||
    $_SERVER['REQUEST_METHOD'] !== 'GET'
) {
    return;
}

// Do not serve cache when query string is present (search, preview, wc-ajax etc.)
$query_string = isset( $_SERVER['QUERY_STRING'] ) ? $_SERVER['QUERY_STRING'] : '';
if ( ! empty( $query_string ) ) {
    return;
}

// Do not serve cache to logged-in users (WordPress sets these cookies)
foreach ( $_COOKIE as $name => $value ) {
    if (
        strpos( $name, 'wordpress_logged_in' ) === 0 ||
        strpos( $name, 'wp-postpass_' ) === 0 ||
        strpos( $name, 'woocommerce_items_in_cart' ) === 0 ||
        strpos( $name, 'woocommerce_cart_hash' ) === 0
    ) {
        return;
    }
}

// ── Build cache key ───────────────────────────────────────────────────────────
$scheme = ( ! empty( $_SERVER['HTTPS'] ) && $_SERVER['HTTPS'] !== 'off' ) ? 'https' : 'http';
$host   = isset( $_SERVER['HTTP_HOST'] ) ? $_SERVER['HTTP_HOST'] : '';
$uri    = isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '/';

// Device detection — must match the plugin's is_mobile_request() logic exactly
$ua     = isset( $_SERVER['HTTP_USER_AGENT'] ) ? strtolower( $_SERVER['HTTP_USER_AGENT'] ) : '';
$device = (
    strpos( $ua, 'mobile' )  !== false ||
    strpos( $ua, 'android' ) !== false ||
    strpos( $ua, 'iphone' )  !== false
) ? 'mobile' : 'desktop';

$cache_key  = md5( $scheme . '://' . $host . $uri ) . '_' . $device;
$cache_dir  = __DIR__ . '/cache/prepmedico';
$cache_file = $cache_dir . '/' . $cache_key . '.html';

// ── Serve from cache if valid ─────────────────────────────────────────────────
if ( file_exists( $cache_file ) ) {
    $age = time() - filemtime( $cache_file );

    // Cache TTL: 1 hour (3600s). Plugin purges on post save anyway.
    if ( $age < 3600 ) {
        $content = file_get_contents( $cache_file );

        if ( $content && strlen( $content ) > 255 ) {
            // Send cache headers
            header( 'Content-Type: text/html; charset=UTF-8' );
            header( 'X-PrepMedico-Cache: HIT' );
            header( 'X-PrepMedico-Device: ' . $device );
            header( 'X-PrepMedico-Age: ' . $age );
            header( 'Cache-Control: public, max-age=300, s-maxage=300, stale-while-revalidate=600' );
            header( 'Vary: Accept-Encoding' );

            echo $content;
            exit;
        }
    }
    // Cache is stale or empty — fall through to WordPress, which will refresh it
}
// Cache miss — WordPress boots normally, plugin writes cache via output buffer
