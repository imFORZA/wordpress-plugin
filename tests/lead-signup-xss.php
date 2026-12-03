<?php
/**
 * Stored-XSS regressions for shortcode attributes that are written into public HTML.
 *
 * These tests follow the WordPress 4.9.2 path an Author uses to publish a post
 * (Requires at least 3.7, tested up to 4.9.2 in readme.txt): content_save_pre
 * runs wp_filter_post_kses because Author does not have unfiltered_html, then
 * the_content runs wptexturize, wpautop, shortcode_unautop, and do_shortcode.
 * The WordPress files are the 4.9.2 release; this script does not reimplement them.
 *
 * The assertions are the safe outcome. They fail while the plugin echoes
 * shortcode attributes without encoding.
 *
 * Run: php tests/lead-signup-xss.php
 *
 * Not covered here (different trust or a different sink):
 * - Impress_Lead_Signup_Widget. update() casts agentID to int and strip_tags()
 *   button text, and edit_theme_options is an administrator capability
 *   (wp-admin/includes/schema.php populate_roles_300).
 * - Multisite agent id, which is a manage_options setting, not post content.
 * - recaptcha site key, which is read from plugin options.
 * - idx-platinum link titles, which are written as element text. A quote in
 *   that text does not open an attribute. A tag in that text is post HTML and
 *   goes through wp_kses_post.
 */

error_reporting(E_ALL);
set_error_handler(function ($severity, $message, $file, $line) {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    if ($severity === E_DEPRECATED || $severity === E_USER_DEPRECATED) {
        return true;
    }
    fwrite(STDERR, "PHP notice: {$message} in {$file}:{$line}\n");
    return true;
});

$wp_root = wordpress_root();
require_once $wp_root . '/wp-includes/plugin.php';
require_once $wp_root . '/wp-includes/kses.php';
require_once $wp_root . '/wp-includes/formatting.php';
require_once $wp_root . '/wp-includes/shortcodes.php';

if (!defined('ABSPATH')) {
    define('ABSPATH', $wp_root . '/');
}

$GLOBALS['test_options'] = array(
    'idx_broker_apikey' => 'placeholder-not-a-secret',
    'plugin_wp_listings_settings' => array('wp_listings_captcha_site_key' => ''),
    'idx_recaptcha_site_key' => '',
    'use_balanceTags' => 0,
    'use_smilies' => 0,
    'blog_charset' => 'UTF-8',
    'idx_clients_accounttype_cache' => serialize(array(
        'expiration' => time() + 86400,
        'data' => array('IDX Broker Platinum'),
    )),
    'idx_clients_systemlinks_cache' => serialize(array(
        'expiration' => time() + 86400,
        'data' => array(
            (object) array('name' => 'Sitemap', 'url' => 'https://example.test/idx/sitemap', 'category' => 'map'),
            (object) array('name' => 'Details', 'url' => 'https://example.test/idx/details', 'category' => 'details'),
            (object) array('name' => 'User Login', 'url' => 'https://example.test/idx/userlogin', 'category' => 'login'),
        ),
    )),
);
$GLOBALS['remote_gets'] = array();

class WP_Widget {
    public function __construct($id_base = '', $name = '', $widget_options = array()) {
    }
}

class WP_Error {
    public $errors = array();

    public function __construct($code = '', $message = '') {
        if ($code !== '') {
            $this->errors[$code] = array($message);
        }
    }

    public function get_error_message() {
        return '';
    }
}

function get_option($option, $default = false) {
    if (array_key_exists($option, $GLOBALS['test_options'])) {
        return $GLOBALS['test_options'][$option];
    }
    if (strpos($option, 'idx_clients_cities/') === 0) {
        return serialize(array(
            'expiration' => time() + 86400,
            'data' => array((object) array('name' => 'Portland', 'id' => '1')),
        ));
    }
    if (strpos($option, 'idx_clients_featured') === 0) {
        return serialize(array(
            'expiration' => time() + 86400,
            'data' => array(array(
                'listingPrice' => '250000',
                'address' => '1 Main',
                'acres' => 0,
            )),
        ));
    }
    return $default;
}

function wp_load_alloptions() {
    return array('blog_charset' => 'UTF-8');
}

function wp_allowed_protocols() {
    return array('http', 'https', 'ftp', 'ftps', 'mailto', 'news', 'irc', 'gopher', 'nntp', 'feed', 'telnet', 'mms', 'rtsp', 'svn', 'tel', 'fax', 'xmpp', 'webcal', 'urn');
}

function is_multisite() {
    return false;
}

function is_admin() {
    return false;
}

function __($text, $domain = 'default') {
    return $text;
}

function _e($text, $domain = 'default') {
    echo $text;
}

function _x($text, $context, $domain = 'default') {
    return $text;
}

function plugins_url($path = '', $plugin = '') {
    return 'https://example.test/wp-content/plugins/idx-broker-platinum/' . ltrim($path, '/');
}

function wp_enqueue_style($handle, $src = '', $deps = array(), $ver = false, $media = 'all') {
}

function wp_enqueue_script($handle, $src = '', $deps = array(), $ver = false, $in_footer = false) {
}

function wp_register_script($handle, $src, $deps = array(), $ver = false, $in_footer = false) {
}

function wp_localize_script($handle, $object_name, $l10n) {
}

function wp_remote_get($url, $args = array()) {
    $GLOBALS['remote_gets'][] = $url;
    return array('response' => array('code' => 401), 'body' => '');
}

function wp_remote_post($url, $args = array()) {
    $GLOBALS['remote_gets'][] = $url;
    return array('response' => array('code' => 401), 'body' => '');
}

require_once dirname(__DIR__) . '/idx/autoloader.php';

/*
 * Same hooks WordPress registers for an Author (no unfiltered_html), in the
 * order default-filters.php and kses_init_filters() register them.
 * content_save_pre: convert_invalid_entities (10), wp_filter_post_kses (10),
 * balanceTags (50). wp_insert_post() then wp_unslash()s the saved row.
 * the_content: wptexturize (10), wpautop (10), shortcode_unautop (10),
 * capital_P_dangit (11), do_shortcode (11), convert_smilies (20).
 */
add_filter('content_save_pre', 'convert_invalid_entities');
add_filter('content_save_pre', 'wp_filter_post_kses');
add_filter('content_save_pre', 'balanceTags', 50);

add_filter('the_content', 'wptexturize');
add_filter('the_content', 'wpautop');
add_filter('the_content', 'shortcode_unautop');
add_filter('the_content', 'capital_P_dangit', 11);
add_filter('the_content', 'do_shortcode', 11);
add_filter('the_content', 'convert_smilies', 20);

new \IDX\Shortcodes\Register_Impress_Shortcodes();
do_action('wp_loaded');

if (!shortcode_exists('impress_lead_signup')) {
    fwrite(STDERR, "impress_lead_signup was not registered for a platinum account\n");
    exit(2);
}

$failures = 0;

function author_publish($content) {
    $saved = apply_filters('content_save_pre', $content);
    $saved = wp_unslash($saved);
    $rendered = apply_filters('the_content', $saved);
    return array($saved, $rendered);
}

function check($name, $ok, $detail) {
    global $failures;
    if ($ok) {
        echo "PASS {$name}\n";
        return;
    }
    $failures++;
    echo "FAIL {$name}\n{$detail}\n";
}

function event_handler_attributes($html) {
    $dom = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $found = array();
    foreach ($dom->getElementsByTagName('*') as $element) {
        if (!$element->hasAttributes()) {
            continue;
        }
        foreach ($element->attributes as $attribute) {
            if (preg_match('/^on/i', $attribute->nodeName)) {
                $found[] = $element->tagName . ' ' . $attribute->nodeName . '=' . $attribute->nodeValue;
            }
        }
    }
    return $found;
}

function element_attribute($html, $tag, $id_or_name, $attribute) {
    $dom = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    foreach ($dom->getElementsByTagName($tag) as $element) {
        $id = $element->getAttribute('id');
        $name = $element->getAttribute('name');
        if ($id === $id_or_name || $name === $id_or_name) {
            return $element->hasAttribute($attribute) ? $element->getAttribute($attribute) : null;
        }
    }
    return null;
}

$button_payload = 'Sign Up" onfocus="alert(1)';
list($saved_button, $html_button) = author_publish(
    '[impress_lead_signup button_text=\'' . $button_payload . '\']'
);
$button_handlers = event_handler_attributes($html_button);
$button_value = element_attribute($html_button, 'input', 'impress-widgetsubmit', 'value');
check(
    'author_button_text_survives_kses_but_does_not_open_an_attribute',
    strpos($saved_button, 'onfocus') !== false
        && $button_handlers === array()
        && $button_value === $button_payload,
    "saved=" . $saved_button . "\nvalue=" . var_export($button_value, true) . "\nhandlers=" . var_export($button_handlers, true) . "\nhtml=\n" . $html_button
);

$agent_payload = '7" onfocus="alert(1)';
list($saved_agent, $html_agent) = author_publish(
    '[impress_lead_signup agent_id=\'' . $agent_payload . '\']'
);
$agent_handlers = event_handler_attributes($html_agent);
$agent_value = element_attribute($html_agent, 'input', 'agentOwner', 'value');
check(
    'author_agent_id_survives_kses_and_is_only_an_integer',
    strpos($saved_agent, 'onfocus') !== false
        && $agent_handlers === array()
        && $agent_value !== null
        && preg_match('/^[0-9]+$/', $agent_value) === 1,
    "saved=" . $saved_agent . "\nvalue=" . var_export($agent_value, true) . "\nhandlers=" . var_export($agent_handlers, true) . "\nhtml=\n" . $html_agent
);

list($saved_plain, $html_plain) = author_publish(
    '[impress_lead_signup button_text=\'Sign Up!\' agent_id=\'15\' phone=\'0\' new_window=\'0\']'
);
check(
    'plain_button_text_and_integer_agent_id_still_render',
    element_attribute($html_plain, 'input', 'impress-widgetsubmit', 'value') === 'Sign Up!'
        && element_attribute($html_plain, 'input', 'agentOwner', 'value') === '15'
        && event_handler_attributes($html_plain) === array(),
    $html_plain
);

$other_payload = '1" onfocus="alert(1)';
list(, $html_other) = author_publish(
    '[impress_lead_signup button_text=\'Sign Up!\' phone=\'' . $other_payload . '\' styles=\'' . $other_payload . '\' new_window=\'' . $other_payload . '\' password_field=\'' . $other_payload . '\']'
);
check(
    'other_lead_signup_attributes_do_not_open_handlers',
    event_handler_attributes($html_other) === array()
        && strpos($html_other, 'onfocus') === false
        && element_attribute($html_other, 'input', 'impress-widgetsubmit', 'value') === 'Sign Up!',
    $html_other
);

$display_payload = '3");alert(1);//';
list($saved_display, $html_display) = author_publish(
    '[impress_property_carousel display=\'' . $display_payload . '\']'
);
check(
    'author_carousel_display_is_emitted_as_an_integer',
    strpos($saved_display, 'alert(1)') !== false
        && strpos($html_display, 'alert(1)') === false
        && preg_match('/\$\("\.impress-listing-carousel-(\d+)"\)/', $html_display) === 1
        && preg_match('/items:\s*\d+,/', $html_display) === 1,
    "saved=" . $saved_display . "\nhtml=\n" . $html_display
);

$city_payload = 'combined" onmouseover="alert(1)';
$mls_payload = 'a000" onfocus="alert(1)';
list($saved_city, $html_city) = author_publish(
    '[impress_city_links city_list=\'' . $city_payload . '\' mls=\'' . $mls_payload . '\' use_columns=\'0\']'
);
$city_handlers = event_handler_attributes($html_city);
check(
    'author_city_link_attributes_do_not_open_handlers',
    strpos($saved_city, 'onmouseover') !== false
        && strpos($saved_city, 'onfocus') !== false
        && $city_handlers === array()
        && strpos($html_city, 'Portland') !== false,
    "saved=" . $saved_city . "\nhandlers=" . var_export($city_handlers, true) . "\nhtml=\n" . $html_city
);

$comment_payload = 'featured --><img src=x onerror=alert(1)>';
list($saved_comment, $html_comment) = author_publish(
    '[impress_property_carousel property_type=\'' . $comment_payload . '\' display=\'3\']'
);
check(
    'author_property_type_comment_does_not_keep_an_event_handler',
    event_handler_attributes($html_comment) === array()
        && stripos($html_comment, 'onerror') === false,
    "saved=" . $saved_comment . "\nhtml=\n" . $html_comment
);

if ($GLOBALS['remote_gets'] !== array()) {
    echo "INFO remote fallback used for " . count($GLOBALS['remote_gets']) . " calls (no socket opened)\n";
}

if ($failures > 0) {
    echo "{$failures} failed\n";
    exit(1);
}

echo "all passed\n";
exit(0);

function wordpress_root() {
    $candidates = array();
    $from_env = getenv('WP_ROOT');
    if ($from_env) {
        $candidates[] = $from_env;
    }
    $candidates[] = sys_get_temp_dir() . '/wordpress-4.9.2';
    $candidates[] = '/tmp/wp/wordpress';
    foreach ($candidates as $candidate) {
        if (is_file($candidate . '/wp-includes/version.php')) {
            $version = file_get_contents($candidate . '/wp-includes/version.php');
            if (strpos($version, "\$wp_version = '4.9.2'") !== false) {
                return $candidate;
            }
        }
    }
    $dest_parent = sys_get_temp_dir() . '/wp-src-' . getmypid();
    mkdir($dest_parent, 0700, true);
    $tarball = $dest_parent . '/wordpress-4.9.2.tar.gz';
    $url = 'https://wordpress.org/wordpress-4.9.2.tar.gz';
    $fp = fopen($tarball, 'w');
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_FILE, $fp);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_FAILONERROR, true);
    $ok = curl_exec($ch);
    curl_close($ch);
    fclose($fp);
    if (!$ok) {
        fwrite(STDERR, "Could not download WordPress 4.9.2 from wordpress.org\n");
        exit(2);
    }
    $extract = $dest_parent . '/src';
    mkdir($extract);
    $phar = new PharData($tarball);
    $phar->extractTo($extract, null, true);
    $root = $extract . '/wordpress';
    if (!is_file($root . '/wp-includes/shortcodes.php')) {
        fwrite(STDERR, "WordPress 4.9.2 archive did not contain shortcodes.php\n");
        exit(2);
    }
    return $root;
}
