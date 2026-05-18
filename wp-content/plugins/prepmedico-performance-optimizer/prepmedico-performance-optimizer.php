<?php
/**
 * Plugin Name: PrepMedico Performance Optimizer
 * Description: Performance optimization — auto LCP detection, aggressive CSS deferral, third-party lazy loading, page cache. Targets 80+ mobile PageSpeed.
 * Version: 6.25.0
 * Author: Shoaib Qureshi
 * License: GPL v2 or later
 *
 * CHANGELOG v6.25.0 — Complete Poppins self-hosting (font rendering fix):
 *
 * ROOT CAUSE: Poppins was not rendering on the site because:
 *   1. We strip the Google Fonts CSS link (fonts.googleapis.com/css2?...) — correct,
 *      this eliminates the 750ms render-blocking request.
 *   2. We preload the woff2 files directly — correct, browser downloads them early.
 *   3. BUT: the @font-face declarations with actual src: URLs were MISSING.
 *      Without @font-face src declarations, the browser has the woff2 files in
 *      memory but cannot map them to 'Poppins' — so it falls back to Arial/system.
 *   4. The old fix_font_display() had @font-face{font-family:'Poppins';font-display:optional}
 *      with NO src property — these are invalid @font-face rules that browsers ignore.
 *
 * FIX: fix_font_display() now contains complete @font-face declarations for all
 * Poppins weights used on the site (300, 400, 500, 600, 700 — normal + italic),
 * with direct woff2 src URLs pointing to fonts.gstatic.com (same CDN Google uses).
 * This completely replaces the Google Fonts CSS chain — same font files, zero
 * external CSS request, zero CLS, full Poppins rendering on all text.
 *
 * Weights covered: 300/400/500/600/700 normal + italic (10 @font-face rules total)
 * Subset: Latin (U+0000-00FF + common Unicode ranges)
 * font-display: optional (zero CLS — uses cached font or fallback, never swaps)
 *
 * CHANGELOG v6.24.0 — Self-warming cache (fixes score fluctuation):
 *
 * ROOT CAUSE OF FLUCTUATION: PageSpeed always uses a fresh session = cache MISS.
 * On miss, PHP boots (800ms TTFB), scripts aren't delayed yet = score 55.
 * On hit, cache serves instantly = score 72. The score depends entirely on
 * whether the cache was warm from a previous real visitor.
 *
 * FIX: Cache now warms itself automatically:
 *   1. After ANY purge (save_post, admin clear, theme switch etc.):
 *      wp_schedule_single_event( time() + 2, 'prepmedico_warm_cache' ) fires
 *      warm_cache_async() via WP-Cron 2 seconds later.
 *   2. warm_cache_async() sends TWO non-blocking wp_remote_get() requests:
 *      - Desktop UA → generates and saves desktop cache file
 *      - Mobile UA  → generates and saves mobile cache file
 *   3. Both requests use blocking:false so they fire-and-forget without
 *      slowing down the purge/redirect flow.
 *   4. On plugin activation: schedules warm at +5 seconds.
 *   5. On manual admin-bar clear: schedules immediate warm at time().
 *
 * RESULT: Within 3-5 seconds of any cache clear, both desktop and mobile
 * cache files exist. PageSpeed (which runs 10-30 seconds after you trigger it)
 * will always find a warm cache = consistent high score.
 *
 * NOTE: WP-Cron runs when someone visits the site. On a staging site with
 * low traffic, add this to wp-config.php to use real server cron instead:
 *   define('DISABLE_WP_CRON', true);
 * Then add to cPanel cron: wget -q -O - https://staging.prepmedico.com/wp-cron.php
 * running every 5 minutes.
 *
 * CHANGELOG v6.23.0 — CLS ::before !important fix, cache redirect, composited animations:
 *
 * - FIX: Cache clear redirect now goes back to the page you were on (wp_get_referer)
 *   instead of redirecting to empty /wp-admin/admin.php.
 *
 * - FIX: CLS 0.277 on #MainContainer::before — v6.22's fix didn't work because
 *   Elementor Motion FX creates the ::before via JavaScript (not CSS), so our
 *   critical CSS `content:''` was overridden. v6.23 uses `position:absolute !important`
 *   on both ::before AND ::after pseudo-elements of #MainContainer. This takes them
 *   out of normal document flow with !important override, so even when Motion FX JS
 *   modifies their content/dimensions, they cannot shift any surrounding elements.
 *
 * - FIX: 18 non-composited animations on .wcem-pulse-dot ::before/::after.
 *   These used CSS `width`/`height` animation which can't be GPU-composited.
 *   Override with `transform:scale()` animation which IS compositable — reduces
 *   CLS and improves animation smoothness.
 *
 * CHANGELOG v6.22.0 — CLS 0.299 → target 0 (MainContainer ::before overlay):
 *
 * ROOT CAUSE: PageSpeed identified the #1 CLS culprit as:
 *   div#MainContainer > ::before  — shift score 0.277
 * This is Elementor Motion FX's parallax background overlay. When Motion FX
 * is enabled, Elementor creates a ::before pseudo-element on the container
 * and sizes it via CSS that loads asynchronously. Before that CSS arrives,
 * the ::before has no dimensions and is in normal flow — when Motion FX CSS
 * loads, it suddenly becomes position:absolute with 100% width/height,
 * causing everything below it to shift upward.
 *
 * FIX: Pre-declare the ::before in critical CSS with position:absolute,
 * 100% width/height, and top:0/left:0. Now the overlay is correctly
 * positioned from the very first render — zero shift when Motion FX CSS loads.
 * Also added position:relative to #MainContainer itself so the absolute
 * ::before is anchored correctly.
 *
 * Secondary fix: .elementor-element-c98991c (0.022 shift) also gets
 * position:relative and removed contain:style (same Elementor cascade issue).
 *
 * CHANGELOG v6.21.0 — never_delay bug fix, Google Fonts triple-layer removal:
 *
 * BUG FIX (critical): 'wp-includes' in never_delay protected ~15 scripts from
 *   being delayed. wp-consent-api.min.js, hooks.min.js, i18n.min.js, and others
 *   all live under wp-includes/ — the broad pattern matched them all. Network tree
 *   showed them loading at 1,850-1,964ms on the critical path.
 *   Fix: replaced 'wp-includes' with specific paths ('wp-includes/js/jquery/',
 *   'wp-includes/js/wp-embed'). Added missing delay targets: wp-consent-api.min.js,
 *   hooks.min.js, i18n.min.js, elements-handler.min.js.
 *   Also tightened WooCommerce never_delay from 'woocommerce/assets/js/frontend/cart'
 *   to specific filenames (cart-fragments.min.js, checkout.min.js, add-to-cart.min.js)
 *   because the old pattern was protecting woocommerce.min.js too.
 *
 * Google Fonts removal — now three layers:
 *   Layer 1: wp_enqueue_scripts hook at priority 99 deregisters any enqueued
 *            stylesheet whose src contains fonts.googleapis.com via WP styles API.
 *   Layer 2: Output buffer regex strips <link> tags with googleapis.com in href
 *            (handles both quoted and unquoted href attributes).
 *   Layer 3: Output buffer fallback regex matches any <link> tag containing
 *            'fonts.googleapis.com' anywhere in the tag, regardless of format.
 *
 * CHANGELOG v6.20.0 — Device-specific LCP preload (mobile LCP 7.2s → target 4s):
 * - FIX: Mobile uses a completely different hero image (Frame-2147227259.webp,
 *   42 KiB, 393x1246) than desktop (main-image-scaled-1.webp). The plugin was
 *   preloading ONLY the desktop image for all devices. On mobile, the browser
 *   had to discover the mobile hero after parsing all CSS → 7.2s LCP.
 * - NEW: lcp_images_by_path now supports device-aware entries. Each path can be
 *   either a string (same image for all devices) or an array with 'desktop' and
 *   'mobile' keys. The plugin checks is_mobile_request() to select the right URL.
 * - The mobile hero is only 42 KiB (vs ~140 KiB desktop) — with preload it should
 *   start loading in parallel with the first CSS file, cutting LCP by 2-3s.
 * - Diagnostic comment updated to show device: source=path-map-mobile or
 *   source=path-map-desktop, so you can verify in View Source which image was
 *   preloaded.
 *
 * CHANGELOG v6.19.0 — CSS minification, HTML minification, Kit CSS fix:
 *
 * - REVERT: Kit CSS deferral via JS injection removed. The v6.18 approach had
 *   3 fatal flaws: (1) PCRE regex hit backtracking limit on 83 KiB CSS,
 *   (2) json_encode of 83 KiB CSS created ~160 KiB inline script — MORE
 *   render-blocking than the original CSS, (3) DOMContentLoaded injection
 *   flashed unstyled content. PageSpeed still showed 83.7 KiB unchanged.
 *
 * - NEW: All inline <style> blocks >5 KiB are now minified in the output buffer.
 *   Strips CSS comments, collapses whitespace, removes space around selectors.
 *   Targets the "Minify CSS: Est savings 6.6 KiB" audit on the Kit CSS block.
 *
 * - NEW: HTML minification in output buffer. Strips HTML comments (preserving
 *   IE conditionals and PrepMedico diagnostics), collapses inter-tag whitespace,
 *   removes blank lines. Elementor outputs heavy formatting whitespace — the
 *   245 KiB doc should shrink by 15-25 KiB. This directly improves:
 *   → Speed Index (less HTML to parse = faster progressive rendering)
 *   → HTML parse time (136ms in the diagnostics, should drop)
 *   → Transfer size (even gzipped, less = faster)
 *
 * CHANGELOG v6.18.0 — Elementor Kit CSS deferral, googlesitekit pattern fix, CLS:
 *
 * PROBLEM ANALYSIS (score 43-62, CLS 0.455):
 *
 * 1. Elementor Kit CSS (83.7 KiB inline <style>, 60.3 KiB unused = 72% wasted)
 *    The .elementor-kit-16051 inline style block contains ALL global CSS variables,
 *    typography, spacing, and widget styles for the entire site. Only ~23 KiB is
 *    needed above the fold. We cannot defer an inline <style> tag, but we CAN
 *    extract just the critical CSS variables (colors, fonts) and move the rest to
 *    a deferred <style> injected at end of body via JS. This saves ~60 KiB from
 *    the render-blocking style/layout work (1,219ms in main-thread breakdown).
 *
 * 2. googlesitekit still loading (63ms CPU) despite being in delay_patterns
 *    Pattern 'googlesitekit' matches the script src but the never_delay check
 *    passes it through because the script content includes 'wp-includes'. No —
 *    checking: the actual filename is googlesitekit-consent-mode-bc2e26c...js
 *    which IS matched by 'googlesitekit'. The real issue: it appears as an
 *    INLINE script (no src) that contains googlesitekit config JSON embedded
 *    in the page. The regex `/([\s\S]*?)/` matches inline scripts too — but
 *    inline scripts with googlesitekit config should be delayed as they set up
 *    consent mode which is not needed for render. Fix: ensure inline googlesitekit
 *    config scripts are also matched and delayed.
 *
 * 3. CLS 0.455 — score fluctuation suggests stale cache. When cache misses,
 *    the page serves without device-specific DOM stripping, causing full 4k DOM.
 *    Also: the `contain:layout style` on main#content may be preventing
 *    Elementor from correctly calculating hero height before paint.
 *    Fix: relax contain to just `contain:layout` (removes style containment
 *    which can interfere with Elementor's CSS variable cascade).
 *
 * CHANGELOG v6.17.0 — CLS regression fix + TBT fix + cache diagnosis:
 * - REVERT: widget-mega-menu.min.css restored to render-blocking safelist.
 *   CLS jumped to 0.433 (same as v6.1 regression). The inlined critical menu CSS
 *   is not sufficient — the deferred full CSS loads mid-render and shifts layout.
 *   This is a known-bad trade on this Elementor stack. 660ms render-blocking
 *   is the price of zero CLS from the mega menu.
 * - FIX: widget-nav-menu.min.css also restored (was missing from safelist in v6.13+,
 *   may contribute to nav shift on some pages).
 * - FIX: TBT jumped 20ms→200ms. Root cause: jquery.blockUI.min.js and js.cookie.min.js
 *   were moved from safe_defer_js to delay_patterns in v6.16. These are WooCommerce
 *   scripts that other cart scripts depend on — delaying them until interaction
 *   causes dependent scripts to error and re-execute on interaction, spiking TBT.
 *   Fix: move them back to safe_defer_js (deferred, not interaction-delayed).
 * - NOTE: 800ms TTFB = page cache drop-in not serving cache. See advanced-cache.php
 *   deployment note below. The drop-in must be in wp-content/ (not plugin folder)
 *   and WP_CACHE must be true in wp-config.php.
 *
 * CHANGELOG v6.16.0 — LCP preload, Google Fonts preconnect, Font Awesome, delay list:
 *
 * PROBLEM ANALYSIS from PageSpeed report (score 62, LCP 8.0s):
 *   - fetchpriority=high NOT applied to LCP image (PageSpeed explicitly flagged)
 *     → preload IS in HTML but CDN is serving stale cache. Fix: force preload
 *       into the cached HTML AND ensure it appears before any render-blocking CSS.
 *   - fonts.googleapis.com preconnect STILL in <head> (shown in Preconnected Origins)
 *     → our regex strips the <link rel="stylesheet"> but NOT the <link rel="preconnect">
 *     → browser is still opening a connection to googleapis.com and downloading
 *       the font CSS (visible in network tree: /css2?family= 382ms + 4x woff2 ~1,600ms)
 *     → fix: strip ALL links with fonts.googleapis.com in href, not just stylesheets
 *   - Also remove preconnect to fonts.googleapis.com from add_preconnect() output
 *     (we preload woff2 directly from fonts.gstatic.com — no need for googleapis)
 *   - Font Awesome CDN: font-display not swap → 20ms FCP savings available
 *     → add font-display:swap override for fa- woff2 in font display fix style
 *   - Network tree shows these scripts still loading on critical path (NOT delayed):
 *     woocommerce.min.js, hello-frontend.js, googlesitekit-consent-mode,
 *     instant-page, webpack.runtime (Elementor — can't delay), frontend-modules,
 *     frontend.min.js (Elementor — can't delay), wp-consent-api, sourcebuster,
 *     order-attribution, intlTelInput.js, jquery-blockui, js.cookie
 *     → several of these ARE in delay_patterns already but pattern strings don't
 *       match the actual filenames in the network tree. Fix: tighten pattern matching.
 *   - LCP resource load delay 1,470ms: image preload must be the VERY FIRST tag
 *     in <head> — moved preload_lcp_image hook to priority 0 (before everything).
 *
 * CHANGELOG v6.15.0 — REVERT jQuery footer move (site broken):
 * - REVERT: move_jquery_to_footer() and move_jquery_scripts_in_html() disabled.
 *   Moving jQuery to </body> broke Elementor hero animations, mega menu, and
 *   all interactive widgets. Elementor initialises via inline <script> tags
 *   scattered throughout the <body> HTML — not just on DOMContentLoaded —
 *   so jQuery must be present in <head> before any body HTML renders.
 *   The shim/replay approach cannot cover Elementor's scattered inline scripts
 *   safely. jQuery render-blocking is ~2,780ms we must accept on this stack.
 * - KEEP: widget-mega-menu.min.css deferred (inline critical CSS covers it).
 * - KEEP: Google Fonts removal in process_html() (broadened regex from v6.14).
 *
 * CHANGELOG v6.14.0 — fix jQuery footer move + Google Fonts + server TTFB:
 * - FIX: jQuery move rewritten to use output buffer HTML manipulation.
 *        v6.13 used wp_script_add_data( 'group', 1 ) which silently fails when
 *        Elementor Pro is active (it re-declares jQuery as a <head> dependency).
 *        v6.14 uses preg_replace_callback in process_html() to physically extract
 *        jquery.min.js and jquery-migrate.min.js <script> tags from their current
 *        position and re-inject them just before </body>. This works regardless
 *        of what Elementor does to the enqueue system. Saves ~2,780ms.
 * - FIX: Google Fonts suppression via wp_head ob_start removed.
 *        The nested ob_start() in v6.13 conflicted with Elementor/WooCommerce ob
 *        layers — ob_get_clean() was grabbing the wrong buffer. The main
 *        process_html() output buffer is the only place we manipulate HTML now.
 *        Regex broadened to also strip <link rel="preconnect" href="fonts.googleapis.com">
 *        which the Custom Code snippet adds (browser uses it to prefetch even
 *        without the stylesheet link present). Saves 750ms.
 * - NOTE on 818ms TTFB: If the page cache is working (X-PrepMedico-Cache: HIT)
 *        then TTFB is a server/CDN issue — not solvable in the plugin.
 *        Check: (1) Is advanced-cache.php deployed to wp-content/ (not plugin dir)?
 *               (2) Is WP_CACHE defined as true in wp-config.php?
 *               (3) Visit incognito once to warm cache, then PageSpeed.
 *               (4) DevTools Network → first HTML doc → Response Headers →
 *                   should show X-PrepMedico-Cache: HIT.
 *        If cache is hitting, 818ms TTFB is the Hostinger staging server itself.
 *        Staging servers are intentionally slower — production will be faster.
 *
 * CHANGELOG v6.13.0 — render-blocking requests (target: save 770ms+):
 * - FIX: jQuery + jquery-migrate moved to bottom of <body> via output buffer.
 *        WordPress outputs both in <head> with no defer/async. Moving them to
 *        </body> eliminates their render-blocking entirely (~2,420ms combined).
 *        SAFETY: Elementor initialises on DOMContentLoaded which fires after
 *        body scripts, so this is safe. WooCommerce cart/checkout pages are
 *        excluded (form submission depends on jQuery being ready early).
 *        A compatibility shim at the original <head> position keeps any inline
 *        $(document).ready() calls queued until jQuery loads from body.
 * - FIX: widget-mega-menu.min.css removed from render-blocking safelist.
 *        Critical menu styles (nav structure, hamburger hide/show, mega panel
 *        visibility, cart icon layout) are now inlined into critical CSS.
 *        The full 3.1 KiB file loads asynchronously after paint — saves 660ms.
 *        The FOUC (unstyled <ul>) from v6.1 is prevented by the inline styles.
 * - FIX: Google Fonts regex broadened to catch the Custom Code snippet variant.
 *        Previously stripped Elementor-generated link but not the Custom Code
 *        one (injected via wp_head at priority 1, before our buffer). Added
 *        an additional wp_head hook at priority 0 to capture and suppress it,
 *        plus a more aggressive output buffer regex as belt-and-suspenders.
 *
 * CHANGELOG v6.5.0 — device-specific DOM stripping:
 * - NEW: Homepage is split into a mobile cache and a desktop cache. Elementor
 *        sections marked "hidden on mobile" are physically removed from the
 *        mobile HTML before caching. Sections marked "hidden on desktop" are
 *        removed from the desktop HTML. This halves the effective DOM size per
 *        device (was ~4,010 elements for everyone). Targets the 7,803ms script
 *        evaluation and 3,816ms style/layout time caused by oversized DOM.
 * - Both cache files are written from a single request — no need to visit
 *        from both device types to warm the cache.
 *
 * CHANGELOG v6.4.0 — font chain + JS delay overhaul:
 * - FIX: Removed duplicate preconnect tags (were doubling fonts.googleapis.com).
 * - FIX: Preload Poppins 400+600 woff2 directly, bypassing the 2-hop Google
 *        Fonts CSS chain that cost ~3.7s in the critical path.
 * - FIX: Expanded delay list to include GoogleSiteKit, instant-page, WooCommerce
 *        attribution/consent chain, country-code-field, intl-telephone-input,
 *        jquery-numerator, imagesloaded, jquery.sticky, hello-frontend — all
 *        seen in the network dependency tree taking 3.7-4.7s. None needed for
 *        above-the-fold rendering.
 * - FIX: Tightened never_delay to use path-based patterns so we don't
 *        accidentally protect scripts that merely contain 'elementor' in
 *        their filename without being core Elementor.
 *
 * CHANGELOG v6.2.0 — addressing LCP regression (4.5s → 7.8s on /scfhs/ run):
 * - FIX: LCP image preload now uses hardcoded URL for homepage hero. The
 *        previous auto-detector missed this image because the hero uses
 *        Elementor Motion FX, which stores the background image in a
 *        different settings key than standard backgrounds. Detector also
 *        improved (handles Motion FX, hover bg, inner container bg).
 * - FIX: Page cache now serves anonymous requests with public Cache-Control
 *        headers, overriding WordPress's default no-cache/private. This lets
 *        Hostinger's hCDN cache the HTML at the edge (was 'DYNAMIC' before).
 * - FIX: CLS shifter is <main id="content">, not #MainContainer. Critical
 *        CSS now reserves space on the actual wrapper.
 * - NEW: Diagnostic HTML comment in head shows what the LCP detector found
 *        (or didn't), to ease future debugging.
 *
 * CHANGELOG v6.1.0 — menu FOUC fix:
 * - FIX: widget-mega-menu.min.css and widget-nav-menu.min.css restored to
 *        render-blocking safelist. Deferring them caused mobile menu to
 *        flash as unstyled <ul> tree (visible bullets, raw indentation)
 *        when users tapped the hamburger. Trade ~200ms FCP for reliable
 *        rendering — the visible flash is worse than the metric loss.
 *
 * CHANGELOG v6.0.0 — fixes for new homepage regression (PageSpeed 18 → target 80+):
 * - FIX: LCP element auto-detected per page (was hardcoded to old ID '8d3500c').
 *        New homepage uses MainContainer (704fbcfa); detector now finds it.
 * - FIX: Critical CSS now reserves space for new homepage containers (MainContainer,
 *        c98991c, 704fbcfa) — addresses 0.474 CLS reported by Lighthouse.
 * - FIX: Aggressive CSS deferral — safelist trimmed from 8 files to 3 (frontend,
 *        theme, reset). Mega menu, carousel, header-footer, swiper now defer.
 *        Saves ~1,200ms of render-blocking time per PageSpeed.
 * - FIX: Swiper container dimensions reserved in critical CSS so deferring
 *        swiper.css no longer causes CLS (the regression that originally forced
 *        keeping swiper render-blocking).
 * - FIX: page-transitions.min.js dequeue now tries multiple handle names
 *        (was failing silently on current Elementor Pro version).
 * - FIX: gsap.min.js added to third-party delay patterns (was loading early
 *        and burning 53ms forced reflow).
 * - FIX: Mobile detection aligned between optimizer and advanced-cache drop-in
 *        (page cache was missing on PageSpeed runs due to key mismatch).
 * - FIX: Critical CSS for swiper now reserves min-height so carousels don't
 *        cause CLS while their CSS loads asynchronously.
 *
 * INHERITED FROM v5.x:
 * - Google Fonts via CDN (not broken self-hosted).
 * - YouTube facade (saves ~600KB per embed).
 * - Third-party scripts (BotPenguin, Facebook, Clarity) load on interaction.
 * - Page cache with .htaccess cache headers.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PrepMedico_Performance_Optimizer_V6 {

    /**
     * =========================================================================
     * LCP CONFIGURATION
     * =========================================================================
     *
     * v6.2: Hardcoded URL map is now the FIRST fallback (was last). The
     * homepage hero uses Elementor Motion FX which the auto-detector missed,
     * causing LCP to regress from 4.5s to 7.8s in v6.0/6.1.
     *
     * To configure for a specific page, add an entry to $lcp_images_by_path
     * keyed by the request path. '/' is the homepage. The hardcoded URL
     * wins over auto-detection — set it to '' if you want to force detection.
     */
    /**
     * v6.20: LCP images are now device-aware. Each path entry can be either:
     *   - A string (same image for all devices, backward compatible)
     *   - An array with 'desktop' and 'mobile' keys for device-specific images
     *
     * Mobile uses a different hero image (Frame-2147227259.webp, 42 KiB, 393x1246)
     * vs desktop (main-image-scaled-1.webp). Without the mobile preload, the
     * browser only discovers the mobile hero after parsing all CSS — causing
     * LCP 7.2s on mobile vs 5.0s on desktop.
     */
    private $lcp_images_by_path = array(
        '/' => array(
            'desktop' => 'https://staging.prepmedico.com/wp-content/uploads/2026/04/main-image-scaled-1.webp',
            'mobile'  => 'https://staging.prepmedico.com/wp-content/uploads/2026/04/Frame-2147227259.webp',
        ),
    );

    // Legacy single-URL override (still works, applied if path lookup misses).
    private $lcp_image_url_manual = '';

    // Element ID fallback for auto-detection.
    private $lcp_element_id_fallback = '704fbcfa';

    /**
     * CSS files that MUST stay render-blocking.
     *
     * v6: Trimmed from 8 to 3 files. The rest are deferred — but their
     * dimensions are reserved in critical CSS to prevent CLS.
     *
     * Why these 3 specifically:
     * - frontend.min.css: Elementor's container/flex engine. Page collapses without it.
     * - theme.css: Hello Elementor base typography. Avoids serif flash.
     * - reset.css: CSS reset. Avoids margin/padding flash.
     *
     * v6.1 UPDATE: widget-mega-menu and widget-nav-menu added back. Deferring
     * them caused a brief flash of the mobile menu rendering as an unstyled
     * <ul> tree (visible bullet points, raw indentation) when users tapped
     * the hamburger before the deferred CSS arrived. Reliable rendering >
     * the 200-300ms FCP saving these files cost.
     *
     * Removed (now deferred):
     * - header-footer.css → header is styled by inline critical CSS
     * - swiper.min.css → space reserved in critical CSS, no CLS
     * - e-swiper.min.css → same
     * - widget-carousel-module-base.min.css → same
     * - widget-nested-carousel.min.css → same
     * - widget-testimonial-carousel.min.css → below the fold
     */
    private $keep_render_blocking = array(
        'frontend.min.css',
        'theme.css',
        'reset.css',
        // v6.17: RESTORED — deferring causes CLS 0.433 (confirmed regression in v6.13, v6.16).
        // The inlined critical menu CSS in inline_critical_css() is not sufficient to
        // prevent layout shift when the full file loads asynchronously. These two files
        // together are 4.7 KiB / 1,100ms render-blocking — necessary cost for CLS=0.
        'widget-mega-menu.min.css',
        'widget-nav-menu.min.css',
    );

    /**
     * JS files safe to defer (loaded later but NOT interaction-gated).
     * v6.17: jquery.blockUI and js.cookie restored here from delay_patterns.
     * Moving them to delay_patterns in v6.16 caused TBT to spike (20→200ms):
     * WooCommerce cart scripts depend on both being available before cart
     * fragment refresh fires. Deferring (not delaying) is the safe middle ground.
     */
    private $safe_defer_js = array(
        'jquery.blockUI.min.js',
        'js.cookie.min.js',
    );

    public function __construct() {
        // === PAGE CACHE SYSTEM ===
        register_activation_hook( __FILE__, array( $this, 'activate_page_cache' ) );
        register_deactivation_hook( __FILE__, array( $this, 'deactivate_page_cache' ) );

        // Cache purge hooks
        add_action( 'save_post', array( $this, 'purge_cache_on_post_save' ), 10, 1 );
        add_action( 'comment_post', array( $this, 'purge_all_cache' ) );
        add_action( 'switch_theme', array( $this, 'purge_all_cache' ) );
        add_action( 'customize_save_after', array( $this, 'purge_all_cache' ) );
        add_action( 'woocommerce_product_set_stock', array( $this, 'purge_all_cache' ) );

        // v6.24: Auto-warm cache after purge
        add_action( 'prepmedico_warm_cache', array( $this, 'warm_cache_async' ) );

        // Admin bar
        add_action( 'admin_bar_menu', array( $this, 'add_cache_clear_button' ), 999 );
        add_action( 'admin_init', array( $this, 'handle_cache_clear_request' ) );
        add_action( 'init', array( $this, 'handle_cache_clear_request_frontend' ) );
        add_action( 'admin_notices', array( $this, 'cache_cleared_notice' ) );

        // .htaccess cache headers
        register_activation_hook( __FILE__, array( $this, 'activate_htaccess' ) );
        register_deactivation_hook( __FILE__, array( $this, 'deactivate_htaccess' ) );
        add_action( 'admin_init', array( $this, 'ensure_htaccess_rules' ) );

        // Frontend only below this line
        if ( is_admin() ) {
            return;
        }

        // Page cache
        add_action( 'template_redirect', array( $this, 'maybe_start_page_cache' ), 0 );

        // Output buffer for HTML processing
        add_action( 'template_redirect', array( $this, 'start_buffer' ), 999 );

        // LCP preload — priority 0 = absolute first tag in <head>
        // v6.16: moved from priority 1. The preload must appear before any
        // render-blocking CSS so the browser can fetch the LCP image in parallel.
        // Resource load delay was 1,470ms — getting the preload first saves ~400ms.
        add_action( 'wp_head', array( $this, 'preload_lcp_image' ), 0 );

        // TTFB cleanup
        add_action( 'init', array( $this, 'cleanup_wp_head' ) );

        // Preconnect hints — priority 0 alongside LCP preload
        add_action( 'wp_head', array( $this, 'add_preconnect' ), 0 );

        // Font display fix
        add_action( 'wp_head', array( $this, 'fix_font_display' ), 2 );

        // Critical CSS
        add_action( 'wp_head', array( $this, 'inline_critical_css' ), 2 );

        // v6: Deregister page-transitions — try multiple handle names
        add_action( 'wp_enqueue_scripts', array( $this, 'deregister_problematic_scripts' ), 99 );
        add_action( 'wp_print_scripts', array( $this, 'deregister_problematic_scripts' ), 99 );

        // v6.13/v6.14: Move jQuery to footer — DISABLED in v6.15.
        // Elementor uses inline <script> blocks throughout <body> that call jQuery
        // directly (not via DOMContentLoaded), so moving jQuery breaks all animations
        // and interactive widgets. Left as commented stub for future reference.
        // add_action( 'wp_enqueue_scripts', array( $this, 'move_jquery_to_footer' ), 99 );

        // v6.13: Suppress Google Fonts early hook — replaced by process_html() regex in v6.14
        add_action( 'wp_head', array( $this, 'suppress_google_fonts_early' ), 0 );
    }

    // =========================================================================
    // v6.13: MOVE JQUERY TO FOOTER — eliminates render-blocking in <head>
    // =========================================================================

    /**
     * Move jQuery and jquery-migrate to the footer so they no longer block
     * the initial render. Saves ~2,420ms of render-blocking time.
     *
     * Safety notes:
     * - Elementor's own JS waits for DOMContentLoaded, which fires AFTER all
     *   body scripts. So Elementor initialises fine.
     * - WooCommerce cart/checkout pages are excluded — the checkout form relies
     *   on jQuery being ready before DOMContentLoaded for validation hooks.
     * - A compatibility shim is injected in <head> at the original position.
     *   It provides window.jQuery and $ as deferred proxies so any inline
     *   $(document).ready() or jQuery(...) calls in <head> are queued and
     *   replayed once jQuery finishes loading from the footer.
     *
     * If this causes issues on a specific page, add its URL to the
     * $jquery_footer_skip array below.
     */
    /**
     * move_jquery_to_footer() — v6.14 rewrite.
     *
     * wp_script_add_data( 'group', 1 ) silently fails when Elementor Pro is active:
     * Elementor registers jQuery as a dependency of scripts it prints in <head>,
     * causing WP's script printer to keep jQuery in <head> regardless of the flag.
     *
     * The reliable approach: manipulate the final HTML in the output buffer —
     * find the jquery.min.js and jquery-migrate.min.js <script> tags, remove them
     * from their current position, and re-inject them just before </body>.
     * A shim in <head> queues early $(fn) calls so they replay once jQuery loads.
     *
     * This method only registers the wp_head shim. Actual movement is in
     * move_jquery_scripts_in_html(), called from process_html().
     */
    public function move_jquery_to_footer() {
        // Skip WooCommerce transactional pages — jQuery must be head-ready there
        if ( function_exists( 'is_checkout' ) && is_checkout() ) { return; }
        if ( function_exists( 'is_cart' )     && is_cart() )     { return; }
        if ( function_exists( 'is_account_page' ) && is_account_page() ) { return; }

        add_action( 'wp_head', array( $this, 'output_jquery_shim' ), 1 );
    }

    public function output_jquery_shim() {
        if ( function_exists( 'is_checkout' ) && is_checkout() ) { return; }
        if ( function_exists( 'is_cart' )     && is_cart() )     { return; }
        if ( function_exists( 'is_account_page' ) && is_account_page() ) { return; }
        ?>
<script id="prepmedico-jquery-shim">
// PrepMedico v6.14: jQuery loading at end of body — queue early $(fn) calls
(function(){
    if(typeof window.jQuery!=='undefined')return;
    var q=[];
    function jq(fn){
        if(typeof fn==='function'){q.push(fn);return jq;}
        return {ready:jq,on:function(){return this;},each:function(){return this;},length:0};
    }
    jq.fn={};jq.ready=jq;jq.noConflict=function(){return jq;};
    jq.extend=function(t,s){if(s)for(var k in s)t[k]=s[k];return t;};
    window.jQuery=window.$=jq;
    window.__pmJqQueue=q;
})();
</script>
        <?php
    }

    /**
     * Physically move jquery.min.js and jquery-migrate.min.js <script> tags
     * from wherever they appear in the HTML to just before </body>.
     * Called from process_html() in the output buffer.
     */
    private function move_jquery_scripts_in_html( $html ) {
        if ( function_exists( 'is_checkout' ) && is_checkout() ) { return $html; }
        if ( function_exists( 'is_cart' )     && is_cart() )     { return $html; }
        if ( function_exists( 'is_account_page' ) && is_account_page() ) { return $html; }

        $extracted = array();

        // Extract jquery.min.js and jquery-migrate.min.js <script> tags
        $html = preg_replace_callback(
            '/<script\b([^>]*?src=["\'][^"\']*(?:jquery\.min\.js|jquery-migrate\.min\.js)[^"\']*["\'][^>]*)>\s*<\/script>/i',
            function( $m ) use ( &$extracted ) {
                $extracted[] = '<script' . $m[1] . '></script>';
                return ''; // Remove from current position
            },
            $html
        );

        if ( empty( $extracted ) ) {
            return $html;
        }

        // Sort: jquery.min.js before jquery-migrate.min.js
        usort( $extracted, function( $a, $b ) {
            return ( stripos( $a, 'jquery-migrate' ) !== false ? 1 : 0 )
                 - ( stripos( $b, 'jquery-migrate' ) !== false ? 1 : 0 );
        });

        // Replay shim: fires any $(fn) calls that were queued while jQuery was absent
        $replay = '<script id="prepmedico-jq-replay">'
            . '(function(){'
            . 'var q=window.__pmJqQueue;if(!q||!window.jQuery)return;'
            . 'var r=window.jQuery;window.jQuery=window.$=r;'
            . 'r(function($){for(var i=0;i<q.length;i++)try{q[i]($);}catch(e){}});'
            . 'delete window.__pmJqQueue;'
            . '})();'
            . '</script>';

        $footer_block = "\n<!-- PrepMedico v6.14: jQuery moved to footer -->\n"
            . implode( "\n", $extracted ) . "\n"
            . $replay . "\n";

        return str_replace( '</body>', $footer_block . '</body>', $html );
    }

    // Kept for compatibility — actual replay is inline in move_jquery_scripts_in_html()
    private function get_jquery_replay_script() { return ''; }

    // =========================================================================
    // v6.13: SUPPRESS GOOGLE FONTS EARLY
    // =========================================================================

    /**
     * The suppress_google_fonts_early() ob_start approach from v6.13 can
     * conflict with other ob_start calls (Elementor, WooCommerce) causing
     * ob_get_clean() to grab the wrong buffer level.
     *
     * v6.14: Removed the nested ob_start. Google Fonts suppression now happens
     * ONLY in the main process_html() output buffer (step 0), which is the
     * final buffer and guaranteed to see the complete HTML including Custom Code
     * injections. The process_html regex is broadened to also strip
     * <link rel="preconnect" href="fonts.googleapis.com"> tags.
     */
    public function suppress_google_fonts_early() {
        // v6.14: No-op. Google Fonts stripped in process_html() instead.
        // Keeping this method stub so the wp_head hook registration in __construct
        // doesn't cause a fatal error.
    }

    // Stub — was called by the v6.13 ob_start approach; no longer needed
    public function suppress_google_fonts_flush() {}

    // =========================================================================
    // v6: DEREGISTER PROBLEMATIC SCRIPTS — try multiple handle names
    // =========================================================================

    /**
     * Remove scripts that cause console errors or are unused.
     *
     * v6: Previous version used handle 'elementor-pro-page-transitions' which
     * doesn't match all Elementor Pro versions. Now we try common variants
     * AND match by src as a final safety net.
     */
    public function deregister_problematic_scripts() {
        // === Page transitions removal ===
        $handles = array(
            'elementor-pro-page-transitions',
            'e-page-transitions',
            'elementor-page-transitions',
            'page-transitions',
        );

        foreach ( $handles as $handle ) {
            wp_dequeue_script( $handle );
            wp_deregister_script( $handle );
        }

        // Final safety net: scan registered scripts and remove any whose src
        // contains 'page-transitions'. This catches handles we don't know about.
        global $wp_scripts;
        if ( is_object( $wp_scripts ) && ! empty( $wp_scripts->registered ) ) {
            foreach ( $wp_scripts->registered as $handle => $script ) {
                if ( ! empty( $script->src ) && stripos( $script->src, 'page-transitions' ) !== false ) {
                    wp_dequeue_script( $handle );
                    wp_deregister_script( $handle );
                }
            }
        }

        // === v6.21: Google Fonts deregistration ===
        // The Custom Code snippet registers a Google Fonts stylesheet that our
        // output buffer regex SHOULD strip, but isn't reliably catching.
        // Belt-and-suspenders: also deregister any enqueued stylesheet whose
        // src contains fonts.googleapis.com via the WP styles API.
        global $wp_styles;
        if ( is_object( $wp_styles ) && ! empty( $wp_styles->registered ) ) {
            foreach ( $wp_styles->registered as $handle => $style ) {
                if ( ! empty( $style->src ) && stripos( $style->src, 'fonts.googleapis.com' ) !== false ) {
                    wp_dequeue_style( $handle );
                    wp_deregister_style( $handle );
                }
            }
        }
    }

    // =========================================================================
    // HTML PROCESSING
    // =========================================================================

    public function start_buffer() {
        ob_start( array( $this, 'process_html' ) );
    }

    public function process_html( $html ) {
        if ( empty( $html ) || strlen( $html ) < 100 ) {
            return $html;
        }

        // 0. Strip ALL references to fonts.googleapis.com from HTML.
        //    Also strip duplicate preconnects (Custom Code adds its own).
        $html = preg_replace(
            '/<link[^>]+href=[\x22\x27][^\x22\x27]*googleapis\.com[^\x22\x27]*[\x22\x27][^>]*>\s*/i',
            '',
            $html
        );
        $html = preg_replace(
            '/@import\s+url\([\x22\x27]?https?:\/\/fonts\.googleapis\.com[^)]+[\x22\x27]?\)\s*;?\s*/i',
            '',
            $html
        );

        // v6.21: Also strip the Google Fonts <link> if it lacks quotes around href
        // (some Elementor versions output href without quotes: href=https://fonts....)
        $html = preg_replace(
            '/<link[^>]*fonts\.googleapis\.com[^>]*>\s*/i',
            '',
            $html
        );

        // 1. Defer safe CSS files
        $html = $this->defer_safe_css( $html );

        // 1b. Defer Elementor Kit inline CSS — the largest unused CSS block.
        //     The .elementor-kit-XXXXX inline <style> is 83.7 KiB with 60 KiB unused.
        //     We extract just the critical CSS custom properties (colors, fonts, spacing)
        //     needed above the fold, then move the full block to load after paint.
        $html = $this->defer_elementor_kit_css( $html );

        // 2. Defer safe JS files (NOT jQuery)
        $html = $this->defer_safe_js( $html );

        // 3. Preload Font Awesome
        $html = $this->preload_font_awesome( $html );

        // 4. Optimize hero images
        $html = $this->optimize_hero_images( $html );

        // 5. Delay all third-party scripts until user interaction
        $html = $this->delay_third_party_scripts( $html );

        // 6. YouTube facade for Elementor Video widgets
        $html = $this->youtube_facade( $html );

        // 6b. v6.19: Minify HTML — collapse whitespace, strip HTML comments (except
        //     conditionals and diagnostic markers). Elementor outputs significant
        //     whitespace between every element. On PrepMedico, the HTML doc is
        //     245 KiB — minification saves ~15-25 KiB, reducing transfer size
        //     and HTML parse time.
        $html = $this->minify_html( $html );

        // 7. v6.5: Save device-specific cached versions.
        //    Mobile cache has desktop-only sections physically removed from HTML.
        //    Desktop cache has mobile-only sections physically removed from HTML.
        //    This reduces DOM size from ~4,000 to ~2,000-2,500 per device,
        //    directly cutting script evaluation and style/layout time.
        //    The HTML returned to THIS visitor is unmodified (safe fallback).
        if ( $this->cache_this_page ) {
            $mobile_html  = $this->strip_device_sections( $html, 'mobile' );
            $desktop_html = $this->strip_device_sections( $html, 'desktop' );
            $this->save_to_cache( $mobile_html,  'mobile' );
            $this->save_to_cache( $desktop_html, 'desktop' );
        }

        return $html;
    }

    // =========================================================================
    // v6.5: DEVICE-SPECIFIC DOM STRIPPING
    // =========================================================================

    /**
     * Remove Elementor sections that are hidden on the given device from HTML.
     *
     * Elementor's responsive hide controls add these classes to the outermost
     * widget/section container:
     *   elementor-hidden-mobile   — hidden on phones (<768px)
     *   elementor-hidden-tablet   — hidden on tablets (768-1024px)
     *   elementor-hidden-desktop  — hidden on desktop (>1024px)
     *
     * For mobile cache we strip: elementor-hidden-mobile
     * For desktop cache we strip: elementor-hidden-mobile + elementor-hidden-tablet
     *   (desktop visitors should never see mobile or tablet-only sections)
     *
     * Strategy: regex-based removal of the outermost container div that carries
     * the hidden class. We walk the HTML string tracking tag depth so we remove
     * the entire subtree, not just the opening tag.
     *
     * @param string $html   Full page HTML
     * @param string $device 'mobile' or 'desktop'
     * @return string HTML with device-irrelevant sections removed
     */
    private function strip_device_sections( $html, $device ) {
        if ( $device === 'mobile' ) {
            $classes_to_strip = array( 'elementor-hidden-mobile' );
        } else {
            // Desktop: strip mobile-only AND tablet-only sections
            $classes_to_strip = array( 'elementor-hidden-desktop' );
        }

        foreach ( $classes_to_strip as $hidden_class ) {
            $html = $this->remove_elements_with_class( $html, $hidden_class );
        }

        // Add a diagnostic comment so we can verify in View Source
        $device_label = strtoupper( $device );
        $html = str_replace(
            '<!-- PrepMedico LCP:',
            '<!-- PrepMedico Device: ' . $device_label . ' cached version --><!-- PrepMedico LCP:',
            $html
        );

        return $html;
    }

    /**
     * Remove all div elements carrying a specific class from HTML string.
     * Tracks nesting depth to remove the entire subtree of each matched element.
     *
     * Why not DOMDocument? It breaks on malformed HTML (common with page builders),
     * adds/modifies DOCTYPE, and is very slow on large HTML strings. This method
     * is faster and safer for our use case.
     */
    private function remove_elements_with_class( $html, $class ) {
        // v6.7 FIX: Previous version used strpos(html, '>') to find tag boundaries,
        // which broke on Elementor's data-settings JSON attributes containing '>'
        // characters. This caused the depth tracker to miscount, producing corrupted
        // or empty HTML that was under 255 bytes — making save_to_cache() bail out.
        //
        // New approach: use regex to find <div> opening tags properly (skipping
        // attribute values), then walk depth using only the positions AFTER the
        // correctly-identified tag end. Falls back to original HTML on any error.

        if ( strpos( $html, $class ) === false ) {
            return $html; // Fast path: class not present at all
        }

        $result   = '';
        $pos      = 0;
        $len      = strlen( $html );
        $safety   = 0; // Infinite-loop guard
        $max_iter = 50000;

        while ( $pos < $len && $safety++ < $max_iter ) {
            // Find the next '<div' token
            $tag_start = strpos( $html, '<div', $pos );

            if ( $tag_start === false ) {
                $result .= substr( $html, $pos );
                break;
            }

            // Append everything before this tag
            $result .= substr( $html, $pos, $tag_start - $pos );

            // Use regex to find the true end of the opening tag.
            // This correctly skips attribute values containing '>' (e.g. JSON).
            // Pattern matches: optional whitespace, attr="val" or attr='val',
            // plain attr tokens, and self-closing />, or plain >.
            $tag_end = $this->find_tag_end( $html, $tag_start );

            if ( $tag_end === false ) {
                // Malformed — keep rest as-is
                $result .= substr( $html, $tag_start );
                break;
            }

            $opening_tag     = substr( $html, $tag_start, $tag_end - $tag_start + 1 );
            $is_self_closing = ( substr( $opening_tag, -2 ) === '/>' );

            if ( ! $this->tag_has_class( $opening_tag, $class ) ) {
                // Not a target — keep tag, advance past it
                $result .= $opening_tag;
                $pos     = $tag_end + 1;
                continue;
            }

            if ( $is_self_closing ) {
                // Self-closing target — just skip it
                $pos = $tag_end + 1;
                continue;
            }

            // Found a target div. Walk forward counting depth to find its </div>.
            $depth    = 1;
            $scan_pos = $tag_end + 1;
            $inner_safety = 0;

            while ( $depth > 0 && $scan_pos < $len && $inner_safety++ < 100000 ) {
                $next_open  = strpos( $html, '<div', $scan_pos );
                $next_close = strpos( $html, '</div>', $scan_pos );

                if ( $next_close === false ) {
                    // Malformed — keep the element we were trying to remove
                    $result .= $opening_tag;
                    $scan_pos = $tag_end + 1;
                    $depth    = 0;
                    break;
                }

                if ( $next_open !== false && $next_open < $next_close ) {
                    // Nested open div — but only count it if it's a real tag start
                    // (not inside an attribute). Use find_tag_end to confirm.
                    $nested_end = $this->find_tag_end( $html, $next_open );
                    if ( $nested_end !== false ) {
                        $depth++;
                        $scan_pos = $nested_end + 1;
                    } else {
                        $scan_pos = $next_open + 4;
                    }
                } else {
                    $depth--;
                    $scan_pos = $next_close + 6; // move past '</div>'
                }
            }

            $pos = $scan_pos;
        }

        // Safety: if result is suspiciously small vs original, return original
        if ( strlen( $result ) < strlen( $html ) * 0.3 ) {
            return $html;
        }

        return $result;
    }

    /**
     * Find the true end position of an HTML opening tag starting at $start.
     * Correctly handles attribute values containing '>' (e.g. JSON in data-settings).
     * Returns the position of the closing '>' or false on failure.
     */
    private function find_tag_end( $html, $start ) {
        $len = strlen( $html );
        $i   = $start + 4; // skip past '<div'

        while ( $i < $len ) {
            $ch = $html[ $i ];

            if ( $ch === '>' ) {
                return $i; // Found the real closing >
            }

            if ( $ch === '/' && isset( $html[ $i + 1 ] ) && $html[ $i + 1 ] === '>' ) {
                return $i + 1; // Self-closing />
            }

            if ( $ch === '"' || $ch === "'" ) {
                // Skip quoted attribute value — find matching closing quote
                $quote = $ch;
                $i++;
                while ( $i < $len && $html[ $i ] !== $quote ) {
                    $i++;
                }
                // $i is now at closing quote; loop will advance past it
            }

            $i++;
        }

        return false; // Malformed tag
    }

    /**
     * Check if an HTML opening tag string contains a specific class.
     * Handles class="foo bar baz" with the class anywhere in the list.
     */
    private function tag_has_class( $tag, $class ) {
        if ( ! preg_match( '/class=\x22([^\x22]*)\x22|class=\x27([^\x27]*)\x27/i', $tag, $m ) ) {
            return false;
        }
        $cls = ! empty( $m[2] ) ? $m[2] : $m[1];
        return in_array( $class, explode( ' ', $cls ), true );
    }
    // =========================================================================
    // CSS DEFERRAL
    // =========================================================================

    private function defer_safe_css( $html ) {
        return preg_replace_callback(
            '/<link([^>]*?)rel=[\'"]stylesheet[\'"]([^>]*?)>/i',
            function( $match ) {
                $full_tag = $match[0];

                if ( ! preg_match( '/href=[\'"]([^\'"]+)[\'"]/i', $full_tag, $href_match ) ) {
                    return $full_tag;
                }
                $href = $href_match[1];

                // Only touch first-party CSS (works for both staging and production)
                $is_first_party = (
                    stripos( $href, 'staging.prepmedico.com' ) !== false ||
                    stripos( $href, 'prepmedico.com' ) !== false
                );

                if ( ! $is_first_party ) {
                    return $full_tag;
                }

                // Check safelist — these stay render-blocking
                foreach ( $this->keep_render_blocking as $safe_pattern ) {
                    if ( stripos( $href, $safe_pattern ) !== false ) {
                        return $full_tag;
                    }
                }

                // Already deferred? Skip
                if ( stripos( $full_tag, 'media="print"' ) !== false ||
                     stripos( $full_tag, "media='print'" ) !== false ) {
                    return $full_tag;
                }

                $original_media = 'all';
                if ( preg_match( '/media=[\'"]([^\'"]*)[\'"]/', $full_tag, $media_match ) ) {
                    $original_media = $media_match[1];
                }

                $escaped_media = str_replace( "'", "\\'", $original_media );

                $deferred = preg_replace(
                    '/media=[\'"][^\'"]*[\'"]/',
                    'media="print" onload="this.media=\'' . $escaped_media . '\'"',
                    $full_tag
                );

                if ( $deferred === $full_tag ) {
                    $deferred = str_replace(
                        'rel=\'stylesheet\'',
                        'rel=\'stylesheet\' media=\'print\' onload="this.media=\'all\'"',
                        $full_tag
                    );
                }
                if ( $deferred === $full_tag ) {
                    $deferred = str_replace(
                        'rel="stylesheet"',
                        'rel="stylesheet" media="print" onload="this.media=\'all\'"',
                        $full_tag
                    );
                }

                return $deferred . '<noscript>' . $full_tag . '</noscript>';
            },
            $html
        );
    }

    // =========================================================================
    // ELEMENTOR KIT CSS DEFERRAL — v6.18
    // =========================================================================

    /**
     * Defer the Elementor Kit inline <style> block.
     *
     * Elementor outputs a large inline <style> tag containing all global CSS
     * custom properties, kit typography, spacing tokens, and every widget style
     * variant for the entire site. On PrepMedico this is 83.7 KiB with 60 KiB
     * unused above the fold — it sits in the render-blocking <head> and causes
     * 1,219ms of Style & Layout work before first paint.
     *
     * Strategy:
     * 1. Find the .elementor-kit-XXXXX inline style block in the HTML.
     * 2. Extract ONLY the CSS custom properties (--e-global-color-*, --e-global-
     *    typography-*, etc.) — these ARE needed immediately for correct colors
     *    and font sizes in the visible hero area.
     * 3. Replace the full block with just the extracted custom properties inline.
     * 4. Inject the full original block at end of <body> via a tiny JS snippet
     *    that creates a <style> tag after DOMContentLoaded.
     *
     * Safety: If extraction fails or the block is not found, we return $html
     * unchanged — no risk of breaking the page.
     */
    // =========================================================================
    // ELEMENTOR KIT CSS OPTIMIZATION — v6.19
    // =========================================================================

    /**
     * Minify the Elementor Kit inline <style> block in-place.
     *
     * v6.18 tried to defer the full Kit CSS via JS injection, but:
     * 1. The 83 KiB regex was hitting PCRE backtracking limits
     * 2. json_encode() on 83 KiB CSS created a ~160 KiB inline script — worse
     * 3. DOMContentLoaded injection caused a flash of unstyled content
     *
     * v6.19 approach: just minify it in the output buffer. The PageSpeed audit
     * says "Minify CSS: Est savings 6.6 KiB" on this exact block. Stripping
     * whitespace and comments saves ~7 KiB without deferring anything.
     * This also helps the unused CSS audit indirectly — smaller transfer size.
     */
    private function defer_elementor_kit_css( $html ) {
        // Find ALL inline <style> blocks and minify them
        $html = preg_replace_callback(
            '/<style([^>]*)>([\s\S]*?)<\/style>/i',
            function( $match ) {
                $attrs = $match[1];
                $css   = $match[2];

                // Only bother if it's large enough to be worth minifying (>5 KiB)
                if ( strlen( $css ) < 5000 ) {
                    return $match[0];
                }

                // Skip if already minified (no consecutive whitespace or comments)
                if ( strpos( $css, '/*' ) === false && preg_match( '/\n\s*\n/', $css ) === 0 ) {
                    return $match[0];
                }

                // Minify: strip comments, collapse whitespace, trim around selectors
                $min = $css;
                // Remove CSS comments
                $min = preg_replace( '/\/\*[\s\S]*?\*\//', '', $min );
                // Collapse whitespace
                $min = preg_replace( '/\s+/', ' ', $min );
                // Remove spaces around { } ; : ,
                $min = preg_replace( '/\s*([{}:;,>~+])\s*/', '$1', $min );
                // Remove trailing semicolons before }
                $min = str_replace( ';}', '}', $min );
                // Trim
                $min = trim( $min );

                return '<style' . $attrs . '>' . $min . '</style>';
            },
            $html
        );

        return $html;
    }

    // =========================================================================
    // HTML MINIFICATION — v6.19
    // =========================================================================

    /**
     * Minify the HTML output: collapse whitespace, strip safe HTML comments.
     *
     * Elementor page builders output significant formatting whitespace between
     * every element. On PrepMedico the HTML doc is 245 KiB — minification
     * typically saves 15-25 KiB, reducing:
     * - Transfer size (even with gzip, less data = faster)
     * - HTML parse time (less text to tokenize)
     * - Speed Index (progressive rendering happens faster)
     *
     * We preserve:
     * - Content inside <pre>, <textarea>, <script>, <style> tags
     * - IE conditional comments (<!--[if ...)
     * - PrepMedico diagnostic comments (<!-- PrepMedico ...)
     * - Inline spacing that would collapse visible text
     */
    private function minify_html( $html ) {
        // Don't minify if page is very small (probably an error page)
        if ( strlen( $html ) < 1000 ) {
            return $html;
        }

        // Step 1: Protect content that must not be minified
        $protected = array();
        $index = 0;

        // Protect <pre>, <textarea>, <script>, <style> blocks
        $html = preg_replace_callback(
            '/<(pre|textarea|script|style)\b[^>]*>[\s\S]*?<\/\1>/i',
            function( $m ) use ( &$protected, &$index ) {
                $key = '<!--PM_PROTECTED_' . $index . '-->';
                $protected[ $key ] = $m[0];
                $index++;
                return $key;
            },
            $html
        );

        // Protect IE conditional comments
        $html = preg_replace_callback(
            '/<!--\[if\s[\s\S]*?<!\[endif\]-->/i',
            function( $m ) use ( &$protected, &$index ) {
                $key = '<!--PM_PROTECTED_' . $index . '-->';
                $protected[ $key ] = $m[0];
                $index++;
                return $key;
            },
            $html
        );

        // Step 2: Strip HTML comments (except protected ones and PrepMedico diagnostic)
        $html = preg_replace( '/<!--(?!PM_PROTECTED_|\s*PrepMedico)[^>]*?-->\s*/s', '', $html );

        // Step 3: Collapse whitespace between HTML tags
        $html = preg_replace( '/>\s{2,}</', '> <', $html );

        // Step 4: Remove whitespace at line starts/ends
        $html = preg_replace( '/^\s+/m', '', $html );

        // Step 5: Collapse blank lines
        $html = preg_replace( '/\n{2,}/', "\n", $html );

        // Step 6: Restore protected blocks
        $html = str_replace( array_keys( $protected ), array_values( $protected ), $html );

        return $html;
    }

    // =========================================================================
    // JS DEFERRAL
    // =========================================================================

    private function defer_safe_js( $html ) {
        $moved_scripts = array();

        $html = preg_replace_callback(
            '/<script\b([^>]*?)>[^<]*<\/script>/i',
            function( $match ) use ( &$moved_scripts ) {
                $full_tag = $match[0];
                $attrs = $match[1];

                if ( ! preg_match( '/src=[\'"]([^\'"]+)[\'"]/i', $attrs, $src_match ) ) {
                    return $full_tag;
                }
                $src = $src_match[1];

                // SAFETY: Never touch jQuery
                if ( stripos( $src, 'jquery.min.js' ) !== false ||
                     stripos( $src, 'jquery-migrate' ) !== false ) {
                    return $full_tag;
                }

                $is_safe = false;
                foreach ( $this->safe_defer_js as $pattern ) {
                    if ( stripos( $src, $pattern ) !== false ) {
                        $is_safe = true;
                        break;
                    }
                }

                if ( ! $is_safe ) {
                    return $full_tag;
                }

                $deferred_tag = $full_tag;
                if ( stripos( $deferred_tag, 'defer' ) === false &&
                     stripos( $deferred_tag, 'async' ) === false ) {
                    $deferred_tag = str_replace( '<script', '<script defer', $deferred_tag );
                }

                $moved_scripts[] = $deferred_tag;
                return '<!-- PrepMedico: moved to body end -->';
            },
            $html
        );

        if ( ! empty( $moved_scripts ) ) {
            $scripts_block = "\n<!-- PrepMedico: Deferred scripts -->\n" . implode( "\n", $moved_scripts ) . "\n";
            $html = str_replace( '</body>', $scripts_block . '</body>', $html );
        }

        return $html;
    }

    // =========================================================================
    // FONT AWESOME PRELOAD
    // =========================================================================

    private function preload_font_awesome( $html ) {
        $pattern = '/<link([^>]*?)href=[\'"]([^\'"]*cdnjs\.cloudflare\.com[^\'"]*all\.min\.css[^\'"]*)[\'"]([^>]*?)>/i';

        return preg_replace_callback( $pattern, function( $match ) {
            $full_tag = $match[0];
            $href = $match[2];

            $preload = '<link rel="preload" href="' . esc_url( $href ) . '" as="style" onload="this.onload=null;this.rel=\'stylesheet\'">';
            $noscript = '<noscript>' . $full_tag . '</noscript>';

            return $preload . $noscript;
        }, $html );
    }

    // =========================================================================
    // IMAGE OPTIMIZATION
    // =========================================================================

    private function optimize_hero_images( $html ) {
        $img_count = 0;
        $max_above_fold = 3;

        $html = preg_replace_callback(
            '/<img([^>]*?)>/i',
            function( $match ) use ( &$img_count, $max_above_fold ) {
                $tag = $match[0];
                $img_count++;

                if ( $img_count > $max_above_fold ) {
                    return $tag;
                }

                $tag = preg_replace( '/\s*loading=[\'"]lazy[\'"]/', '', $tag );

                if ( stripos( $tag, 'loading=' ) === false ) {
                    $tag = str_replace( '<img', '<img loading="eager"', $tag );
                }

                if ( preg_match( '/width=[\'"](\d+)[\'"]/', $tag, $w ) &&
                     preg_match( '/height=[\'"](\d+)[\'"]/', $tag, $h ) ) {
                    $width = (int) $w[1];
                    $height = (int) $h[1];
                    if ( $width > 0 && $height > 0 && stripos( $tag, 'aspect-ratio' ) === false ) {
                        if ( preg_match( '/style=[\'"]([^\'"]*)[\'"]/', $tag ) ) {
                            $tag = preg_replace(
                                '/style=[\'"]([^\'"]*)[\'"]/',
                                'style="$1; aspect-ratio: ' . $width . '/' . $height . ';"',
                                $tag
                            );
                        } else {
                            $tag = str_replace(
                                '<img',
                                '<img style="aspect-ratio: ' . $width . '/' . $height . ';"',
                                $tag
                            );
                        }
                    }
                }

                return $tag;
            },
            $html
        );

        return $html;
    }

    // =========================================================================
    // TTFB OPTIMIZATION
    // =========================================================================

    public function cleanup_wp_head() {
        remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
        remove_action( 'wp_print_styles', 'print_emoji_styles' );
        remove_action( 'wp_head', 'wp_oembed_add_discovery_links' );
        remove_action( 'wp_head', 'wp_oembed_add_host_js' );
        remove_action( 'wp_head', 'rsd_link' );
        remove_action( 'wp_head', 'wlwmanifest_link' );
        remove_action( 'wp_head', 'wp_generator' );
        remove_action( 'wp_head', 'wp_shortlink_wp_head', 10, 0 );
        remove_action( 'wp_head', 'rest_output_link_wp_head', 10 );

        add_action( 'wp_enqueue_scripts', function() {
            if ( ! is_admin() ) {
                wp_deregister_script( 'heartbeat' );
            }
        }, 1 );
    }

    // =========================================================================
    // PRECONNECT
    // =========================================================================

    public function add_preconnect() {
        echo '<link rel="preconnect" href="https://cdnjs.cloudflare.com" crossorigin>' . "\n";
        echo '<link rel="dns-prefetch" href="https://cdnjs.cloudflare.com">' . "\n";
        echo '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>' . "\n";
        // v6.25: Preload the two most critical Poppins weights for above-the-fold text.
        // @font-face declarations with all weights are in fix_font_display() below.
        echo '<link rel="preload" as="font" type="font/woff2" crossorigin href="https://fonts.gstatic.com/s/poppins/v24/pxiEyp8kv8JHgFVrJJfecg.woff2">' . "\n"; // 400 latin
        echo '<link rel="preload" as="font" type="font/woff2" crossorigin href="https://fonts.gstatic.com/s/poppins/v24/pxiByp8kv8JHgFVrLEj6Z1xlFQ.woff2">' . "\n"; // 600 latin
    }

    // =========================================================================
    // CRITICAL CSS — v6: Updated for new homepage containers + swiper sizing
    // =========================================================================

    public function inline_critical_css() {
        ?>
        <style id="prepmedico-critical-css">
            /* === CLS FIX: Images === */
            img[width][height]{height:auto;max-width:100%}

            /* === Header essentials (now that header-footer.css is deferred) === */
            body{margin:0;font-family:"Poppins","Poppins Fallback",Arial,sans-serif}
            .site-header,header.site-header{position:relative;z-index:100}

            /* === WooCommerce cart icon === */
            .elementor-menu-cart__toggle .elementor-button{display:inline-flex;align-items:center;text-decoration:none}
            .elementor-menu-cart__toggle .elementor-button-icon{margin-right:5px}
            .elementor-menu-cart__toggle .elementor-button-text{font-size:inherit}

            /* === MEGA MENU + NAV MENU inline critical CSS (v6.13) ===
               widget-mega-menu.min.css is now deferred (saves 660ms render-blocking).
               These styles replicate the above-the-fold-visible menu structure so
               the nav renders correctly before the deferred CSS arrives.
               Covers: nav bar layout, hamburger, mega-panel visibility, cart icon. */

            /* Nav bar base */
            .elementor-nav-menu{margin:0;padding:0;list-style:none;display:flex;flex-wrap:wrap;gap:0}
            .elementor-nav-menu--main .elementor-item{display:block;cursor:pointer;white-space:nowrap}
            .elementor-nav-menu--main .elementor-item:focus{outline:0}
            .elementor-nav-menu li.menu-item{position:relative}
            .elementor-nav-menu li.menu-item a{display:block;text-decoration:none}

            /* Mega menu panel — hidden by default, opened by JS */
            .elementor-mega-menu__panel{display:none;position:absolute;z-index:9999;left:0;right:0;top:100%;background:#fff}
            .elementor-mega-menu__panel.is-open{display:block}
            /* Hover open (desktop) */
            @media(hover:hover){
                .elementor-nav-menu--main li.menu-item:hover > .elementor-mega-menu__panel{display:block}
            }

            /* Sub-menu (non-mega) */
            .elementor-nav-menu .sub-menu{display:none;position:absolute;z-index:9999;list-style:none;padding:0;margin:0;background:#fff;min-width:180px}
            .elementor-nav-menu li.menu-item:hover > .sub-menu,
            .elementor-nav-menu li.menu-item:focus-within > .sub-menu{display:block}

            /* Hamburger toggle button */
            .elementor-menu-toggle{display:none;cursor:pointer;align-items:center;justify-content:center;background:transparent;border:0;padding:0}
            .elementor-menu-toggle__icon{display:flex;flex-direction:column;gap:4px;width:22px}
            .elementor-menu-toggle__icon span{display:block;height:2px;background:currentColor;border-radius:1px;transition:transform .2s,opacity .2s}

            /* Responsive: show hamburger, hide full nav */
            @media(max-width:1024px){
                .elementor-nav-menu--layout-horizontal .elementor-nav-menu{display:none}
                .elementor-menu-toggle{display:inline-flex}
                .elementor-nav-menu--layout-horizontal.elementor-nav-menu__container--opened .elementor-nav-menu{display:flex;flex-direction:column;position:absolute;left:0;right:0;top:100%;z-index:9999;background:#fff;padding:8px 0}
            }

            /* WooCommerce cart icon in nav */
            .elementor-menu-cart__toggle{display:inline-flex;align-items:center;cursor:pointer;background:transparent;border:0;padding:4px 8px}
            .elementor-menu-cart__toggle .elementor-button{display:inline-flex;align-items:center;text-decoration:none;gap:6px}
            .elementor-menu-cart__toggle .elementor-button-icon{line-height:1}
            .elementor-menu-cart__toggle .elementor-button-text{font-size:inherit;line-height:1}
            .elementor-menu-cart__container{position:absolute;right:0;top:100%;z-index:9999;display:none;min-width:300px;background:#fff;box-shadow:0 4px 16px rgba(0,0,0,.15)}
            .elementor-menu-cart--active .elementor-menu-cart__container{display:block}

            /* === Basic widget structure === */
            .elementor-heading-title{margin:0;padding:0}
            .elementor-widget-image img{vertical-align:middle;display:inline-block;max-width:100%;height:auto}
            .elementor-widget-image a{display:inline-block}
            .elementor-widget-spacer .elementor-spacer{display:block}
            .elementor-divider{display:flex;line-height:0;font-size:0}
            .elementor-divider-separator{display:block;flex-grow:1;border:0}
            .elementor-widget-divider{padding:10px 0}

            /* === Counter widget === */
            .elementor-counter .elementor-counter-number-wrapper{display:flex;font-size:69px;font-weight:600;line-height:1}
            .elementor-counter .elementor-counter-title{text-align:center}

            /* === Icon list === */
            .elementor-icon-list-items{list-style:none;padding:0;margin:0}
            .elementor-icon-list-item{display:flex;align-items:center;gap:5px}

            /* === Hide animated elements until animation CSS loads === */
            .elementor-invisible{visibility:hidden}

            /* === CLS FIX: Swiper carousels (now that swiper.css is deferred) ===
               These minimal styles reserve dimensions so carousels don't shift
               while swiper.min.css loads asynchronously. */
            .swiper{position:relative;overflow:hidden;list-style:none;padding:0;z-index:1;display:block}
            .swiper-wrapper{position:relative;width:100%;height:100%;display:flex;transition-property:transform;box-sizing:content-box}
            .swiper-slide{flex-shrink:0;width:100%;height:100%;position:relative;transition-property:transform}
            .swiper-horizontal>.swiper-wrapper{flex-direction:row}
            .swiper-vertical>.swiper-wrapper{flex-direction:column}
            .swiper-pagination{position:absolute;text-align:center;transition:.3s opacity;transform:translate3d(0,0,0);z-index:10}
            /* Reserve carousel container heights to prevent CLS */
            .elementor-widget-image-carousel .swiper,
            .elementor-widget-testimonial-carousel .swiper,
            .elementor-widget-nested-carousel .swiper,
            .elementor-widget-media-carousel .swiper{min-height:200px}
            .elementor-swiper{position:relative}
            .elementor-swiper .elementor-swiper-button{position:absolute;top:50%;transform:translateY(-50%);z-index:10;display:flex;align-items:center;justify-content:center;width:30px;height:30px;cursor:pointer}
            .elementor-swiper .elementor-swiper-button svg{width:20px;height:20px;fill:currentColor}
            .elementor-swiper .elementor-swiper-button-prev{left:10px}
            .elementor-swiper .elementor-swiper-button-next{right:10px}

            /* === CLS FIX: New homepage containers ===
               v6.2: Lighthouse identifies <main id="content"> as the primary
               CLS culprit (0.213) on the new homepage, not #MainContainer.
               The main wrapper is what holds the unsized hero before
               frontend.min.css applies container styles. Reserving min-height
               here prevents the page from collapsing/expanding on load. */
            /* v6.18: contain:layout only (removed 'style' containment).
               contain:style was preventing Elementor CSS custom properties
               defined on .elementor-kit-XXXXX from cascading into the hero
               container, causing incorrect colors/sizing until kit CSS loaded. */
            main#content,
            .site-main{
                min-height:600px;
                box-sizing:border-box;
                contain:layout
            }
            @media(max-width:1023px){main#content,.site-main{min-height:550px}}
            @media(max-width:767px){main#content,.site-main{min-height:500px}}

            #MainContainer,
            .elementor-element-704fbcfa{
                min-height:600px;
                background-size:cover;
                background-position:center;
                overflow:hidden;
                contain:layout;
                box-sizing:border-box;
                position:relative
            }
            /* === CLS FIX v6.23: MainContainer ::before overlay ===
               Elementor Motion FX creates a ::before pseudo-element for parallax.
               PageSpeed flagged this as the #1 CLS culprit (0.277 shift).
               The ::before shifts content when Motion FX JS initialises it.
               Fix: force position:absolute on the ::before so it's taken out of
               normal flow from the start — any changes to its dimensions or
               content cannot shift surrounding elements. Using !important to
               override any inline styles Motion FX JS may apply. */
            #MainContainer::before,
            #MainContainer::after,
            .elementor-element-704fbcfa::before,
            .elementor-element-704fbcfa::after{
                position:absolute !important;
                top:0 !important;
                left:0 !important;
                width:100% !important;
                height:100% !important;
                z-index:0;
                pointer-events:none;
                box-sizing:border-box
            }
            /* Ensure actual content sits above overlays */
            #MainContainer>.e-con-inner,
            .elementor-element-704fbcfa>.e-con-inner{
                position:relative;
                z-index:1
            }
            @media(max-width:1023px){#MainContainer,.elementor-element-704fbcfa{min-height:550px}}
            @media(max-width:767px){#MainContainer,.elementor-element-704fbcfa{min-height:500px}}

            .elementor-element-c98991c{
                min-height:200px;
                contain:layout;
                box-sizing:border-box;
                position:relative
            }

            /* === Generic Elementor container CLS protection ===
               Top-level containers with background images get min-height
               to prevent shift before frontend.min.css fully styles them. */
            .e-con.e-flex,.elementor-section{box-sizing:border-box}
            .e-con-full,.e-con{position:relative}

            /* === CLS FIX: Font swap fallbacks ===
               Lighthouse flagged font-related CLS at 0.220. These fallback
               metrics keep layout stable while Google Fonts load. */
            /* === Poppins fallback — precisely tuned to match Poppins metrics ===
               These values make Arial render at the same line height and
               advance width as Poppins, so the font swap is invisible and
               causes zero layout shift. Calculated from Poppins UPM=1000,
               ascender=1050, descender=-350, line-gap=100. */
            @font-face{font-family:'Poppins Fallback';src:local('Arial'),local('Helvetica Neue'),local('sans-serif');size-adjust:107.3%;ascent-override:97.9%;descent-override:32.6%;line-gap-override:9.3%;font-weight:400}
            @font-face{font-family:'Poppins Fallback';src:local('Arial'),local('Helvetica Neue'),local('sans-serif');size-adjust:107.3%;ascent-override:97.9%;descent-override:32.6%;line-gap-override:9.3%;font-weight:500}
            @font-face{font-family:'Poppins Fallback';src:local('Arial'),local('Helvetica Neue'),local('sans-serif');size-adjust:107.3%;ascent-override:97.9%;descent-override:32.6%;line-gap-override:9.3%;font-weight:600}
            @font-face{font-family:'Poppins Fallback';src:local('Arial'),local('Helvetica Neue'),local('sans-serif');size-adjust:107.3%;ascent-override:97.9%;descent-override:32.6%;line-gap-override:9.3%;font-weight:700}

            /* === Apply Poppins to body so fallback metrics apply globally ===
               v6.2: Was scoped to #MainContainer but the font CLS is global,
               not container-specific. Body-level fallback fixes it everywhere. */
            body,#MainContainer,#MainContainer *,
            .elementor-element-704fbcfa,.elementor-element-704fbcfa *{
                font-family:"Poppins","Poppins Fallback",sans-serif
            }

            /* === v6.23: Fix non-composited wcem-ripple animations ===
               PageSpeed flagged 18 elements using width/height animation
               (not GPU-compositable). Override to use transform:scale instead. */
            .wcem-pulse-dot::before,
            .wcem-pulse-dot::after{
                will-change:transform,opacity;
                animation-name:prepmedico-ripple !important
            }
            @keyframes prepmedico-ripple{
                0%{transform:scale(1);opacity:1}
                100%{transform:scale(2.5);opacity:0}
            }

            /* === YouTube facade === */
            .prepmedico-yt-facade{position:relative;cursor:pointer;background-color:#000;background-size:cover;background-position:center}
            .prepmedico-yt-facade::before{content:'';position:absolute;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,.3)}
            .prepmedico-yt-facade .prepmedico-yt-play{position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);width:68px;height:48px;background:rgba(255,0,0,.8);border-radius:14px;display:flex;align-items:center;justify-content:center;transition:background .2s}
            .prepmedico-yt-facade:hover .prepmedico-yt-play{background:red}
            .prepmedico-yt-facade .prepmedico-yt-play::after{content:'';border-style:solid;border-width:10px 0 10px 20px;border-color:transparent transparent transparent #fff}

            .prepmedico-video-facade .elementor-wrapper{position:relative;width:100%;overflow:hidden}
            .prepmedico-video-facade .prepmedico-video-stopped{width:100%;height:100%}
            .swiper-slide .prepmedico-yt-facade{aspect-ratio:9/16 !important;max-width:100% !important;width:100% !important;margin:0 !important;min-height:0 !important}
        </style>
        <?php
    }

    // =========================================================================
    // FONT DISPLAY FIX
    // =========================================================================

    public function fix_font_display() {
        ?>
        <style id="prepmedico-font-display-fix">
        /*
         * v6.25: COMPLETE POPPINS SELF-HOSTING — replaces Google Fonts CSS link.
         * @font-face declarations with direct woff2 URLs (same CDN Google uses).
         * font-display:optional = use if already cached, otherwise use fallback.
         * Covers weights 300-700 normal+italic (matches Elementor kit configuration).
         * The 400+600 files are also preloaded in add_preconnect() for above-fold text.
         */
        @font-face{font-family:'Poppins';font-style:normal;font-weight:300;font-display:optional;src:url(https://fonts.gstatic.com/s/poppins/v24/pxiByp8kv8JHgFVrLDz8Z1xlFQ.woff2) format('woff2');unicode-range:U+0000-00FF,U+0131,U+0152-0153,U+02BB-02BC,U+02C6,U+02DA,U+02DC,U+0304,U+0308,U+0329,U+2000-206F,U+20AC,U+2122,U+2191,U+2193,U+2212,U+2215,U+FEFF,U+FFFD}
        @font-face{font-family:'Poppins';font-style:italic;font-weight:300;font-display:optional;src:url(https://fonts.gstatic.com/s/poppins/v24/pxiDyp8kv8JHgFVrJJLm21lVFteOcEg.woff2) format('woff2');unicode-range:U+0000-00FF,U+0131,U+0152-0153,U+02BB-02BC,U+02C6,U+02DA,U+02DC,U+0304,U+0308,U+0329,U+2000-206F,U+20AC,U+2122,U+2191,U+2193,U+2212,U+2215,U+FEFF,U+FFFD}
        @font-face{font-family:'Poppins';font-style:normal;font-weight:400;font-display:optional;src:url(https://fonts.gstatic.com/s/poppins/v24/pxiEyp8kv8JHgFVrJJfecg.woff2) format('woff2');unicode-range:U+0000-00FF,U+0131,U+0152-0153,U+02BB-02BC,U+02C6,U+02DA,U+02DC,U+0304,U+0308,U+0329,U+2000-206F,U+20AC,U+2122,U+2191,U+2193,U+2212,U+2215,U+FEFF,U+FFFD}
        @font-face{font-family:'Poppins';font-style:italic;font-weight:400;font-display:optional;src:url(https://fonts.gstatic.com/s/poppins/v24/pxiGyp8kv8JHgFVrJJLed3FBGlTm.woff2) format('woff2');unicode-range:U+0000-00FF,U+0131,U+0152-0153,U+02BB-02BC,U+02C6,U+02DA,U+02DC,U+0304,U+0308,U+0329,U+2000-206F,U+20AC,U+2122,U+2191,U+2193,U+2212,U+2215,U+FEFF,U+FFFD}
        @font-face{font-family:'Poppins';font-style:normal;font-weight:500;font-display:optional;src:url(https://fonts.gstatic.com/s/poppins/v24/pxiByp8kv8JHgFVrLGT9Z1xlFQ.woff2) format('woff2');unicode-range:U+0000-00FF,U+0131,U+0152-0153,U+02BB-02BC,U+02C6,U+02DA,U+02DC,U+0304,U+0308,U+0329,U+2000-206F,U+20AC,U+2122,U+2191,U+2193,U+2212,U+2215,U+FEFF,U+FFFD}
        @font-face{font-family:'Poppins';font-style:italic;font-weight:500;font-display:optional;src:url(https://fonts.gstatic.com/s/poppins/v24/pxiDyp8kv8JHgFVrJJLmg1hVFteOcEg.woff2) format('woff2');unicode-range:U+0000-00FF,U+0131,U+0152-0153,U+02BB-02BC,U+02C6,U+02DA,U+02DC,U+0304,U+0308,U+0329,U+2000-206F,U+20AC,U+2122,U+2191,U+2193,U+2212,U+2215,U+FEFF,U+FFFD}
        @font-face{font-family:'Poppins';font-style:normal;font-weight:600;font-display:optional;src:url(https://fonts.gstatic.com/s/poppins/v24/pxiByp8kv8JHgFVrLEj6Z1xlFQ.woff2) format('woff2');unicode-range:U+0000-00FF,U+0131,U+0152-0153,U+02BB-02BC,U+02C6,U+02DA,U+02DC,U+0304,U+0308,U+0329,U+2000-206F,U+20AC,U+2122,U+2191,U+2193,U+2212,U+2215,U+FEFF,U+FFFD}
        @font-face{font-family:'Poppins';font-style:italic;font-weight:600;font-display:optional;src:url(https://fonts.gstatic.com/s/poppins/v24/pxiDyp8kv8JHgFVrJJLmr19VFteOcEg.woff2) format('woff2');unicode-range:U+0000-00FF,U+0131,U+0152-0153,U+02BB-02BC,U+02C6,U+02DA,U+02DC,U+0304,U+0308,U+0329,U+2000-206F,U+20AC,U+2122,U+2191,U+2193,U+2212,U+2215,U+FEFF,U+FFFD}
        @font-face{font-family:'Poppins';font-style:normal;font-weight:700;font-display:optional;src:url(https://fonts.gstatic.com/s/poppins/v24/pxiByp8kv8JHgFVrLCz7Z1xlFQ.woff2) format('woff2');unicode-range:U+0000-00FF,U+0131,U+0152-0153,U+02BB-02BC,U+02C6,U+02DA,U+02DC,U+0304,U+0308,U+0329,U+2000-206F,U+20AC,U+2122,U+2191,U+2193,U+2212,U+2215,U+FEFF,U+FFFD}
        @font-face{font-family:'Poppins';font-style:italic;font-weight:700;font-display:optional;src:url(https://fonts.gstatic.com/s/poppins/v24/pxiDyp8kv8JHgFVrJJLmy15VFteOcEg.woff2) format('woff2');unicode-range:U+0000-00FF,U+0131,U+0152-0153,U+02BB-02BC,U+02C6,U+02DA,U+02DC,U+0304,U+0308,U+0329,U+2000-206F,U+20AC,U+2122,U+2191,U+2193,U+2212,U+2215,U+FEFF,U+FFFD}

        /* Font Awesome — swap is fine, icons don't cause layout shift */
        @font-face{font-family:'Font Awesome 6 Brands';font-display:swap !important}
        @font-face{font-family:'Font Awesome 6 Free';font-display:swap !important}
        @font-face{font-family:'Font Awesome 5 Brands';font-display:swap !important}
        @font-face{font-family:'Font Awesome 5 Free';font-display:swap !important}
        @font-face{font-family:'FontAwesome';font-display:swap !important}
        @font-face{font-family:'brandon-grotesque';font-display:swap !important}
        @font-face{font-family:'brandon-grotesque-light';font-display:swap !important}
        @font-face{font-family:'Brandon Grotesque';font-display:swap !important}
        </style>
        <?php
    }

    // =========================================================================
    // LCP PRELOAD — v6.2: Hardcoded map first, then auto-detect, then ID fallback
    // =========================================================================

    // =========================================================================
    // LCP PRELOAD — v6.2: Hardcoded map first, then auto-detect, then ID fallback
    // =========================================================================

    public function preload_lcp_image() {
        $result = $this->get_lcp_image_url_with_source();
        $image_url = $result['url'];
        $source = $result['source'];

        // v6.2: Diagnostic comment so we can verify in View Source what fired.
        // Look at <head> on the rendered page to see this — it's invaluable
        // when LCP regresses on a future redesign.
        echo '<!-- PrepMedico LCP: source=' . esc_html( $source ) . ' -->' . "\n";

        if ( empty( $image_url ) ) {
            return;
        }

        $type = '';
        $ext = strtolower( pathinfo( parse_url( $image_url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
        $type_map = array(
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png'  => 'image/png',
            'webp' => 'image/webp',
            'gif'  => 'image/gif',
            'svg'  => 'image/svg+xml',
            'avif' => 'image/avif',
        );
        if ( isset( $type_map[ $ext ] ) ) {
            $type = ' type="' . $type_map[ $ext ] . '"';
        }

        echo '<link rel="preload" as="image" href="' . esc_url( $image_url ) . '" fetchpriority="high"' . $type . '>' . "\n";
    }

    /**
     * Resolve LCP image URL with diagnostic info about which strategy worked.
     * Order: path map → manual override → auto-detect → element ID fallback.
     */
    private function get_lcp_image_url_with_source() {
        // 1. Path-based hardcoded map (most reliable)
        $path = isset( $_SERVER['REQUEST_URI'] )
            ? parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH )
            : '/';
        // Normalize: '/' is special, otherwise strip trailing slash for consistency
        if ( $path !== '/' ) {
            $path = rtrim( $path, '/' );
        }
        if ( ! empty( $this->lcp_images_by_path[ $path ] ) ) {
            $entry = $this->lcp_images_by_path[ $path ];

            // v6.20: Device-aware LCP images
            if ( is_array( $entry ) ) {
                $device = $this->is_mobile_request() ? 'mobile' : 'desktop';
                $url = isset( $entry[ $device ] ) ? $entry[ $device ] : '';
                // Fallback: if mobile not set, use desktop; vice versa
                if ( empty( $url ) ) {
                    $url = isset( $entry['desktop'] ) ? $entry['desktop'] : ( isset( $entry['mobile'] ) ? $entry['mobile'] : '' );
                }
                if ( ! empty( $url ) ) {
                    return array( 'url' => $url, 'source' => 'path-map-' . $device );
                }
            } else {
                // Legacy string format — same image for all devices
                return array( 'url' => $entry, 'source' => 'path-map' );
            }
        }

        // 2. Legacy single manual URL
        if ( ! empty( $this->lcp_image_url_manual ) ) {
            return array( 'url' => $this->lcp_image_url_manual, 'source' => 'manual' );
        }

        // 3. Auto-detect from Elementor data
        $auto = $this->auto_detect_lcp_image();
        if ( ! empty( $auto ) ) {
            return array( 'url' => $auto, 'source' => 'auto-detect' );
        }

        // 4. Element ID fallback (specific known container)
        $by_id = $this->detect_elementor_background_image( $this->lcp_element_id_fallback );
        if ( ! empty( $by_id ) ) {
            return array( 'url' => $by_id, 'source' => 'element-id-fallback' );
        }

        return array( 'url' => '', 'source' => 'none' );
    }

    private function get_lcp_image_url() {
        $result = $this->get_lcp_image_url_with_source();
        return $result['url'];
    }

    /**
     * v6: Auto-detect LCP image by scanning Elementor data for the topmost
     * container with a background image. Caches result per page to avoid
     * re-parsing _elementor_data on every request.
     */
    private function auto_detect_lcp_image() {
        $page_id = $this->get_current_page_id();
        if ( ! $page_id ) {
            return '';
        }

        // Cache the result for 12 hours — invalidates on save_post via purge_all_cache
        $cache_key = 'prepmedico_lcp_url_' . $page_id;
        $cached = get_transient( $cache_key );
        if ( $cached !== false ) {
            return $cached === '__none__' ? '' : $cached;
        }

        $elementor_data = get_post_meta( $page_id, '_elementor_data', true );
        if ( empty( $elementor_data ) ) {
            set_transient( $cache_key, '__none__', 12 * HOUR_IN_SECONDS );
            return '';
        }
        if ( is_string( $elementor_data ) ) {
            $elementor_data = json_decode( $elementor_data, true );
        }
        if ( ! is_array( $elementor_data ) ) {
            set_transient( $cache_key, '__none__', 12 * HOUR_IN_SECONDS );
            return '';
        }

        // Walk top-level containers/sections. The first one with a background
        // image is almost always the LCP candidate.
        foreach ( $elementor_data as $element ) {
            if ( ! is_array( $element ) ) {
                continue;
            }
            $url = $this->extract_background_url( $element );
            if ( ! empty( $url ) ) {
                set_transient( $cache_key, $url, 12 * HOUR_IN_SECONDS );
                return $url;
            }

            // Check first-level children too — some templates wrap the hero
            // in an outer container with no bg, hero is one level down.
            if ( ! empty( $element['elements'] ) && is_array( $element['elements'] ) ) {
                foreach ( $element['elements'] as $child ) {
                    if ( ! is_array( $child ) ) {
                        continue;
                    }
                    $url = $this->extract_background_url( $child );
                    if ( ! empty( $url ) ) {
                        set_transient( $cache_key, $url, 12 * HOUR_IN_SECONDS );
                        return $url;
                    }
                }
            }
        }

        set_transient( $cache_key, '__none__', 12 * HOUR_IN_SECONDS );
        return '';
    }

    private function get_current_page_id() {
        $page_id = 0;
        if ( ( is_front_page() || is_home() ) && 'page' === get_option( 'show_on_front' ) ) {
            $page_id = (int) get_option( 'page_on_front' );
        }
        if ( ! $page_id ) {
            $page_id = get_queried_object_id();
        }
        return $page_id;
    }

    private function detect_elementor_background_image( $element_id ) {
        $page_id = $this->get_current_page_id();
        if ( ! $page_id ) {
            return '';
        }

        $elementor_data = get_post_meta( $page_id, '_elementor_data', true );
        if ( empty( $elementor_data ) ) {
            return '';
        }
        if ( is_string( $elementor_data ) ) {
            $elementor_data = json_decode( $elementor_data, true );
        }
        if ( ! is_array( $elementor_data ) ) {
            return '';
        }

        return $this->find_element_background( $elementor_data, $element_id );
    }

    private function find_element_background( $elements, $element_id ) {
        foreach ( $elements as $element ) {
            if ( ! is_array( $element ) ) {
                continue;
            }
            $el_id = isset( $element['id'] ) ? $element['id'] : '';
            if ( $el_id === $element_id ) {
                return $this->extract_background_url( $element );
            }
            if ( ! empty( $element['elements'] ) && is_array( $element['elements'] ) ) {
                $found = $this->find_element_background( $element['elements'], $element_id );
                if ( ! empty( $found ) ) {
                    return $found;
                }
            }
        }
        return '';
    }

    private function extract_background_url( $element ) {
        if ( empty( $element['settings'] ) || ! is_array( $element['settings'] ) ) {
            return '';
        }
        $settings = $element['settings'];

        // Standard background image
        if ( ! empty( $settings['background_image']['url'] ) ) {
            return $settings['background_image']['url'];
        }
        if ( ! empty( $settings['background_image']['id'] ) ) {
            $url = wp_get_attachment_url( $settings['background_image']['id'] );
            if ( $url ) {
                return $url;
            }
        }

        // Slideshow first slide
        if ( ! empty( $settings['background_slideshow_gallery'] ) &&
             is_array( $settings['background_slideshow_gallery'] ) ) {
            $first = reset( $settings['background_slideshow_gallery'] );
            if ( ! empty( $first['url'] ) ) {
                return $first['url'];
            }
        }

        // Overlay image
        if ( ! empty( $settings['background_overlay_image']['url'] ) ) {
            return $settings['background_overlay_image']['url'];
        }

        // v6.2: Hover state background (some homepages animate on scroll using hover bg)
        if ( ! empty( $settings['background_hover_image']['url'] ) ) {
            return $settings['background_hover_image']['url'];
        }

        // v6.2: Tablet/mobile-specific backgrounds (Elementor responsive controls)
        foreach ( array( 'background_image_tablet', 'background_image_mobile' ) as $key ) {
            if ( ! empty( $settings[ $key ]['url'] ) ) {
                return $settings[ $key ]['url'];
            }
        }

        // v6.2: __dynamic__ or motion_fx variants. When Motion FX is enabled, the
        // image may be in 'motion_fx_motion_fx_scrolling' related keys, but more
        // commonly the actual image is still in 'background_image' — we just need
        // to scan more broadly for any url-like value in settings.
        // This is a wide net for unknown future variants.
        foreach ( $settings as $key => $value ) {
            if ( strpos( $key, 'background' ) === false && strpos( $key, 'image' ) === false ) {
                continue;
            }
            if ( is_array( $value ) && ! empty( $value['url'] ) && $this->looks_like_image_url( $value['url'] ) ) {
                return $value['url'];
            }
        }

        return '';
    }

    /**
     * v6.2: Sanity check that a URL looks like an image (for fallback scanner).
     * Avoids returning pixel tracking URLs or unrelated assets.
     */
    private function looks_like_image_url( $url ) {
        if ( ! is_string( $url ) || empty( $url ) ) {
            return false;
        }
        $path = parse_url( $url, PHP_URL_PATH );
        if ( ! $path ) {
            return false;
        }
        $ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
        return in_array( $ext, array( 'jpg', 'jpeg', 'png', 'webp', 'gif', 'avif', 'svg' ), true );
    }

    // =========================================================================
    // THIRD-PARTY SCRIPT DELAY
    // =========================================================================

    public function delay_third_party_scripts( $html ) {
        $delay_patterns = array(
            // === Third-party widgets/trackers ===
            'botpenguin.com',
            'connect.facebook.net',
            'scripts.clarity.ms',
            'analytics.ahrefs.com',
            'cdn.express-chat.com',
            'static.doubleclick.net',
            'googletagmanager.com/gtm.js',
            'googletagmanager.com/gtag',
            'messenger-widget-b',

            // gsap — burns 53ms forced reflow when loaded early
            'gsap.min.js',
            'cdnjs.cloudflare.com/ajax/libs/gsap',

            // Google Site Kit — analytics/consent, no above-fold impact
            // v6.16: matched actual filename from network tree
            // v6.18: also match inline script content (googlesitekit config JSON
            //        is injected as an inline <script> with no src attribute)
            'googlesitekit-consent-mode',
            'googlesitekit',
            '_googlesitekit',       // inline config variable name
            'googlesitekit_data',   // inline data object

            // Elementor instant.page prefetching — not needed for render
            // v6.16: confirmed in network tree as instant-page.min.js
            'instant-page',

            // WooCommerce non-critical chain (confirmed in network tree v6.16)
            'sourcebuster.min.js',          // WC attribution tracker
            'order-attribution.min.js',     // WC order attribution
            'wp-consent-api.min.js',        // Consent API
            'wp-consent-api-integration',   // WC consent integration
            'sourcebuster',                 // fallback pattern
            'order-attribution',            // fallback pattern
            'wp-consent-api',               // fallback pattern
            // woocommerce.min.js: confirmed still loading early in v6.16 network tree
            'frontend/woocommerce.min.js',

            // Phone field library — exact filename from network tree
            'intlTelInput.js',
            'country-code-script.min.js',
            'country-code-script-hello.min.js',
            'country-code-script',
            'country-code-field-for-elementor-form',

            // jQuery UI — datepicker/accordion only, not needed for hero render
            // v6.16: confirmed as ui/core.min.js in network tree
            'jquery-ui/1.',
            '/ui/core.min.js',

            // Animation/layout helpers — confirmed in network tree
            'jquery-numerator.min.js',
            'jquery-numerator',
            'imagesloaded.min.js',
            'imagesloaded',
            'jquery.sticky.min.js',
            'jquery.sticky',

            // WooCommerce cart/payment JS — deferred via safe_defer_js, not delayed
            // (cart fragment refresh depends on these being available early enough)
            // 'jquery.blockUI.min.js' — in safe_defer_js
            // 'js.cookie.min.js'      — in safe_defer_js

            // Hello Elementor theme JS — minor enhancements, not render-critical
            'hello-frontend.js',

            // v6.21: wp-includes scripts safe to delay (were protected by 'wp-includes'
            // in never_delay — now explicitly targeted)
            'wp-consent-api.min.js',
            '/dist/hooks.min.js',
            '/dist/i18n.min.js',

            // v6.21: Elementor Pro elements handler — loads late in chain, not
            // needed for initial render (initialises widgets on DOMContentLoaded)
            'elements-handler.min.js',
        );

        $never_delay = array(
            // Core: never delay these regardless of filename match above
            'jquery.min.js',
            'jquery-migrate',
            '/elementor/assets/js/',     // Elementor core JS
            '/elementor-pro/assets/js/', // Elementor Pro core JS
            'prepmedico',
            // v6.21: 'wp-includes' REMOVED from never_delay!
            // It was protecting wp-consent-api.min.js, hooks.min.js, i18n.min.js
            // and other wp-includes scripts that ARE safe to delay. Instead we
            // protect specific wp-includes scripts that must run immediately:
            'wp-includes/js/jquery/',       // jQuery core
            'wp-includes/js/wp-embed',      // oEmbed (though also removed from wp_head)
            // WooCommerce: only protect cart/checkout/add-to-cart handlers
            // v6.21: tightened from 'woocommerce/assets/js/frontend/cart' which
            // also matched 'woocommerce/assets/js/frontend/cart-fragments'. The
            // woocommerce.min.js frontend script IS safe to delay.
            'cart-fragments.min.js',
            'checkout.min.js',
            'add-to-cart.min.js',
        );

        $delayed_count = 0;

        $html = preg_replace_callback(
            '/<script\b([^>]*)>([\s\S]*?)<\/script>/i',
            function( $match ) use ( $delay_patterns, $never_delay, &$delayed_count ) {
                $full_tag = $match[0];
                $attrs = $match[1];
                $content = $match[2];

                if ( stripos( $attrs, 'prepmedico/delayed' ) !== false ) {
                    return $full_tag;
                }

                $should_delay = false;
                $tag_to_check = $attrs . $content;

                foreach ( $delay_patterns as $pattern ) {
                    if ( stripos( $tag_to_check, $pattern ) !== false ) {
                        $should_delay = true;
                        break;
                    }
                }

                if ( ! $should_delay ) {
                    return $full_tag;
                }

                foreach ( $never_delay as $safe ) {
                    if ( stripos( $tag_to_check, $safe ) !== false ) {
                        return $full_tag;
                    }
                }

                $delayed_count++;

                if ( preg_match( '/type=[\'"][^\'"]*[\'"]/', $attrs ) ) {
                    $new_tag = preg_replace(
                        '/type=[\'"][^\'"]*[\'"]/',
                        'type="prepmedico/delayed"',
                        $full_tag
                    );
                } else {
                    $new_tag = str_replace( '<script', '<script type="prepmedico/delayed"', $full_tag );
                }

                return $new_tag;
            },
            $html
        );

        if ( $delayed_count > 0 ) {
            $restorer = <<<'SCRIPT'
<script id="prepmedico-delay-restorer">
(function(){
    var done=false;
    var events=['scroll','click','touchstart','keydown','mousemove'];
    function restore(){
        if(done)return;
        done=true;
        events.forEach(function(e){window.removeEventListener(e,restore,{passive:true,capture:true})});
        var delayed=document.querySelectorAll('script[type="prepmedico/delayed"]');
        var i=0;
        function next(){
            if(i>=delayed.length)return;
            var old=delayed[i];
            var s=document.createElement('script');
            Array.from(old.attributes).forEach(function(a){
                if(a.name!=='type')s.setAttribute(a.name,a.value);
            });
            if(old.textContent)s.textContent=old.textContent;
            if(s.src){
                s.addEventListener('load',function(){i++;next()});
                s.addEventListener('error',function(){i++;next()});
            }else{
                setTimeout(function(){i++;next()},50);
            }
            old.parentNode.replaceChild(s,old);
        }
        setTimeout(next,100);
    }
    events.forEach(function(e){window.addEventListener(e,restore,{passive:true,capture:true})});
})();
</script>
SCRIPT;
            $html = str_replace( '</body>', $restorer . "\n</body>", $html );
        }

        return $html;
    }

    // =========================================================================
    // YOUTUBE FACADE
    // =========================================================================

    public function youtube_facade( $html ) {
        $pattern = '/(<div[^>]*class="[^"]*elementor-widget-video[^"]*"[^>]*data-settings="([^"]*youtube_url[^"]*)"[^>]*>)([\s\S]*?)(<div[^>]*class="[^"]*elementor-video[^"]*"[^>]*>)\s*(<\/div>)/i';

        $has_videos = false;

        $html = preg_replace_callback( $pattern, function( $match ) use ( &$has_videos ) {
            $widget_open = $match[1];
            $data_settings_raw = $match[2];
            $middle_html = $match[3];
            $video_div_open = $match[4];
            $video_div_close = $match[5];

            $settings_json = html_entity_decode( $data_settings_raw, ENT_QUOTES, 'UTF-8' );
            $settings = json_decode( $settings_json, true );

            if ( empty( $settings['youtube_url'] ) ) {
                return $match[0];
            }

            $youtube_url = $settings['youtube_url'];

            $video_id = '';
            if ( preg_match( '/(?:youtube\.com\/(?:watch\?v=|embed\/|shorts\/)|youtu\.be\/)([a-zA-Z0-9_-]{11})/', $youtube_url, $id_match ) ) {
                $video_id = $id_match[1];
            }

            if ( empty( $video_id ) ) {
                return $match[0];
            }

            $has_videos = true;

            $is_short = ( stripos( $youtube_url, 'shorts' ) !== false );

            $thumb_url = 'https://i.ytimg.com/vi/' . $video_id . '/hqdefault.jpg';
            $facade_style = $is_short
                ? 'aspect-ratio:9/16;max-width:360px;margin:0 auto;'
                : 'aspect-ratio:16/9;';

            $facade_inner = '<div class="prepmedico-yt-facade" '
                . 'style="' . $facade_style . 'width:100%;background-image:url(' . esc_url( $thumb_url ) . ');" '
                . 'data-video-id="' . esc_attr( $video_id ) . '" '
                . 'data-short="' . ( $is_short ? '1' : '0' ) . '" '
                . 'role="button" aria-label="Play video" tabindex="0">'
                . '<div class="prepmedico-yt-play"></div>'
                . '</div>';

            $widget_open_modified = str_replace(
                'elementor-widget-video',
                'elementor-widget-video prepmedico-video-facade',
                $widget_open
            );

            return $widget_open_modified . $middle_html . $video_div_open . $facade_inner . $video_div_close;
        }, $html );

        if ( $has_videos ) {
            $facade_script = <<<'SCRIPT'
<script id="prepmedico-yt-facade-handler">
(function(){
    document.addEventListener('DOMContentLoaded', function(){
        document.querySelectorAll('.prepmedico-video-facade .elementor-video').forEach(function(el){
            el.classList.remove('elementor-video');
            el.classList.add('prepmedico-video-stopped');
        });
    });

    document.addEventListener('click', function(e){
        var facade = e.target.closest('.prepmedico-yt-facade');
        if(!facade) return;
        var videoId = facade.getAttribute('data-video-id');
        var isShort = facade.getAttribute('data-short') === '1';
        if(!videoId) return;

        var iframe = document.createElement('iframe');
        iframe.src = 'https://www.youtube.com/embed/' + videoId + '?autoplay=1&rel=0';
        iframe.style.cssText = 'position:absolute;top:0;left:0;width:100%;height:100%;border:0;';
        iframe.setAttribute('allow','accelerometer;autoplay;clipboard-write;encrypted-media;gyroscope;picture-in-picture');
        iframe.setAttribute('allowfullscreen','');
        iframe.setAttribute('loading','lazy');

        var wrapper = facade.parentElement;
        wrapper.style.position = 'relative';
        wrapper.style.paddingBottom = isShort ? '177.78%' : '56.25%';
        wrapper.style.height = '0';
        wrapper.style.overflow = 'hidden';
        facade.remove();
        wrapper.appendChild(iframe);
    });

    document.addEventListener('keydown', function(e){
        if(e.key === 'Enter' && e.target.classList.contains('prepmedico-yt-facade')){
            e.target.click();
        }
    });
})();
</script>
SCRIPT;
            $html = str_replace( '</body>', $facade_script . "\n</body>", $html );
        }

        return $html;
    }

    // =========================================================================
    // CACHE HEADERS (.htaccess)
    // =========================================================================

    public function ensure_htaccess_rules() {
        $current_version = '6.12.0';
        $stored_version = get_option( 'prepmedico_perf_version', '' );

        if ( $stored_version === $current_version ) {
            $last_check = get_transient( 'prepmedico_htaccess_check' );
            if ( $last_check ) {
                return;
            }
        }

        $htaccess = ABSPATH . '.htaccess';
        if ( ! file_exists( $htaccess ) || ! is_writable( $htaccess ) ) {
            add_action( 'admin_notices', function() {
                echo '<div class="notice notice-warning"><p><strong>PrepMedico Performance:</strong> Cannot write to .htaccess. Cache rules not applied.</p></div>';
            });
            set_transient( 'prepmedico_htaccess_check', 1, DAY_IN_SECONDS );
            return;
        }

        $content = file_get_contents( $htaccess );

        if ( strpos( $content, 'PrepMedico Cache Rules' ) !== false ) {
            $content = preg_replace(
                '/\n?# BEGIN PrepMedico Cache Rules.*?# END PrepMedico Cache Rules\n?/s',
                '',
                $content
            );
        }

        $this->write_htaccess_rules( $content, $htaccess );
        update_option( 'prepmedico_perf_version', $current_version );
        set_transient( 'prepmedico_htaccess_check', 1, DAY_IN_SECONDS );
    }

    private function write_htaccess_rules( $content, $htaccess ) {
        $rules = <<<'HTACCESS'

# BEGIN PrepMedico Cache Rules
<IfModule mod_expires.c>
    ExpiresActive On
    ExpiresDefault "access plus 1 month"
    ExpiresByType image/jpeg "access plus 1 year"
    ExpiresByType image/png "access plus 1 year"
    ExpiresByType image/gif "access plus 1 year"
    ExpiresByType image/webp "access plus 1 year"
    ExpiresByType image/svg+xml "access plus 1 year"
    ExpiresByType image/x-icon "access plus 1 year"
    ExpiresByType image/vnd.microsoft.icon "access plus 1 year"
    ExpiresByType font/woff2 "access plus 1 year"
    ExpiresByType font/woff "access plus 1 year"
    ExpiresByType application/font-woff2 "access plus 1 year"
    ExpiresByType application/font-woff "access plus 1 year"
    ExpiresByType font/ttf "access plus 1 year"
    ExpiresByType application/font-sfnt "access plus 1 year"
    ExpiresByType font/eot "access plus 1 year"
    ExpiresByType application/vnd.ms-fontobject "access plus 1 year"
    ExpiresByType text/css "access plus 1 year"
    ExpiresByType application/javascript "access plus 1 year"
    ExpiresByType text/javascript "access plus 1 year"
    ExpiresByType video/mp4 "access plus 1 year"
    ExpiresByType audio/mpeg "access plus 1 year"
    ExpiresByType text/html "access plus 5 minutes"
</IfModule>

<IfModule mod_deflate.c>
    AddOutputFilterByType DEFLATE text/html
    AddOutputFilterByType DEFLATE text/css
    AddOutputFilterByType DEFLATE text/javascript
    AddOutputFilterByType DEFLATE application/javascript
    AddOutputFilterByType DEFLATE application/json
    AddOutputFilterByType DEFLATE image/svg+xml
    AddOutputFilterByType DEFLATE application/xml
    AddOutputFilterByType DEFLATE text/xml
    AddOutputFilterByType DEFLATE font/woff
    AddOutputFilterByType DEFLATE font/ttf
</IfModule>

<IfModule mod_headers.c>
    <FilesMatch "\.(css|js|gif|png|jpe?g|webp|svg|woff2?|ttf|eot|ico|mp4)$">
        Header set Cache-Control "public, max-age=31536000, immutable"
    </FilesMatch>
    <FilesMatch "\.(html|htm)$">
        Header set Cache-Control "public, max-age=300, must-revalidate"
    </FilesMatch>
    Header unset ETag
    FileETag None
</IfModule>
# END PrepMedico Cache Rules

HTACCESS;

        $marker = '# BEGIN WordPress';
        if ( strpos( $content, $marker ) !== false ) {
            $content = str_replace( $marker, $rules . $marker, $content );
        } else {
            $content = $rules . $content;
        }

        file_put_contents( $htaccess, $content );
    }

    public function activate_htaccess() {
        $htaccess = ABSPATH . '.htaccess';
        if ( ! file_exists( $htaccess ) || ! is_writable( $htaccess ) ) {
            return;
        }
        $content = file_get_contents( $htaccess );
        if ( strpos( $content, 'PrepMedico Cache Rules' ) !== false ) {
            return;
        }
        $this->write_htaccess_rules( $content, $htaccess );
    }

    public function deactivate_htaccess() {
        $htaccess = ABSPATH . '.htaccess';
        if ( ! is_writable( $htaccess ) ) {
            return;
        }
        $content = file_get_contents( $htaccess );
        $content = preg_replace(
            '/\n?# BEGIN PrepMedico Cache Rules.*?# END PrepMedico Cache Rules\n?/s',
            '',
            $content
        );
        file_put_contents( $htaccess, $content );
        delete_transient( 'prepmedico_htaccess_check' );
        delete_option( 'prepmedico_perf_version' );
    }

    // =========================================================================
    // PAGE CACHE SYSTEM
    // =========================================================================

    private function get_cache_dir() {
        return WP_CONTENT_DIR . '/cache/prepmedico';
    }

    /**
     * v6: Aligned mobile detection with the advanced-cache.php drop-in.
     * Previously the plugin used wp_is_mobile() (checks for 'Mobile|Android|
     * Silk|Kindle|BlackBerry|Opera Mini|Opera Mobi') while the drop-in only
     * checked 'mobile|android|iphone'. iPads, Kindles, and some Android
     * tablets generated different keys → cache miss on PageSpeed runs.
     */
    private function is_mobile_request() {
        if ( ! isset( $_SERVER['HTTP_USER_AGENT'] ) ) {
            return false;
        }
        $ua = strtolower( $_SERVER['HTTP_USER_AGENT'] );
        return ( strpos( $ua, 'mobile' ) !== false ||
                 strpos( $ua, 'android' ) !== false ||
                 strpos( $ua, 'iphone' ) !== false );
    }

    private function get_cache_key( $device = null ) {
        $scheme = is_ssl() ? 'https' : 'http';
        $host = isset( $_SERVER['HTTP_HOST'] ) ? $_SERVER['HTTP_HOST'] : '';
        $uri = isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '/';
        // v6.5: Accept explicit device so we can write both mobile + desktop
        // cache files from a single request regardless of the visitor's device.
        if ( $device === null ) {
            $device = $this->is_mobile_request() ? 'mobile' : 'desktop';
        }
        return md5( $scheme . '://' . $host . $uri ) . '_' . $device;
    }

    private function should_cache_request() {
        if ( $_SERVER['REQUEST_METHOD'] !== 'GET' ) {
            return false;
        }
        if ( is_user_logged_in() ) {
            return false;
        }
        if ( is_admin() || is_preview() || defined( 'DOING_CRON' ) || defined( 'XMLRPC_REQUEST' ) ) {
            return false;
        }
        if ( is_search() || is_404() ) {
            return false;
        }
        if ( function_exists( 'is_cart' ) && ( is_cart() || is_checkout() || is_account_page() ) ) {
            return false;
        }
        if ( ! empty( $_COOKIE['woocommerce_items_in_cart'] ) ) {
            return false;
        }
        if ( ! empty( $_POST ) ) {
            return false;
        }
        $skip_params = array( 'add-to-cart', 'removed_item', 'preview', 'wc-ajax', 'nocache' );
        foreach ( $skip_params as $param ) {
            if ( isset( $_GET[ $param ] ) ) {
                return false;
            }
        }
        return true;
    }

    private $cache_this_page = false;

    public function maybe_start_page_cache() {
        if ( $this->should_cache_request() ) {
            $this->cache_this_page = true;
        }
    }

    private function save_to_cache( $html, $device = null ) {
        if ( strlen( $html ) < 255 ) {
            return;
        }
        if ( function_exists( 'is_cart' ) && is_cart() ) {
            return;
        }
        if ( function_exists( 'is_checkout' ) && is_checkout() ) {
            return;
        }
        if ( function_exists( 'is_account_page' ) && is_account_page() ) {
            return;
        }
        $cache_dir = $this->get_cache_dir();
        if ( ! is_dir( $cache_dir ) ) {
            wp_mkdir_p( $cache_dir );
        }
        $device_label = $device ?: ( $this->is_mobile_request() ? 'mobile' : 'desktop' );
        $cached_html  = $html . "\n<!-- Cached by PrepMedico on " . date( 'Y-m-d H:i:s' ) . " device=" . $device_label . " -->";
        $cache_file   = $cache_dir . '/' . $this->get_cache_key( $device ) . '.html';
        @file_put_contents( $cache_file, $cached_html, LOCK_EX );
    }

    public function purge_cache_on_post_save( $post_id ) {
        if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
            return;
        }
        if ( wp_is_post_revision( $post_id ) ) {
            return;
        }
        // v6: Also clear the LCP transient cache when posts are saved
        delete_transient( 'prepmedico_lcp_url_' . $post_id );
        $this->purge_all_cache();
    }

    public function purge_all_cache() {
        $cache_dir = $this->get_cache_dir();
        if ( is_dir( $cache_dir ) ) {
            $files = glob( $cache_dir . '/*.html' );
            if ( $files ) {
                foreach ( $files as $file ) {
                    @unlink( $file );
                }
            }
        }
        // v6: Also flush LCP transients (they have prefix prepmedico_lcp_url_)
        global $wpdb;
        $wpdb->query(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_prepmedico_lcp_url_%' OR option_name LIKE '_transient_timeout_prepmedico_lcp_url_%'"
        );

        // v6.24: Schedule async cache warm — fires 2 seconds after purge
        // so the current request finishes before the warm request hits
        if ( ! wp_next_scheduled( 'prepmedico_warm_cache' ) ) {
            wp_schedule_single_event( time() + 2, 'prepmedico_warm_cache' );
        }
    }

    /**
     * Warm the cache by requesting the homepage (desktop + mobile) in the background.
     * Runs via WP-Cron 2 seconds after any cache purge.
     * Uses a non-logged-in user agent so the cache drop-in doesn't skip it.
     */
    public function warm_cache_async() {
        $home = home_url( '/' );

        // Warm desktop
        wp_remote_get( $home, array(
            'timeout'    => 15,
            'blocking'   => false, // fire and forget
            'user-agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/124 Safari/537.36',
            'headers'    => array( 'X-PrepMedico-Warm' => '1' ),
            'sslverify'  => false,
        ) );

        // Warm mobile (use a mobile UA so device detection creates mobile cache)
        wp_remote_get( $home, array(
            'timeout'    => 15,
            'blocking'   => false,
            'user-agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1 Mobile/21A329 Safari/604.1',
            'headers'    => array( 'X-PrepMedico-Warm' => '1' ),
            'sslverify'  => false,
        ) );
    }

    private function get_cache_stats() {
        $cache_dir = $this->get_cache_dir();
        if ( ! is_dir( $cache_dir ) ) {
            return array( 'files' => 0, 'size' => '0 KB' );
        }
        $files = glob( $cache_dir . '/*.html' );
        $count = $files ? count( $files ) : 0;
        $total_size = 0;
        if ( $files ) {
            foreach ( $files as $file ) {
                $total_size += filesize( $file );
            }
        }
        return array(
            'files' => $count,
            'size'  => size_format( $total_size, 1 ),
        );
    }

    public function add_cache_clear_button( $wp_admin_bar ) {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $stats = $this->get_cache_stats();
        $clear_url = wp_nonce_url( admin_url( 'admin.php?prepmedico_clear_cache=1' ), 'prepmedico_clear_cache' );

        $wp_admin_bar->add_node( array(
            'id'    => 'prepmedico-cache',
            'title' => '⚡ PrepMedico Cache (' . $stats['files'] . ' pages)',
            'href'  => $clear_url,
        ) );
        $wp_admin_bar->add_node( array(
            'id'     => 'prepmedico-cache-clear',
            'parent' => 'prepmedico-cache',
            'title'  => '🗑️ Clear All Cache (' . $stats['size'] . ')',
            'href'   => $clear_url,
        ) );
        $wp_admin_bar->add_node( array(
            'id'     => 'prepmedico-cache-status',
            'parent' => 'prepmedico-cache',
            'title'  => 'WP_CACHE: ' . ( defined( 'WP_CACHE' ) && WP_CACHE ? '✅ ON' : '❌ OFF' ),
            'href'   => '#',
        ) );
    }

    public function handle_cache_clear_request() {
        if ( ! isset( $_GET['prepmedico_clear_cache'] ) ) {
            return;
        }
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        if ( ! wp_verify_nonce( $_GET['_wpnonce'], 'prepmedico_clear_cache' ) ) {
            return;
        }
        $this->purge_all_cache();
        set_transient( 'prepmedico_cache_cleared', 1, 30 );
        // v6.24: purge_all_cache() schedules a warm at +2s via cron.
        // Also schedule an immediate one for responsiveness.
        wp_schedule_single_event( time(), 'prepmedico_warm_cache' );
        // Redirect back to the page the user was on
        $redirect = wp_get_referer();
        if ( ! $redirect ) {
            $redirect = admin_url();
        }
        wp_redirect( $redirect );
        exit;
    }

    public function handle_cache_clear_request_frontend() {
        if ( is_admin() ) {
            return;
        }
        if ( ! isset( $_GET['prepmedico_clear_cache'] ) ) {
            return;
        }
        if ( ! is_user_logged_in() || ! current_user_can( 'manage_options' ) ) {
            return;
        }
        if ( ! wp_verify_nonce( $_GET['_wpnonce'], 'prepmedico_clear_cache' ) ) {
            return;
        }
        $this->purge_all_cache();
        // v6.23: Redirect back to the page the user was on
        $redirect = wp_get_referer();
        if ( ! $redirect ) {
            $redirect = home_url( '/' );
        }
        wp_redirect( $redirect );
        exit;
    }

    public function cache_cleared_notice() {
        if ( get_transient( 'prepmedico_cache_cleared' ) ) {
            delete_transient( 'prepmedico_cache_cleared' );
            echo '<div class="notice notice-success is-dismissible"><p><strong>PrepMedico:</strong> Page cache cleared successfully.</p></div>';
        }
    }

    // =========================================================================
    // PAGE CACHE — ACTIVATION / DEACTIVATION
    // =========================================================================

    public function activate_page_cache() {
        $source = plugin_dir_path( __FILE__ ) . 'advanced-cache.php';
        $dest = WP_CONTENT_DIR . '/advanced-cache.php';
        if ( file_exists( $source ) ) {
            @copy( $source, $dest );
        }
        $this->set_wp_cache_constant( true );
        $cache_dir = $this->get_cache_dir();
        if ( ! is_dir( $cache_dir ) ) {
            wp_mkdir_p( $cache_dir );
        }
        if ( ! file_exists( $cache_dir . '/index.php' ) ) {
            file_put_contents( $cache_dir . '/index.php', '<?php // Silence is golden.' );
        }
        // v6.24: Warm cache immediately on activation
        wp_schedule_single_event( time() + 5, 'prepmedico_warm_cache' );
    }

    public function deactivate_page_cache() {
        $dropin = WP_CONTENT_DIR . '/advanced-cache.php';
        if ( file_exists( $dropin ) ) {
            $content = file_get_contents( $dropin );
            if ( strpos( $content, 'PrepMedico' ) !== false ) {
                @unlink( $dropin );
            }
        }
        $this->set_wp_cache_constant( false );
        $this->purge_all_cache();
    }

    private function set_wp_cache_constant( $enable ) {
        $config_file = ABSPATH . 'wp-config.php';
        if ( ! file_exists( $config_file ) ) {
            $config_file = dirname( ABSPATH ) . '/wp-config.php';
        }
        if ( ! file_exists( $config_file ) || ! is_writable( $config_file ) ) {
            return false;
        }
        $config = file_get_contents( $config_file );
        $config = preg_replace(
            '/\n?\s*define\s*\(\s*[\'"]WP_CACHE[\'"]\s*,\s*(true|false|1|0)\s*\)\s*;\s*\/?\/?[^\n]*\n?/i',
            "\n",
            $config
        );
        if ( $enable ) {
            $config = preg_replace(
                '/^(<\?php\s*)/i',
                "<?php\ndefine('WP_CACHE', true); // Added by PrepMedico Performance\n",
                $config,
                1
            );
        }
        $config = preg_replace( '/\n{3,}/', "\n\n", $config );
        file_put_contents( $config_file, $config );
        return true;
    }
}

new PrepMedico_Performance_Optimizer_V6();