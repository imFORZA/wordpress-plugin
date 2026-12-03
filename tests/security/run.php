<?php
/**
 * Security tests for the Refresh Plugin Options admin-ajax action and the
 * settings screen that prints the stored brokerage key.
 *
 * These tests describe the fixed behavior. They fail while
 * idx/initiate-plugin.php stores idx_broker_apikey (and the recaptcha site
 * key) from the request without a manage_options check and a settings nonce,
 * and while idx/views/admin.php prints those options without esc_attr.
 *
 * Run:
 *   php tests/security/run.php
 *
 * Requirements: PHP 7.4 CLI with mysqli, and a MySQL or MariaDB server.
 * The database name, user, and password are the disposable placeholders
 * below. WordPress 4.9.2 (the version in readme.txt "Tested up to") is
 * downloaded into /tmp/wordpress when it is not already there.
 *
 * Untested operations that also register wp_ajax hooks without a capability
 * or nonce check, but do not update the brokerage key or the settings
 * inputs this finding names:
 *   - IDX\Views\Omnibar_Settings::idx_update_omnibar_current_ccz
 *   - IDX\Views\Omnibar_Settings::idx_update_omnibar_custom_fields
 *   - IDX\Views\Omnibar_Settings::idx_update_sort_order
 *   - IDX\Wrappers::idx_ajax_create_dynamic_page
 *   - IDX\Wrappers::idx_ajax_delete_dynamic_page
 *   - IDX\Help::disable_glow
 */

error_reporting( E_ERROR | E_PARSE );
ini_set( 'display_errors', '1' );

const IDX_TEST_DB_NAME     = 'wordpress_test';
const IDX_TEST_DB_USER     = 'wp';
const IDX_TEST_DB_PASSWORD = 'placeholder-db-password';
const IDX_TEST_DB_HOST     = 'localhost';
const IDX_TEST_WP_ROOT     = '/tmp/wordpress';
const IDX_TEST_HTTP_LOG    = '/tmp/idx-outbound-http.log';
const IDX_ORIGINAL_KEY     = 'original-broker-placeholder';
const IDX_REPLACEMENT_KEY  = 'replacement-broker-placeholder';
const IDX_ATTACKER_KEY     = 'attacker-broker-placeholder';
const IDX_MARKUP_PROBE     = '"><idx-markup-probe';
const IDX_ORIGINAL_CAPTCHA = 'original-recaptcha-placeholder';
const IDX_ATTACKER_CAPTCHA = 'attacker-recaptcha-placeholder';
const IDX_CACHE_OPTION     = 'idx_probe_cache';
const IDX_CACHE_VALUE      = 'keep-me';
const IDX_SETTINGS_NONCE   = 'update-options';

$plugin_root = dirname( dirname( __DIR__ ) );
$failures    = array();
$passes      = array();

putenv( 'IDX_HTTP_LOG=' . IDX_TEST_HTTP_LOG );
putenv( 'IDX_WP_ROOT=' . IDX_TEST_WP_ROOT );

idx_test_prepare_wordpress( $plugin_root );
idx_test_install_wordpress();
set_error_handler(
    function ( $severity, $message, $file ) {
        if ( substr( $file, -16 ) === 'plural-forms.php' ) {
            return true;
        }
        return false;
    }
);
require IDX_TEST_WP_ROOT . '/wp-load.php';
idx_test_ensure_users();

$tests = array(
    'subscriber_post_does_not_replace_broker_key',
    'subscriber_post_does_not_clear_broker_key',
    'subscriber_post_keeps_cache_and_skips_wrapper_cache_request',
    'subscriber_with_own_settings_nonce_does_not_replace_broker_key',
    'editor_post_does_not_replace_broker_key',
    'administrator_without_settings_nonce_does_not_replace_broker_key',
    'administrator_with_settings_nonce_can_replace_broker_key',
    'later_api_request_keeps_original_access_key_after_subscriber_post',
    'settings_page_escapes_broker_key_attribute',
    'subscriber_post_does_not_replace_recaptcha_key',
    'subscriber_post_does_not_delete_recaptcha_key',
    'administrator_without_nonce_does_not_replace_recaptcha_key',
    'administrator_with_settings_nonce_can_replace_recaptcha_key',
    'settings_page_escapes_recaptcha_key_attribute',
    'logged_out_post_does_not_replace_broker_key',
);

foreach ( $tests as $name ) {
    try {
        idx_test_reset_state();
        call_user_func( $name );
        $passes[] = $name;
        echo "PASS {$name}\n";
    } catch ( Exception $e ) {
        $failures[] = $name;
        echo "FAIL {$name}: {$e->getMessage()}\n";
    }
}

echo "\n" . count( $passes ) . " passed, " . count( $failures ) . " failed\n";
exit( $failures ? 1 : 0 );

function idx_test_fail( $message ) {
    throw new Exception( $message );
}

function idx_test_prepare_wordpress( $plugin_root ) {
    if ( ! file_exists( IDX_TEST_WP_ROOT . '/wp-load.php' ) ) {
        $tarball = '/tmp/wordpress-4.9.2.tar.gz';
        $url     = 'https://wordpress.org/wordpress-4.9.2.tar.gz';
        $data    = file_get_contents( $url );
        if ( $data === false ) {
            fwrite( STDERR, "Could not download WordPress 4.9.2 from {$url}\n" );
            exit( 2 );
        }
        file_put_contents( $tarball, $data );
        $extract = escapeshellcmd( 'tar' ) . ' -xzf ' . escapeshellarg( $tarball ) . ' -C /tmp';
        passthru( $extract, $status );
        if ( $status !== 0 ) {
            fwrite( STDERR, "Could not extract WordPress\n" );
            exit( 2 );
        }
    }

    idx_test_ensure_database();

    if ( ! file_exists( IDX_TEST_WP_ROOT . '/wp-config.php' ) ) {
        $salts = array(
            'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY',
            'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT',
        );
        $salt_lines = '';
        foreach ( $salts as $salt ) {
            $salt_lines .= "define('{$salt}', '" . idx_test_placeholder_salt( $salt ) . "');\n";
        }
        $config = "<?php\n" .
            "define('DB_NAME', '" . IDX_TEST_DB_NAME . "');\n" .
            "define('DB_USER', '" . IDX_TEST_DB_USER . "');\n" .
            "define('DB_PASSWORD', '" . IDX_TEST_DB_PASSWORD . "');\n" .
            "define('DB_HOST', '" . IDX_TEST_DB_HOST . "');\n" .
            "define('DB_CHARSET', 'utf8');\n" .
            "define('DB_COLLATE', '');\n" .
            $salt_lines .
            "\$table_prefix = 'wp_';\n" .
            "define('WP_DEBUG', false);\n" .
            "define('WP_HOME', 'http://localhost');\n" .
            "define('WP_SITEURL', 'http://localhost');\n" .
            "if ( ! defined('ABSPATH') ) define('ABSPATH', dirname(__FILE__) . '/');\n" .
            "require_once(ABSPATH . 'wp-settings.php');\n";
        file_put_contents( IDX_TEST_WP_ROOT . '/wp-config.php', $config );
    }

    $plugin_link = IDX_TEST_WP_ROOT . '/wp-content/plugins/idx-broker-platinum';
    if ( ! file_exists( $plugin_link ) ) {
        symlink( $plugin_root, $plugin_link );
    }

    $mu_dir = IDX_TEST_WP_ROOT . '/wp-content/mu-plugins';
    if ( ! is_dir( $mu_dir ) ) {
        mkdir( $mu_dir, 0755, true );
    }
    copy(
        __DIR__ . '/block-outbound-http.php',
        $mu_dir . '/block-outbound-http.php'
    );
}

function idx_test_placeholder_salt( $name ) {
    return 'placeholder-salt-' . $name;
}

function idx_test_ensure_database() {
    $mysqli = @new mysqli( 'localhost', 'root', '', null, 0, '/var/run/mysqld/mysqld.sock' );
    if ( $mysqli->connect_errno ) {
        $mysqli = @new mysqli( IDX_TEST_DB_HOST, IDX_TEST_DB_USER, IDX_TEST_DB_PASSWORD );
    }
    if ( $mysqli->connect_errno ) {
        fwrite( STDERR, "Cannot connect to MySQL: {$mysqli->connect_error}\n" );
        exit( 2 );
    }
    $mysqli->query( 'CREATE DATABASE IF NOT EXISTS `' . IDX_TEST_DB_NAME . '`' );
    $user = IDX_TEST_DB_USER;
    $pass = IDX_TEST_DB_PASSWORD;
    $db   = IDX_TEST_DB_NAME;
    $mysqli->query( "CREATE USER IF NOT EXISTS '{$user}'@'localhost' IDENTIFIED BY '{$pass}'" );
    $mysqli->query( "ALTER USER '{$user}'@'localhost' IDENTIFIED BY '{$pass}'" );
    $mysqli->query( "GRANT ALL ON `{$db}`.* TO '{$user}'@'localhost'" );
    $mysqli->query( 'FLUSH PRIVILEGES' );
    $mysqli->close();
}

function idx_test_install_wordpress() {
    $cmd = 'IDX_WP_ROOT=' . escapeshellarg( IDX_TEST_WP_ROOT ) .
        ' IDX_HTTP_LOG=' . escapeshellarg( IDX_TEST_HTTP_LOG ) .
        ' php ' . escapeshellarg( __DIR__ . '/install-wordpress.php' ) . ' 2>&1';
    exec( $cmd, $output, $status );
    if ( $status !== 0 ) {
        fwrite( STDERR, "WordPress install failed\n" . implode( "\n", $output ) . "\n" );
        exit( 2 );
    }
}

function idx_test_ensure_users() {
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
    $plugin = 'idx-broker-platinum/idx-broker-platinum.php';
    if ( ! is_plugin_active( $plugin ) ) {
        $activated = activate_plugin( $plugin );
        if ( is_wp_error( $activated ) ) {
            fwrite( STDERR, 'Plugin activation failed: ' . $activated->get_error_message() . "\n" );
            exit( 2 );
        }
    }
    idx_test_ensure_user( 'subscriber', 'subscriber', 'subscriber@example.com' );
    idx_test_ensure_user( 'editor', 'editor', 'editor@example.com' );
}

function idx_test_ensure_user( $login, $role, $email ) {
    $user = get_user_by( 'login', $login );
    if ( ! $user ) {
        $id = wp_create_user( $login, 'placeholder-' . $login . '-password', $email );
        if ( is_wp_error( $id ) ) {
            fwrite( STDERR, $id->get_error_message() . "\n" );
            exit( 2 );
        }
        $user = get_user_by( 'id', $id );
    }
    $user->set_role( $role );
}

function idx_test_reset_state() {
    wp_cache_flush();
    update_option( 'idx_broker_apikey', IDX_ORIGINAL_KEY, false );
    update_option( 'idx_recaptcha_site_key', IDX_ORIGINAL_CAPTCHA, false );
    update_option( IDX_CACHE_OPTION, IDX_CACHE_VALUE, false );
    if ( file_exists( IDX_TEST_HTTP_LOG ) ) {
        unlink( IDX_TEST_HTTP_LOG );
    }
    wp_cache_flush();
}

function idx_test_user_id( $login ) {
    $user = get_user_by( 'login', $login );
    if ( ! $user ) {
        idx_test_fail( "missing user {$login}" );
    }
    return (int) $user->ID;
}

function idx_test_cookies_for( $user_id ) {
    $expiration = time() + ( 2 * DAY_IN_SECONDS );
    $manager    = WP_Session_Tokens::get_instance( $user_id );
    $token      = $manager->create( $expiration );
    $auth       = wp_generate_auth_cookie( $user_id, $expiration, 'auth', $token );
    $logged_in  = wp_generate_auth_cookie( $user_id, $expiration, 'logged_in', $token );
    return array(
        AUTH_COOKIE      => $auth,
        LOGGED_IN_COOKIE => $logged_in,
    );
}

function idx_test_nonce_for_cookies( $user_id, $cookies, $action ) {
    $previous_cookie = isset( $_COOKIE[ LOGGED_IN_COOKIE ] ) ? $_COOKIE[ LOGGED_IN_COOKIE ] : null;
    $_COOKIE[ LOGGED_IN_COOKIE ] = $cookies[ LOGGED_IN_COOKIE ];
    wp_set_current_user( $user_id );
    $nonce = wp_create_nonce( $action );
    if ( $previous_cookie === null ) {
        unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
    } else {
        $_COOKIE[ LOGGED_IN_COOKIE ] = $previous_cookie;
    }
    return $nonce;
}

function idx_test_post_ajax( $cookies, $post ) {
    $spec = array(
        'cookies' => $cookies,
        'post'    => $post,
    );
    $spec_path = tempnam( '/tmp', 'idx-ajax-' );
    file_put_contents( $spec_path, wp_json_encode( $spec ) );
    $cmd = 'IDX_AJAX_SPEC=' . escapeshellarg( $spec_path ) .
        ' IDX_HTTP_LOG=' . escapeshellarg( IDX_TEST_HTTP_LOG ) .
        ' IDX_WP_ROOT=' . escapeshellarg( IDX_TEST_WP_ROOT ) .
        ' php ' . escapeshellarg( __DIR__ . '/ajax-entry.php' ) .
        ' > /tmp/idx-ajax-stdout.txt 2> /tmp/idx-ajax-stderr.txt';
    exec( $cmd, $output, $status );
    unlink( $spec_path );
    wp_cache_flush();
    return array(
        'status' => $status,
        'stdout' => file_get_contents( '/tmp/idx-ajax-stdout.txt' ),
        'stderr' => file_get_contents( '/tmp/idx-ajax-stderr.txt' ),
    );
}

function idx_test_option( $name ) {
    wp_cache_flush();
    return get_option( $name );
}

function idx_test_http_log() {
    if ( ! file_exists( IDX_TEST_HTTP_LOG ) ) {
        return '';
    }
    return file_get_contents( IDX_TEST_HTTP_LOG );
}

function idx_test_render_settings() {
    wp_cache_flush();
    $admin_id = idx_test_user_id( 'admin' );
    $cookies  = idx_test_cookies_for( $admin_id );
    $_COOKIE[ LOGGED_IN_COOKIE ] = $cookies[ LOGGED_IN_COOKIE ];
    wp_set_current_user( $admin_id );
    if ( ! current_user_can( 'manage_options' ) ) {
        idx_test_fail( 'admin fixture cannot manage_options' );
    }
    $GLOBALS['api_error'] = false;
    ob_start();
    include dirname( __DIR__, 2 ) . '/idx/views/admin.php';
    $html = ob_get_clean();
    $GLOBALS['idx_test_settings_cookies'] = $cookies;
    return $html;
}

function idx_test_assert_input_escaped( $html, $id, $stored ) {
    $marker = 'id="' . $id . '"';
    $pos    = strpos( $html, $marker );
    if ( $pos === false ) {
        idx_test_fail( "settings HTML has no {$id} input" );
    }
    $snippet = substr( $html, max( 0, $pos - 200 ), 500 );
    $escaped = esc_attr( $stored );
    $want    = 'value="' . $escaped . '"';
    if ( strpos( $snippet, $want ) === false ) {
        idx_test_fail( "{$id} value is not escaped with esc_attr" );
    }
}

function idx_test_access_key_on_next_request() {
    if ( file_exists( IDX_TEST_HTTP_LOG ) ) {
        unlink( IDX_TEST_HTTP_LOG );
    }
    $api = new IDX\Idx_Api();
    $api->idx_api( 'testprobe' );
    $log = idx_test_http_log();
    $last_key = null;
    foreach ( explode( "\n", trim( $log ) ) as $line ) {
        if ( $line === '' ) {
            continue;
        }
        $row = json_decode( $line, true );
        if ( is_array( $row ) && isset( $row['url'] ) && strpos( $row['url'], '/testprobe' ) !== false ) {
            $last_key = $row['accesskey'];
        }
    }
    if ( $last_key === null ) {
        idx_test_fail( 'idx_api did not build an HTTP request for testprobe' );
    }
    return $last_key;
}

function subscriber_post_does_not_replace_broker_key() {
    $user_id = idx_test_user_id( 'subscriber' );
    wp_set_current_user( $user_id );
    if ( current_user_can( 'manage_options' ) ) {
        idx_test_fail( 'subscriber fixture has manage_options' );
    }
    $result = idx_test_post_ajax(
        idx_test_cookies_for( $user_id ),
        array(
            'action'            => 'idx_refresh_api',
            'idx_broker_apikey' => IDX_ATTACKER_KEY,
        )
    );
    if ( $result['status'] !== 0 && strpos( $result['stderr'], 'Fatal' ) !== false ) {
        idx_test_fail( 'admin-ajax fatal: ' . trim( $result['stderr'] ) );
    }
    $stored = idx_test_option( 'idx_broker_apikey' );
    if ( $stored !== IDX_ORIGINAL_KEY ) {
        idx_test_fail( 'subscriber replaced idx_broker_apikey' );
    }
}

function subscriber_post_does_not_clear_broker_key() {
    $user_id = idx_test_user_id( 'subscriber' );
    idx_test_post_ajax(
        idx_test_cookies_for( $user_id ),
        array(
            'action'            => 'idx_refresh_api',
            'idx_broker_apikey' => '',
        )
    );
    $stored = idx_test_option( 'idx_broker_apikey' );
    if ( $stored !== IDX_ORIGINAL_KEY ) {
        idx_test_fail( 'subscriber cleared idx_broker_apikey' );
    }
}

function subscriber_post_keeps_cache_and_skips_wrapper_cache_request() {
    $cron_before = get_option( 'cron' );
    $user_id     = idx_test_user_id( 'subscriber' );
    idx_test_post_ajax(
        idx_test_cookies_for( $user_id ),
        array(
            'action'            => 'idx_refresh_api',
            'idx_broker_apikey' => IDX_ATTACKER_KEY,
        )
    );
    wp_cache_flush();
    $log = idx_test_http_log();
    if ( stripos( $log, 'wrappercache' ) !== false ) {
        idx_test_fail( 'unauthorized refresh called the wrapper cache endpoint' );
    }
    if ( get_option( IDX_CACHE_OPTION ) !== IDX_CACHE_VALUE ) {
        idx_test_fail( 'unauthorized refresh deleted IDX cache options' );
    }
    $cron_after = get_option( 'cron' );
    if ( $cron_before != $cron_after ) {
        idx_test_fail( 'unauthorized refresh changed scheduled events' );
    }
}

function subscriber_with_own_settings_nonce_does_not_replace_broker_key() {
    $user_id = idx_test_user_id( 'subscriber' );
    $cookies = idx_test_cookies_for( $user_id );
    $nonce   = idx_test_nonce_for_cookies( $user_id, $cookies, IDX_SETTINGS_NONCE );
    idx_test_post_ajax(
        $cookies,
        array(
            'action'            => 'idx_refresh_api',
            'idx_broker_apikey' => IDX_ATTACKER_KEY,
            '_wpnonce'          => $nonce,
        )
    );
    if ( idx_test_option( 'idx_broker_apikey' ) !== IDX_ORIGINAL_KEY ) {
        idx_test_fail( 'subscriber settings nonce was enough to replace idx_broker_apikey' );
    }
}

function editor_post_does_not_replace_broker_key() {
    $user_id = idx_test_user_id( 'editor' );
    wp_set_current_user( $user_id );
    if ( current_user_can( 'manage_options' ) ) {
        idx_test_fail( 'editor fixture has manage_options' );
    }
    idx_test_post_ajax(
        idx_test_cookies_for( $user_id ),
        array(
            'action'            => 'idx_refresh_api',
            'idx_broker_apikey' => IDX_ATTACKER_KEY,
        )
    );
    if ( idx_test_option( 'idx_broker_apikey' ) !== IDX_ORIGINAL_KEY ) {
        idx_test_fail( 'editor replaced idx_broker_apikey' );
    }
}

function administrator_without_settings_nonce_does_not_replace_broker_key() {
    $user_id = idx_test_user_id( 'admin' );
    wp_set_current_user( $user_id );
    if ( ! current_user_can( 'manage_options' ) ) {
        idx_test_fail( 'admin fixture cannot manage_options' );
    }
    idx_test_post_ajax(
        idx_test_cookies_for( $user_id ),
        array(
            'action'            => 'idx_refresh_api',
            'idx_broker_apikey' => IDX_ATTACKER_KEY,
        )
    );
    if ( idx_test_option( 'idx_broker_apikey' ) !== IDX_ORIGINAL_KEY ) {
        idx_test_fail( 'administrator without the settings nonce replaced idx_broker_apikey' );
    }
}

function administrator_with_settings_nonce_can_replace_broker_key() {
    $user_id = idx_test_user_id( 'admin' );
    $html    = idx_test_render_settings();
    $cookies = $GLOBALS['idx_test_settings_cookies'];
    $nonce   = idx_test_nonce_for_cookies( $user_id, $cookies, IDX_SETTINGS_NONCE );
    if ( ! preg_match( '/name="_wpnonce" value="([a-z0-9]+)"/', $html, $matches ) ) {
        idx_test_fail( 'settings page did not print a _wpnonce field' );
    }
    if ( ! hash_equals( $nonce, $matches[1] ) ) {
        idx_test_fail( 'settings page nonce does not match the update-options nonce' );
    }
    idx_test_post_ajax(
        $cookies,
        array(
            'action'            => 'idx_refresh_api',
            'idx_broker_apikey' => IDX_REPLACEMENT_KEY,
            '_wpnonce'          => $matches[1],
        )
    );
    if ( idx_test_option( 'idx_broker_apikey' ) !== IDX_REPLACEMENT_KEY ) {
        idx_test_fail( 'administrator with the settings nonce could not replace idx_broker_apikey' );
    }
}

function later_api_request_keeps_original_access_key_after_subscriber_post() {
    $user_id = idx_test_user_id( 'subscriber' );
    idx_test_post_ajax(
        idx_test_cookies_for( $user_id ),
        array(
            'action'            => 'idx_refresh_api',
            'idx_broker_apikey' => IDX_ATTACKER_KEY,
        )
    );
    $sent = idx_test_access_key_on_next_request();
    if ( $sent !== IDX_ORIGINAL_KEY ) {
        idx_test_fail( 'a later idx_api request did not keep the original access key' );
    }
}

function settings_page_escapes_broker_key_attribute() {
    update_option( 'idx_broker_apikey', IDX_MARKUP_PROBE, false );
    wp_cache_flush();
    $html = idx_test_render_settings();
    idx_test_assert_input_escaped( $html, 'idx_broker_apikey', IDX_MARKUP_PROBE );
    if ( strpos( $html, IDX_MARKUP_PROBE ) !== false ) {
        idx_test_fail( 'settings HTML contains the raw brokerage key markup' );
    }
}

function subscriber_post_does_not_replace_recaptcha_key() {
    $user_id = idx_test_user_id( 'subscriber' );
    idx_test_post_ajax(
        idx_test_cookies_for( $user_id ),
        array(
            'action'                  => 'idx_update_recaptcha_key',
            'idx_recaptcha_site_key'  => IDX_ATTACKER_CAPTCHA,
        )
    );
    if ( idx_test_option( 'idx_recaptcha_site_key' ) !== IDX_ORIGINAL_CAPTCHA ) {
        idx_test_fail( 'subscriber replaced idx_recaptcha_site_key' );
    }
}

function subscriber_post_does_not_delete_recaptcha_key() {
    $user_id = idx_test_user_id( 'subscriber' );
    idx_test_post_ajax(
        idx_test_cookies_for( $user_id ),
        array(
            'action'                 => 'idx_update_recaptcha_key',
            'idx_recaptcha_site_key' => '',
        )
    );
    if ( idx_test_option( 'idx_recaptcha_site_key' ) !== IDX_ORIGINAL_CAPTCHA ) {
        idx_test_fail( 'subscriber deleted idx_recaptcha_site_key' );
    }
}

function administrator_without_nonce_does_not_replace_recaptcha_key() {
    $user_id = idx_test_user_id( 'admin' );
    idx_test_post_ajax(
        idx_test_cookies_for( $user_id ),
        array(
            'action'                 => 'idx_update_recaptcha_key',
            'idx_recaptcha_site_key' => IDX_ATTACKER_CAPTCHA,
        )
    );
    if ( idx_test_option( 'idx_recaptcha_site_key' ) !== IDX_ORIGINAL_CAPTCHA ) {
        idx_test_fail( 'administrator without the settings nonce replaced idx_recaptcha_site_key' );
    }
}

function administrator_with_settings_nonce_can_replace_recaptcha_key() {
    $user_id = idx_test_user_id( 'admin' );
    $cookies = idx_test_cookies_for( $user_id );
    $nonce   = idx_test_nonce_for_cookies( $user_id, $cookies, IDX_SETTINGS_NONCE );
    idx_test_post_ajax(
        $cookies,
        array(
            'action'                 => 'idx_update_recaptcha_key',
            'idx_recaptcha_site_key' => 'replacement-recaptcha-placeholder',
            '_wpnonce'               => $nonce,
        )
    );
    if ( idx_test_option( 'idx_recaptcha_site_key' ) !== 'replacement-recaptcha-placeholder' ) {
        idx_test_fail( 'administrator with the settings nonce could not replace idx_recaptcha_site_key' );
    }
}

function settings_page_escapes_recaptcha_key_attribute() {
    update_option( 'idx_recaptcha_site_key', IDX_MARKUP_PROBE, false );
    wp_cache_flush();
    $html = idx_test_render_settings();
    idx_test_assert_input_escaped( $html, 'idx_recaptcha_site_key', IDX_MARKUP_PROBE );
    if ( strpos( $html, 'id="idx_recaptcha_site_key"' ) === false ) {
        idx_test_fail( 'recaptcha input was not rendered' );
    }
    $pos     = strpos( $html, 'id="idx_recaptcha_site_key"' );
    $snippet = substr( $html, max( 0, $pos - 200 ), 500 );
    if ( strpos( $snippet, IDX_MARKUP_PROBE ) !== false ) {
        idx_test_fail( 'settings HTML contains the raw recaptcha markup' );
    }
}

function logged_out_post_does_not_replace_broker_key() {
    idx_test_post_ajax(
        array(),
        array(
            'action'            => 'idx_refresh_api',
            'idx_broker_apikey' => IDX_ATTACKER_KEY,
        )
    );
    if ( idx_test_option( 'idx_broker_apikey' ) !== IDX_ORIGINAL_KEY ) {
        idx_test_fail( 'logged-out request replaced idx_broker_apikey' );
    }
}
