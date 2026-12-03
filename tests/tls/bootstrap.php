<?php
/**
 * Load WordPress 4.9.2's HTTP API (the version this plugin declares as
 * "Tested up to") and the small helpers that API calls while running.
 *
 * WORDPRESS_SRC must be the extracted wordpress/ directory from
 * https://wordpress.org/wordpress-4.9.2.tar.gz
 * sha256 1f6e9d16cb6b3cd77b754ad806ee67cd4b58a4c15b3a7ddf30b4237e359a437b.
 *
 * Database-backed option/user functions are not loaded. The stand-ins below
 * are limited to values this test supplies. Certificate handling stays in the
 * WordPress and Requests classes that this file requires.
 */

error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
ini_set('display_errors', '1');

$wordpress_src = getenv('WORDPRESS_SRC');
if (!$wordpress_src || !is_file($wordpress_src . '/wp-includes/class-http.php')) {
    fwrite(STDERR, "WORDPRESS_SRC must point at an extracted WordPress 4.9.2 tree.\n");
    exit(2);
}

if (!defined('ABSPATH')) {
    define('ABSPATH', rtrim($wordpress_src, '/') . '/');
}
if (!defined('WPINC')) {
    define('WPINC', 'wp-includes');
}

// Removed in PHP 8. wp_parse_str (formatting.php:4356-4368) still calls it.
// Since PHP 5.4 the function always returned false, which is this plugin's minimum.
if (!function_exists('get_magic_quotes_gpc')) {
    function get_magic_quotes_gpc() {
        return false;
    }
}

require ABSPATH . WPINC . '/version.php';
require ABSPATH . WPINC . '/class-wp-error.php';
require ABSPATH . WPINC . '/plugin.php';
require ABSPATH . WPINC . '/pomo/translations.php';
require ABSPATH . WPINC . '/l10n.php';
require ABSPATH . WPINC . '/kses.php';

// load.php:1094-1096
function is_wp_error($thing) {
    return ($thing instanceof WP_Error);
}

// formatting.php:4356-4368
function wp_parse_str($string, &$array) {
    parse_str($string, $array);
    if (get_magic_quotes_gpc()) {
        $array = stripslashes_deep($array);
    }
    $array = apply_filters('wp_parse_str', $array);
}

// functions.php:3487-3498
function wp_parse_args($args, $defaults = '') {
    if (is_object($args)) {
        $r = get_object_vars($args);
    } elseif (is_array($args)) {
        $r =& $args;
    } else {
        wp_parse_str($args, $r);
    }

    if (is_array($defaults)) {
        return array_merge($defaults, $r);
    }
    return $r;
}

// functions.php:3793-3795 and 5429-5459. mbstring_binary_safe_encoding is a no-op
// unless mbstring.func_overload bit 2 is set, which matches the function body.
function absint($maybeint) {
    return abs(intval($maybeint));
}

function mbstring_binary_safe_encoding($reset = false) {
    static $encodings = array();
    static $overloaded = null;

    if (is_null($overloaded)) {
        $overloaded = function_exists('mb_internal_encoding') && (ini_get('mbstring.func_overload') & 2);
    }
    if (false === $overloaded) {
        return;
    }
    if (!$reset) {
        $encoding = mb_internal_encoding();
        array_push($encodings, $encoding);
        mb_internal_encoding('ISO-8859-1');
    }
    if ($reset && $encodings) {
        $encoding = array_pop($encodings);
        mb_internal_encoding($encoding);
    }
}

function reset_mbstring_encoding() {
    mbstring_binary_safe_encoding(true);
}

// functions.php:976-980 needs the status text after a response is received.
// The certificate decision has already been made by then. 200 and 204 are the
// codes the plugin compares; other codes use the same empty-string fallback
// the real function uses for an unknown code.
function get_status_header_desc($code) {
    $code = absint($code);
    $known = array(
        200 => 'OK',
        204 => 'No Content',
    );
    return isset($known[$code]) ? $known[$code] : '';
}

// general-template.php:695-697 (version) and :645-646 (url via the home option).
function get_bloginfo($show = '', $filter = 'raw') {
    if ($show === 'version') {
        global $wp_version;
        return $wp_version;
    }
    if ($show === 'url') {
        return get_option('home', 'http://example.test');
    }
    return '';
}

function is_multisite() {
    return false;
}

function is_admin() {
    return false;
}

// l10n.php:905 reads this when a non-core text domain is translated.
// An empty directory makes _get_path_to_translation_from_lang_dir return false.
if (!defined('WP_LANG_DIR')) {
    define('WP_LANG_DIR', sys_get_temp_dir() . '/idx-wp-empty-lang');
}
if (!is_dir(WP_LANG_DIR . '/plugins')) {
    mkdir(WP_LANG_DIR . '/plugins', 0755, true);
}
if (!is_dir(WP_LANG_DIR . '/themes')) {
    mkdir(WP_LANG_DIR . '/themes', 0755, true);
}

// formatting.php:2394-2396. plugin_dir_path() in plugin.php calls this.
function trailingslashit($string) {
    return untrailingslashit($string) . '/';
}

function untrailingslashit($string) {
    return rtrim($string, '/\\');
}

// plugin_dir_url() stores a URL on the Ninja Forms action object. It does not
// choose the IDX host. link-template.php plugins_url() needs the plugin
// directory constants, so this returns a fixed local URL instead.
function plugins_url($path = '', $plugin = '') {
    $base = 'http://example.test/wp-content/plugins';
    if ($path === '') {
        return $base;
    }
    return $base . '/' . ltrim($path, '/');
}

$GLOBALS['idx_test_options'] = array(
    'home' => 'http://example.test',
    // Obvious placeholder. Not a credential from any system.
    'idx_broker_apikey' => 'placeholder-access-key',
);

function get_option($option, $default = false) {
    if (array_key_exists($option, $GLOBALS['idx_test_options'])) {
        return $GLOBALS['idx_test_options'][$option];
    }
    return $default;
}

function update_option($option, $value, $autoload = null) {
    $GLOBALS['idx_test_options'][$option] = $value;
    return true;
}

function delete_option($option) {
    unset($GLOBALS['idx_test_options'][$option]);
    return true;
}

function get_transient($transient) {
    return false;
}

function set_transient($transient, $value, $expiration = 0) {
    return true;
}

/**
 * pluggable.php:1121-1156, with wp_verify_nonce (pluggable.php:1978-2026)
 * replaced by a placeholder comparison. The lead and search callers pass
 * $die = false and continue only when the return is truthy, which is what a
 * nonce generated 0-12 hours ago returns (1). The placeholder is not a
 * cryptographic nonce; the TLS assertions require the HTTP call to happen,
 * so a rejected nonce fails the test instead of hiding the request.
 */
function check_ajax_referer($action = -1, $query_arg = false, $die = true) {
    $nonce = '';
    if ($query_arg && isset($_REQUEST[$query_arg])) {
        $nonce = $_REQUEST[$query_arg];
    } elseif (isset($_REQUEST['_ajax_nonce'])) {
        $nonce = $_REQUEST['_ajax_nonce'];
    } elseif (isset($_REQUEST['_wpnonce'])) {
        $nonce = $_REQUEST['_wpnonce'];
    }

    $result = ($nonce === 'placeholder-valid-nonce') ? 1 : false;

    if ($die && false === $result) {
        die('-1');
    }

    return $result;
}

require ABSPATH . WPINC . '/class-requests.php';
Requests::register_autoloader();
Requests::set_certificate_path(ABSPATH . WPINC . '/certificates/ca-bundle.crt');
require ABSPATH . WPINC . '/class-wp-http-proxy.php';
require ABSPATH . WPINC . '/class-wp-http-requests-hooks.php';
require ABSPATH . WPINC . '/class-wp-http-response.php';
require ABSPATH . WPINC . '/class-wp-http-cookie.php';
require ABSPATH . WPINC . '/class-wp-http-requests-response.php';
require ABSPATH . WPINC . '/class-http.php';
require ABSPATH . WPINC . '/http.php';

/**
 * wp_safe_remote_post validates the URL (http.php:514-566) and rejects a
 * loopback address. The test sink is loopback only so this process can
 * present the certificate. In production api.idxbroker.com is a public
 * address, so that private-address branch is not entered. Allowing this
 * host here reaches the same sslverify handling that follows validation.
 */
add_filter('http_request_host_is_external', function ($is_external, $host, $url) {
    if ($host === 'api.idxbroker.com') {
        return true;
    }
    return $is_external;
}, 10, 3);

$debug_file = getenv('IDX_TLS_DEBUG');
if ($debug_file) {
    add_action('http_api_debug', function ($response, $context, $class, $args, $url) use ($debug_file) {
        $row = array(
            'url' => $url,
            'sslverify' => isset($args['sslverify']) ? $args['sslverify'] : null,
            'error' => is_wp_error($response) ? $response->get_error_message() : null,
            'code' => is_wp_error($response) ? null : (isset($response['response']['code']) ? $response['response']['code'] : null),
        );
        file_put_contents($debug_file, json_encode($row) . "\n", FILE_APPEND);
    }, 10, 5);
}

if (!class_exists('Idx_Broker_Plugin')) {
    class Idx_Broker_Plugin {
        const IDX_WP_PLUGIN_VERSION = '2.5.0';
    }
}
