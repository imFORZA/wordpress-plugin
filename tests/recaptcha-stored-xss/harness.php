<?php
/**
 * WordPress subprocess entry for the reCAPTCHA stored-XSS tests.
 *
 * Loads the real plugin inside WordPress and performs one action:
 * install environment pieces, authenticate, dispatch admin-ajax.php,
 * or render a lead-signup / settings surface.
 *
 * Payloads are passed in the environment, never on a shell command line
 * that would be interpreted.
 */

declare(strict_types=1);

const IDX_TEST_WP = '/tmp/idx-recaptcha-wp';
const IDX_TEST_PLUGIN_SLUG = 'idx-broker-platinum/idx-broker-platinum.php';
const IDX_TEST_NONCE_ACTION = 'idx_update_recaptcha_key';
const IDX_TEST_OPTION = 'idx_recaptcha_site_key';

$command = $argv[1] ?? '';

if ('install' === $command) {
    install_wordpress();
    fwrite(STDOUT, "installed\n");
    exit(0);
}

if (!is_file(IDX_TEST_WP . '/wp-load.php')) {
    fwrite(STDERR, "WordPress is not installed at " . IDX_TEST_WP . "\n");
    exit(2);
}

switch ($command) {
    case 'cookies':
        bootstrap_wordpress();
        require IDX_TEST_WP . '/wp-load.php';
        $login = $argv[2] ?? '';
        $cookies = issue_cookies($login);
        fwrite(STDOUT, json_encode($cookies));
        exit(0);

    case 'nonce':
        $cookies = json_decode(getenv('IDX_TEST_COOKIES') ?: '', true);
        if (!is_array($cookies)) {
            fwrite(STDERR, "missing cookies\n");
            exit(2);
        }
        apply_cookies($cookies);
        bootstrap_wordpress();
        require IDX_TEST_WP . '/wp-load.php';
        if (!is_user_logged_in()) {
            fwrite(STDERR, "nonce bootstrap did not authenticate\n");
            exit(2);
        }
        fwrite(STDOUT, wp_create_nonce(IDX_TEST_NONCE_ACTION));
        exit(0);

    case 'ajax':
        $cookies = json_decode(getenv('IDX_TEST_COOKIES') ?: '', true);
        if (!is_array($cookies)) {
            $cookies = array();
        }
        apply_cookies($cookies);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['SERVER_NAME'] = 'localhost';
        $_SERVER['REQUEST_URI'] = '/wp-admin/admin-ajax.php';
        $_SERVER['SERVER_PORT'] = '80';
        $_GET = array();
        $_POST = array(
            'action' => 'idx_update_recaptcha_key',
            'idx_recaptcha_site_key' => getenv('IDX_TEST_SITE_KEY') === false ? '' : (string) getenv('IDX_TEST_SITE_KEY'),
        );
        $nonce = getenv('IDX_TEST_NONCE');
        if (is_string($nonce) && $nonce !== '') {
            $_POST['_ajax_nonce'] = $nonce;
        }
        $_REQUEST = array();
        require IDX_TEST_WP . '/wp-admin/admin-ajax.php';
        exit(0);

    case 'get-option':
        bootstrap_wordpress();
        require IDX_TEST_WP . '/wp-load.php';
        $value = get_option(IDX_TEST_OPTION, null);
        fwrite(STDOUT, json_encode(array('value' => $value)));
        exit(0);

    case 'set-option':
        bootstrap_wordpress();
        require IDX_TEST_WP . '/wp-load.php';
        $raw = getenv('IDX_TEST_SITE_KEY');
        if ($raw === false || $raw === '') {
            delete_option(IDX_TEST_OPTION);
        } else {
            update_option(IDX_TEST_OPTION, $raw, false);
        }
        $value = get_option(IDX_TEST_OPTION, null);
        fwrite(STDOUT, json_encode(array('value' => $value)));
        exit(0);

    case 'render':
        $cookies = json_decode(getenv('IDX_TEST_COOKIES') ?: '', true);
        if (!is_array($cookies)) {
            fwrite(STDERR, "missing cookies\n");
            exit(2);
        }
        apply_cookies($cookies);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['SERVER_NAME'] = 'localhost';
        $_SERVER['REQUEST_URI'] = '/';
        $_SERVER['SERVER_PORT'] = '80';
        bootstrap_wordpress();
        require IDX_TEST_WP . '/wp-load.php';
        $which = $argv[2] ?? '';
        fwrite(STDOUT, render_surface($which));
        exit(0);

    case 'caps':
        $cookies = json_decode(getenv('IDX_TEST_COOKIES') ?: '', true);
        apply_cookies(is_array($cookies) ? $cookies : array());
        bootstrap_wordpress();
        require IDX_TEST_WP . '/wp-load.php';
        $user = wp_get_current_user();
        fwrite(STDOUT, json_encode(array(
            'login' => $user->user_login,
            'roles' => $user->roles,
            'manage_options' => current_user_can('manage_options'),
            'unfiltered_html' => current_user_can('unfiltered_html'),
            'read' => current_user_can('read'),
        )));
        exit(0);

    case 'hooks':
        bootstrap_wordpress();
        require IDX_TEST_WP . '/wp-load.php';
        global $wp_widget_factory;
        $widget_registered = false;
        if (isset($wp_widget_factory->widgets) && is_array($wp_widget_factory->widgets)) {
            foreach ($wp_widget_factory->widgets as $widget) {
                if ($widget instanceof \IDX\Widgets\Impress_Lead_Signup_Widget) {
                    $widget_registered = true;
                    break;
                }
            }
        }
        fwrite(STDOUT, json_encode(array(
            'wp_ajax' => has_action('wp_ajax_idx_update_recaptcha_key') !== false,
            'wp_ajax_nopriv' => has_action('wp_ajax_nopriv_idx_update_recaptcha_key') !== false,
            'shortcode' => shortcode_exists('impress_lead_signup'),
            'widget' => $widget_registered,
        )));
        exit(0);

    default:
        fwrite(STDERR, "unknown command\n");
        exit(2);
}

/**
 * @param array<string, string> $cookies
 */
function apply_cookies(array $cookies): void
{
    $_COOKIE = array();
    if (isset($cookies['auth_name'], $cookies['auth'])) {
        $_COOKIE[$cookies['auth_name']] = $cookies['auth'];
    }
    if (isset($cookies['logged_in_name'], $cookies['logged_in'])) {
        $_COOKIE[$cookies['logged_in_name']] = $cookies['logged_in'];
    }
}

function bootstrap_wordpress(): void
{
    if (!isset($_SERVER['HTTP_HOST'])) {
        $_SERVER['HTTP_HOST'] = 'localhost';
    }
    if (!isset($_SERVER['SERVER_NAME'])) {
        $_SERVER['SERVER_NAME'] = 'localhost';
    }
    if (!isset($_SERVER['REQUEST_URI'])) {
        $_SERVER['REQUEST_URI'] = '/';
    }
    if (!isset($_SERVER['REQUEST_METHOD'])) {
        $_SERVER['REQUEST_METHOD'] = 'GET';
    }
    if (!isset($_SERVER['SERVER_PORT'])) {
        $_SERVER['SERVER_PORT'] = '80';
    }
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
}

/**
 * @return array<string, string>
 */
function issue_cookies(string $login): array
{
    $user = get_user_by('login', $login);
    if (!$user) {
        fwrite(STDERR, "no such user {$login}\n");
        exit(2);
    }
    $expiration = time() + DAY_IN_SECONDS;
    $manager = WP_Session_Tokens::get_instance($user->ID);
    $token = $manager->create($expiration);
    return array(
        'auth_name' => AUTH_COOKIE,
        'auth' => wp_generate_auth_cookie($user->ID, $expiration, 'auth', $token),
        'logged_in_name' => LOGGED_IN_COOKIE,
        'logged_in' => wp_generate_auth_cookie($user->ID, $expiration, 'logged_in', $token),
    );
}

function render_surface(string $which): string
{
    if (!current_user_can('manage_options') && 'admin' === $which) {
        return 'RENDER_ERROR not an administrator';
    }

    if ('admin' === $which) {
        ob_start();
        include WP_PLUGIN_DIR . '/idx-broker-platinum/idx/views/admin.php';
        return (string) ob_get_clean();
    }

    if ('shortcode' === $which) {
        if (!shortcode_exists('impress_lead_signup')) {
            return 'RENDER_ERROR shortcode impress_lead_signup is not registered';
        }
        return (string) do_shortcode('[impress_lead_signup]');
    }

    if ('widget' === $which) {
        if (!class_exists('\IDX\Widgets\Impress_Lead_Signup_Widget')) {
            return 'RENDER_ERROR widget class is not loaded';
        }
        $widget = new \IDX\Widgets\Impress_Lead_Signup_Widget();
        ob_start();
        $widget->widget(
            array(
                'before_widget' => '<section class="widget">',
                'after_widget' => '</section>',
                'before_title' => '<h2>',
                'after_title' => '</h2>',
            ),
            array(
                'title' => 'Lead Sign Up',
                'styles' => 0,
            )
        );
        return (string) ob_get_clean();
    }

    return 'RENDER_ERROR unknown surface ' . $which;
}

function install_wordpress(): void
{
    if (is_file(IDX_TEST_WP . '/wp-load.php') && is_file(IDX_TEST_WP . '/wp-config.php')) {
        return;
    }

    $source = '/tmp/wp-src/wordpress-6.7.1';
    if (!is_dir($source)) {
        $tarball = '/tmp/wp-src/wp671.tar.gz';
        if (!is_dir('/tmp/wp-src')) {
            mkdir('/tmp/wp-src', 0777, true);
        }
        if (!is_file($tarball)) {
            $downloaded = file_get_contents('https://wordpress.org/wordpress-6.7.1.tar.gz');
            if ($downloaded === false) {
                fwrite(STDERR, "failed to download WordPress 6.7.1\n");
                exit(2);
            }
            file_put_contents($tarball, $downloaded);
        }
        $phar = new PharData($tarball);
        $phar->extractTo('/tmp/wp-src', null, true);
    }

    if (is_dir(IDX_TEST_WP)) {
        rrmdir(IDX_TEST_WP);
    }
    copy_tree($source, IDX_TEST_WP);

    $sqlite_src = '/tmp/wp-src/sqlite-plugin/sqlite-database-integration';
    if (!is_dir($sqlite_src)) {
        $zip = '/tmp/wp-src/sqlite.zip';
        if (!is_file($zip)) {
            $downloaded = file_get_contents('https://downloads.wordpress.org/plugin/sqlite-database-integration.2.2.5.zip');
            if ($downloaded === false) {
                fwrite(STDERR, "failed to download sqlite-database-integration 2.2.5\n");
                exit(2);
            }
            file_put_contents($zip, $downloaded);
        }
        $archive = new ZipArchive();
        if ($archive->open($zip) !== true) {
            fwrite(STDERR, "failed to open sqlite plugin zip\n");
            exit(2);
        }
        $archive->extractTo('/tmp/wp-src/sqlite-plugin');
        $archive->close();
    }
    copy_tree($sqlite_src, IDX_TEST_WP . '/wp-content/plugins/sqlite-database-integration');
    copy(
        IDX_TEST_WP . '/wp-content/plugins/sqlite-database-integration/db.copy',
        IDX_TEST_WP . '/wp-content/db.php'
    );

    $plugin_link = IDX_TEST_WP . '/wp-content/plugins/idx-broker-platinum';
    if (!file_exists($plugin_link)) {
        symlink('/agent/repos/wordpress-plugin', $plugin_link);
    }

    $mu = IDX_TEST_WP . '/wp-content/mu-plugins';
    if (!is_dir($mu)) {
        mkdir($mu, 0777, true);
    }
    // Installed after wp_install so the installer itself is not blocked.
    $mu_plugin = $mu . '/block-outbound-http.php';

    $salts = array(
        'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY',
        'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT',
    );
    $salt_lines = '';
    foreach ($salts as $salt) {
        $salt_lines .= "define('" . $salt . "', '" . bin2hex(random_bytes(32)) . "');\n";
    }

    $config = <<<PHP
<?php
define('DB_NAME', 'idx_test');
define('DB_USER', 'unused');
define('DB_PASSWORD', 'unused');
define('DB_HOST', 'localhost');
define('DB_CHARSET', 'utf8');
define('DB_COLLATE', '');
{$salt_lines}
\$table_prefix = 'wp_';
define('WP_DEBUG', true);
define('WP_DEBUG_DISPLAY', false);
define('WP_DEBUG_LOG', '/tmp/idx-recaptcha-wp-debug.log');
define('DISABLE_WP_CRON', true);
define('AUTOMATIC_UPDATER_DISABLED', true);
define('WP_ENVIRONMENT_TYPE', 'local');
if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/');
}
require_once ABSPATH . 'wp-settings.php';
PHP;
    file_put_contents(IDX_TEST_WP . '/wp-config.php', $config);

    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['SERVER_NAME'] = 'localhost';
    $_SERVER['REQUEST_URI'] = '/';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SERVER_PORT'] = '80';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    define('WP_INSTALLING', true);
    require IDX_TEST_WP . '/wp-load.php';
    require IDX_TEST_WP . '/wp-admin/includes/upgrade.php';

    wp_install(
        'Recaptcha XSS Test',
        'admin',
        'admin@example.test',
        false,
        '',
        'placeholder-password'
    );

    $subscriber_id = wp_insert_user(array(
        'user_login' => 'subscriber',
        'user_pass' => 'placeholder-password',
        'user_email' => 'subscriber@example.test',
        'role' => 'subscriber',
    ));
    if (is_wp_error($subscriber_id)) {
        fwrite(STDERR, $subscriber_id->get_error_message() . "\n");
        exit(2);
    }

    seed_plugin_state();
    update_option('active_plugins', array(IDX_TEST_PLUGIN_SLUG));

    $block_http = IDX_TEST_WP . '/wp-content/mu-plugins/block-outbound-http.php';
    if (!is_dir(dirname($block_http))) {
        mkdir(dirname($block_http), 0777, true);
    }
    file_put_contents($block_http, <<<'PHP'
<?php
/**
 * Plugin Name: Block outbound HTTP during reCAPTCHA XSS tests
 */
add_filter('pre_http_request', static function ($pre, $args, $url) {
    return new WP_Error('idx_test_blocked_http', 'outbound HTTP is blocked in this test: ' . $url);
}, 0, 3);
PHP);
}

function seed_plugin_state(): void
{
    $plugin_file = file_get_contents('/agent/repos/wordpress-plugin/idx-broker-platinum.php');
    $version = '2.5.0';
    if (is_string($plugin_file) && preg_match("/IDX_WP_PLUGIN_VERSION = '([^']+)'/", $plugin_file, $match)) {
        $version = $match[1];
    }
    // Keep the stored plugin version current so Initiate_Plugin::update_triggered()
    // does not delete the seeded IDX transients on the next request.
    update_option('idx_plugin_version', $version, false);
    update_option('idx_broker_apikey', 'placeholder-not-a-real-key', false);
    update_option('plugin_wp_listings_settings', array('wp_listings_captcha_site_key' => ''), false);
    update_option(IDX_TEST_OPTION, '6LeLEGIT_placeholder-key', false);

    $expires = time() + DAY_IN_SECONDS;
    store_plugin_transient('idx_clients_accounttype_cache', array('IDX Broker Platinum'), $expires);

    $sitemap = new stdClass();
    $sitemap->name = 'Sitemap';
    $sitemap->url = 'https://example.test/sitemap/';
    $sitemap->systemresults = false;
    $login = new stdClass();
    $login->name = 'User Login';
    $login->url = 'https://example.test/idx/userlogin';
    $login->systemresults = false;
    store_plugin_transient('idx_clients_systemlinks_cache', array($sitemap, $login), $expires);

    $dummy = new stdClass();
    $dummy->uid = 'not-a-widget';
    $dummy->name = 'Unused';
    $dummy->url = 'https://example.test/widget';
    store_plugin_transient('idx_widgetsrc_cache', array($dummy), $expires);
}

function store_plugin_transient(string $name, $data, int $expires): void
{
    // Idx_Api::set_transient() serializes, then update_option() serializes that
    // string again. get_option() unwraps one layer and Idx_Api::get_transient()
    // unwraps the next. Match that layout.
    update_option($name, serialize(array(
        'data' => $data,
        'expiration' => $expires,
    )), false);
}

function copy_tree(string $from, string $to): void
{
    if (!is_dir($to)) {
        mkdir($to, 0777, true);
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        $target = $to . substr($item->getPathname(), strlen($from));
        if ($item->isDir()) {
            if (!is_dir($target)) {
                mkdir($target, 0777, true);
            }
        } else {
            copy($item->getPathname(), $target);
        }
    }
}

function rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        if ($item->isDir()) {
            rmdir($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }
    rmdir($dir);
}
