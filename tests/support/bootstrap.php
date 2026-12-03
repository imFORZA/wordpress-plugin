<?php
/**
 * Test harness for the omnibar location-cache path.
 *
 * WordPress itself is not bundled with this plugin (readme.txt: tested up to 4.9.2).
 * The stubs below cover plugin bootstrap. The HTTP path follows WP_Http::request()
 * in WordPress 4.9.2 (wp-includes/class-http.php): reject_unsafe_urls defaults to
 * false, wp_kses_bad_protocol runs, and the URL is then passed to Requests' cURL
 * transport, which sets CURLOPT_URL and does not set CURLOPT_PATH_AS_IS. libcurl
 * therefore removes dot segments. The host is rewritten to a local router so the
 * suite never contacts api.idxbroker.com; path, query, and the accesskey header
 * are preserved for that normalization.
 */

define('ABSPATH', __DIR__ . '/');
define('WPINC', 'wp-includes');
define('WP_CONTENT_DIR', sys_get_temp_dir() . '/idx-omnibar-test/wp-content');
define('WP_CONTENT_URL', 'http://example.test/wp-content');
define('IMPRESS_IDX_URL', 'http://example.test/wp-content/plugins/idx');
define('IMPRESS_IDX_DIR', dirname(__DIR__, 2) . '/');

if (!is_dir(WP_CONTENT_DIR . '/uploads')) {
    mkdir(WP_CONTENT_DIR . '/uploads', 0777, true);
}

class WP_Error {
    public $errors = array();
    public $error_data = array();

    public function __construct($code = '', $message = '', $data = '') {
        if (empty($code)) {
            return;
        }
        $this->errors[$code][] = $message;
        if (!empty($data)) {
            $this->error_data[$code] = $data;
        }
    }

    public function get_error_message($code = '') {
        if (empty($code)) {
            $code = $this->get_error_code();
        }
        if (isset($this->errors[$code][0])) {
            return $this->errors[$code][0];
        }
        return '';
    }

    public function get_error_code() {
        $codes = array_keys($this->errors);
        if (empty($codes)) {
            return '';
        }
        return $codes[0];
    }
}

class Idx_Test_User {
    public $ID = 0;
    public $allcaps = array();
    public $roles = array();

    public function exists() {
        return $this->ID > 0;
    }
}

class Idx_Test_Ajax_Die extends Exception {
}

$GLOBALS['idx_test_options'] = array(
    'siteurl' => 'http://example.test',
    'home' => 'http://example.test',
    // Obvious placeholder. This is not a real access key.
    'idx_broker_apikey' => 'placeholder-access-key',
);
$GLOBALS['idx_test_user'] = new Idx_Test_User();
$GLOBALS['idx_test_hooks'] = array();
$GLOBALS['idx_test_nonces'] = array();
$GLOBALS['idx_test_api_origin'] = getenv('IDX_TEST_API_ORIGIN');
$GLOBALS['idx_test_requests'] = array();

function idx_test_login_as_subscriber() {
    $user = new Idx_Test_User();
    $user->ID = 2;
    $user->roles = array('subscriber');
    // WordPress 4.9.2 schema.php populate_roles_160() grants subscriber only these.
    $user->allcaps = array(
        'read' => true,
        'level_0' => true,
    );
    $GLOBALS['idx_test_user'] = $user;
}

function idx_test_logout() {
    $GLOBALS['idx_test_user'] = new Idx_Test_User();
}

function __($text, $domain = 'default') {
    return $text;
}

function esc_html($text) {
    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
}

function esc_attr($text) {
    return esc_html($text);
}

function is_wp_error($thing) {
    return $thing instanceof WP_Error;
}

function is_multisite() {
    return false;
}

function is_admin() {
    return false;
}

function is_plugin_active($plugin) {
    return false;
}

function plugin_basename($file) {
    return basename($file);
}

function plugin_dir_path($file) {
    return trailingslashit(dirname($file));
}

function plugin_dir_url($file) {
    return 'http://example.test/wp-content/plugins/idx/';
}

function plugins_url($path = '', $plugin = '') {
    return 'http://example.test/wp-content/plugins/idx/' . ltrim((string) $path, '/');
}

function trailingslashit($string) {
    return rtrim((string) $string, '/\\') . '/';
}

function untrailingslashit($string) {
    return rtrim((string) $string, '/\\');
}

function get_option($option, $default = false) {
    if (array_key_exists($option, $GLOBALS['idx_test_options'])) {
        $value = $GLOBALS['idx_test_options'][$option];
        if ($value === false) {
            return $default;
        }
        return $value;
    }
    return $default;
}

function update_option($option, $value, $autoload = null) {
    $option = trim((string) $option);
    if ($option === '') {
        return false;
    }
    // sanitize_option() in WordPress 4.9.2 has no case for these idx_* options,
    // so the value is stored unchanged aside from the plugin's own htmlspecialchars.
    $GLOBALS['idx_test_options'][$option] = $value;
    return true;
}

function add_option($option, $value = '', $deprecated = '', $autoload = 'yes') {
    if (array_key_exists($option, $GLOBALS['idx_test_options'])) {
        return false;
    }
    $GLOBALS['idx_test_options'][$option] = $value;
    return true;
}

function delete_option($option) {
    unset($GLOBALS['idx_test_options'][$option]);
    return true;
}

function get_blog_option($id, $option, $default = false) {
    return get_option($option, $default);
}

function update_blog_option($id, $option, $value) {
    return update_option($option, $value);
}

function delete_blog_option($id, $option) {
    return delete_option($option);
}

function get_main_site_id() {
    return 1;
}

function get_current_blog_id() {
    return 1;
}

function get_site_url($blog_id = null, $path = '', $scheme = null) {
    return 'http://example.test/' . ltrim((string) $path, '/');
}

function site_url($path = '', $scheme = null) {
    return get_site_url(null, $path, $scheme);
}

function admin_url($path = '', $scheme = 'admin') {
    return 'http://example.test/wp-admin/' . ltrim((string) $path, '/');
}

function bloginfo($show = '') {
    if ($show === 'version') {
        return '4.9.2';
    }
    if ($show === 'url') {
        return 'http://example.test';
    }
    return '';
}

function wp_upload_dir($time = null, $create_dir = true, $refresh_cache = false) {
    $basedir = WP_CONTENT_DIR . '/uploads';
    $baseurl = WP_CONTENT_URL . '/uploads';
    if ($create_dir && !is_dir($basedir)) {
        mkdir($basedir, 0777, true);
    }
    return array(
        'path' => $basedir,
        'url' => $baseurl,
        'subdir' => '',
        'basedir' => $basedir,
        'baseurl' => $baseurl,
        'error' => false,
    );
}

function wp_mkdir_p($target) {
    if (is_dir($target)) {
        return true;
    }
    return mkdir($target, 0777, true);
}

function wp_get_current_user() {
    return $GLOBALS['idx_test_user'];
}

function is_user_logged_in() {
    return wp_get_current_user()->exists();
}

function current_user_can($cap) {
    $user = wp_get_current_user();
    if (!$user->exists()) {
        return false;
    }
    // map_meta_cap() default branch returns the capability unchanged.
    // Subscriber allcaps do not include manage_options.
    return !empty($user->allcaps[$cap]);
}

function wp_create_nonce($action = -1) {
    $value = 'test-nonce-for-' . $action;
    $GLOBALS['idx_test_nonces'][(string) $action] = $value;
    return $value;
}

function wp_verify_nonce($nonce, $action = -1) {
    $nonce = (string) $nonce;
    if ($nonce === '') {
        return false;
    }
    $expected = isset($GLOBALS['idx_test_nonces'][(string) $action])
        ? $GLOBALS['idx_test_nonces'][(string) $action]
        : '';
    if ($expected === '') {
        return false;
    }
    return hash_equals($expected, $nonce) ? 1 : false;
}

function check_ajax_referer($action = -1, $query_arg = false, $die = true) {
    $nonce = '';
    if ($query_arg && isset($_REQUEST[$query_arg])) {
        $nonce = $_REQUEST[$query_arg];
    } elseif (isset($_REQUEST['_ajax_nonce'])) {
        $nonce = $_REQUEST['_ajax_nonce'];
    } elseif (isset($_REQUEST['_wpnonce'])) {
        $nonce = $_REQUEST['_wpnonce'];
    }
    $result = wp_verify_nonce($nonce, $action);
    if ($die && $result === false) {
        wp_die('-1', 403);
    }
    return $result;
}

function wp_die($message = '', $title = '', $args = array()) {
    $text = is_string($message) ? $message : '';
    throw new Idx_Test_Ajax_Die($text);
}

function add_action($hook, $callback, $priority = 10, $accepted_args = 1) {
    return add_filter($hook, $callback, $priority, $accepted_args);
}

function add_filter($hook, $callback, $priority = 10, $accepted_args = 1) {
    $GLOBALS['idx_test_hooks'][$hook][(int) $priority][] = $callback;
    return true;
}

function has_action($hook, $callback = false) {
    return !empty($GLOBALS['idx_test_hooks'][$hook]);
}

function do_action($hook) {
    $args = func_get_args();
    $hook = array_shift($args);
    if (empty($GLOBALS['idx_test_hooks'][$hook])) {
        return;
    }
    $priorities = $GLOBALS['idx_test_hooks'][$hook];
    ksort($priorities);
    foreach ($priorities as $callbacks) {
        foreach ($callbacks as $callback) {
            call_user_func_array($callback, $args);
        }
    }
}

function do_action_ref_array($hook, $args) {
    array_unshift($args, $hook);
    call_user_func_array('do_action', $args);
}

function apply_filters($hook, $value) {
    $args = func_get_args();
    $hook = array_shift($args);
    $value = array_shift($args);
    if (empty($GLOBALS['idx_test_hooks'][$hook])) {
        return $value;
    }
    $priorities = $GLOBALS['idx_test_hooks'][$hook];
    ksort($priorities);
    foreach ($priorities as $callbacks) {
        foreach ($callbacks as $callback) {
            $value = call_user_func_array($callback, array_merge(array($value), $args));
        }
    }
    return $value;
}

function wp_schedule_event($timestamp, $recurrence, $hook, $args = array()) {
    $GLOBALS['idx_test_cron'][$hook] = array(
        'timestamp' => $timestamp,
        'recurrence' => $recurrence,
        'args' => $args,
    );
    return true;
}

function wp_schedule_single_event($timestamp, $hook, $args = array()) {
    return wp_schedule_event($timestamp, false, $hook, $args);
}

function wp_next_scheduled($hook, $args = array()) {
    return isset($GLOBALS['idx_test_cron'][$hook]) ? $GLOBALS['idx_test_cron'][$hook]['timestamp'] : false;
}

function wp_get_schedule($hook, $args = array()) {
    return isset($GLOBALS['idx_test_cron'][$hook]) ? $GLOBALS['idx_test_cron'][$hook]['recurrence'] : false;
}

function wp_clear_scheduled_hook($hook, $args = array()) {
    unset($GLOBALS['idx_test_cron'][$hook]);
}

function wp_enqueue_style($handle, $src = '', $deps = array(), $ver = false, $media = 'all') {
    return true;
}

function wp_enqueue_script($handle, $src = '', $deps = array(), $ver = false, $in_footer = false) {
    return true;
}

function wp_register_script($handle, $src, $deps = array(), $ver = false, $in_footer = false) {
    return true;
}

function wp_localize_script($handle, $object_name, $l10n) {
    return true;
}

function wp_register_style($handle, $src, $deps = array(), $ver = false, $media = 'all') {
    return true;
}

function add_shortcode($tag, $callback) {
    return true;
}

function add_menu_page($page_title, $menu_title, $capability, $menu_slug, $callback = '', $icon_url = '', $position = null) {
    return $menu_slug;
}

function add_submenu_page($parent_slug, $page_title, $menu_title, $capability, $menu_slug, $callback = '') {
    return $menu_slug;
}

function add_meta_box($id, $title, $callback, $screen = null, $context = 'advanced', $priority = 'default', $callback_args = null) {
    return true;
}

function register_setting($option_group, $option_name, $args = array()) {
    return true;
}

function register_activation_hook($file, $callback) {
    return true;
}

function register_deactivation_hook($file, $callback) {
    return true;
}

function register_widget($widget) {
    return true;
}

function deactivate_plugins($plugins, $silent = false, $network_wide = null) {
    return true;
}

function flush_rewrite_rules($hard = true) {
    return true;
}

function selected($selected, $current = true, $echo = true) {
    $result = ((string) $selected === (string) $current) ? ' selected="selected"' : '';
    if ($echo) {
        echo $result;
    }
    return $result;
}

function sanitize_key($key) {
    return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key));
}

function wp_json_encode($data, $options = 0, $depth = 512) {
    return json_encode($data, $options, $depth);
}

function absint($maybeint) {
    return abs((int) $maybeint);
}

function wp_parse_args($args, $defaults = array()) {
    if (is_object($args)) {
        $parsed = get_object_vars($args);
    } elseif (is_array($args)) {
        $parsed = $args;
    } else {
        parse_str((string) $args, $parsed);
    }
    if (is_array($defaults) && $defaults) {
        return array_merge($defaults, $parsed);
    }
    return $parsed;
}

/**
 * Protocol filter copied from WordPress 4.9.2 wp-includes/kses.php so the
 * HTTP stand-in performs the same URL rewrite WP_Http::request() does
 * before cURL sees the URL.
 */
function wp_kses_no_null($string, $options = null) {
    if (!isset($options['slash_zero'])) {
        $options = array('slash_zero' => 'remove');
    }
    $string = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $string);
    if ('remove' == $options['slash_zero']) {
        $string = preg_replace('/\\\\+0+/', '', $string);
    }
    return $string;
}

function wp_kses_decode_entities($string) {
    $string = preg_replace_callback('/&#([0-9]+);/', '_wp_kses_decode_entities_chr', $string);
    $string = preg_replace_callback('/&#[Xx]([0-9A-Fa-f]+);/', '_wp_kses_decode_entities_chr_hexdec', $string);
    return $string;
}

function _wp_kses_decode_entities_chr($match) {
    return chr($match[1]);
}

function _wp_kses_decode_entities_chr_hexdec($match) {
    return chr(hexdec($match[1]));
}

function wp_kses_bad_protocol_once2($string, $allowed_protocols) {
    $string2 = wp_kses_decode_entities($string);
    $string2 = preg_replace('/\s/', '', $string2);
    $string2 = wp_kses_no_null($string2);
    $string2 = strtolower($string2);
    $allowed = false;
    foreach ((array) $allowed_protocols as $one_protocol) {
        if (strtolower($one_protocol) == $string2) {
            $allowed = true;
            break;
        }
    }
    if ($allowed) {
        return "$string2:";
    }
    return '';
}

function wp_kses_bad_protocol_once($string, $allowed_protocols, $count = 1) {
    $string2 = preg_split('/:|&#0*58;|&#x0*3a;/i', $string, 2);
    if (isset($string2[1]) && !preg_match('%/\?%', $string2[0])) {
        $string = trim($string2[1]);
        $protocol = wp_kses_bad_protocol_once2($string2[0], $allowed_protocols);
        if ('feed:' == $protocol) {
            if ($count > 2) {
                return '';
            }
            $string = wp_kses_bad_protocol_once($string, $allowed_protocols, ++$count);
            if (empty($string)) {
                return $string;
            }
        }
        $string = $protocol . $string;
    }
    return $string;
}

function wp_kses_bad_protocol($string, $allowed_protocols) {
    $string = wp_kses_no_null($string);
    $iterations = 0;
    do {
        $original_string = $string;
        $string = wp_kses_bad_protocol_once($string, $allowed_protocols);
    } while ($original_string != $string && ++$iterations < 6);
    if ($original_string != $string) {
        return '';
    }
    return $string;
}

function wp_remote_request($url, $args = array()) {
    $args = wp_parse_args($args);
    $method = isset($args['method']) ? $args['method'] : 'GET';
    // WP_Http::request default reject_unsafe_urls is false, so wp_http_validate_url is skipped.
    // wp_kses_bad_protocol still runs when the function exists.
    if (function_exists('wp_kses_bad_protocol')) {
        if ($url) {
            $url = wp_kses_bad_protocol($url, array('http', 'https', 'ssl'));
        }
    }
    $parts = @parse_url($url);
    if (empty($url) || empty($parts['scheme'])) {
        return new WP_Error('http_request_failed', 'A valid URL was not provided.');
    }
    // Default WP_HTTP_BLOCK_EXTERNAL is unset, so block_request() returns false.

    $path = isset($parts['path']) ? $parts['path'] : '/';
    $query = isset($parts['query']) ? '?' . $parts['query'] : '';
    $origin = $GLOBALS['idx_test_api_origin'];
    if (!is_string($origin) || $origin === '') {
        return new WP_Error('http_request_failed', 'Local API origin is not configured.');
    }
    $local_url = $origin . $path . $query;

    $headers = array();
    if (isset($args['headers']) && is_array($args['headers'])) {
        $headers = $args['headers'];
    }
    $curl_headers = array();
    foreach ($headers as $name => $value) {
        $curl_headers[] = $name . ': ' . $value;
    }

    $ch = curl_init($local_url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HEADER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $curl_headers);
    // Idx_Api passes sslverify => false. Local router is plain HTTP.
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
    curl_setopt($ch, CURLOPT_TIMEOUT, 5);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    if (strtoupper($method) === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        if (isset($args['body'])) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $args['body']);
        }
    }
    $raw = curl_exec($ch);
    if ($raw === false) {
        $error = curl_error($ch);
        curl_close($ch);
        return new WP_Error('http_request_failed', $error);
    }
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $header_size = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $effective = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    curl_close($ch);
    $body = substr($raw, $header_size);
    $GLOBALS['idx_test_requests'][] = array(
        'url_after_kses' => $url,
        'effective_url' => $effective,
        'status' => $status,
        'accesskey_header_present' => isset($headers['accesskey']) && $headers['accesskey'] !== '',
    );
    return array(
        'headers' => array(),
        'body' => $body,
        'response' => array(
            'code' => $status,
            'message' => 'OK',
        ),
        'cookies' => array(),
        'filename' => null,
    );
}

function wp_remote_get($url, $args = array()) {
    $args['method'] = 'GET';
    return wp_remote_request($url, $args);
}

function wp_remote_post($url, $args = array()) {
    $args['method'] = 'POST';
    return wp_remote_request($url, $args);
}

function wp_safe_remote_post($url, $args = array()) {
    return wp_remote_post($url, $args);
}

function wp_safe_remote_get($url, $args = array()) {
    return wp_remote_get($url, $args);
}

/**
 * Same branch as WordPress 4.9.2 wp-admin/admin-ajax.php lines 83-112.
 * Logged-in users hit wp_ajax_{action}. Logged-out users only hit
 * wp_ajax_nopriv_{action}, which this plugin does not register for omnibar.
 */
function idx_test_dispatch_admin_ajax($action) {
    $_REQUEST['action'] = $action;
    $_POST['action'] = $action;
    if (is_user_logged_in()) {
        if (!has_action('wp_ajax_' . $action)) {
            throw new Idx_Test_Ajax_Die('0');
        }
        do_action('wp_ajax_' . $action);
        return;
    }
    if (!has_action('wp_ajax_nopriv_' . $action)) {
        throw new Idx_Test_Ajax_Die('0');
    }
    do_action('wp_ajax_nopriv_' . $action);
}

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
require_once dirname(__DIR__, 2) . '/idx/autoloader.php';

if (!class_exists('Idx_Broker_Plugin')) {
    class Idx_Broker_Plugin {
        const IDX_WP_PLUGIN_VERSION = '2.5.0';
    }
}
