<?php
/**
 * Fails while a signed-in user who can open the dashboard, but who cannot
 * manage_options, can read lead names and email addresses from the IMPress
 * dashboard widget.
 *
 * Run (WordPress 4.9.2, the version readme.txt declares as tested):
 *   php7.4 tests/dashboard-lead-disclosure-test.php
 *
 * The harness installs WordPress 4.9.2 under /tmp/idx-disclosure-harness and
 * uses a local MariaDB database. Defaults:
 *   WP_DB_NAME=wp_idx_test WP_DB_USER=wp WP_DB_PASSWORD=placeholder-db-password WP_DB_HOST=127.0.0.1
 *
 * The IDX Broker HTTP API is not contacted. Responses are produced inside
 * this process from the same JSON shape Idx_Api::idx_api() decodes.
 */

if (PHP_VERSION_ID >= 80000) {
    fwrite(STDERR, "This test must run on PHP 7.4. WordPress 4.9.2 does not boot on PHP 8.\n");
    exit(2);
}

$repo_root = dirname(__DIR__);
$harness = getenv('IDX_HARNESS_DIR') ?: '/tmp/idx-disclosure-harness';
$wp_root = $harness . '/wordpress';
$db_name = getenv('WP_DB_NAME') ?: 'wp_idx_test';
$db_user = getenv('WP_DB_USER') ?: 'wp';
$db_password = getenv('WP_DB_PASSWORD') ?: 'placeholder-db-password';
$db_host = getenv('WP_DB_HOST') ?: '127.0.0.1';
$api_key_placeholder = 'placeholder-not-a-real-key';

$leads_oldest_first = array(
    array('id' => '9001', 'firstName' => 'Iris', 'lastName' => 'Oldest', 'email' => 'iris.oldest@example.test'),
    array('id' => '9002', 'firstName' => 'Bea', 'lastName' => 'Second', 'email' => 'bea.second@example.test'),
    array('id' => '9003', 'firstName' => 'Cal', 'lastName' => 'Third', 'email' => 'cal.third@example.test'),
    array('id' => '9004', 'firstName' => 'Dee', 'lastName' => 'Fourth', 'email' => 'dee.fourth@example.test'),
    array('id' => '9005', 'firstName' => 'Eli', 'lastName' => 'Fifth', 'email' => 'eli.fifth@example.test'),
    array('id' => '9006', 'firstName' => 'Nora', 'lastName' => 'Newest', 'email' => 'nora.newest@example.test'),
);

$shown_leads = array_slice(array_reverse($leads_oldest_first), 0, 5);
$hidden_by_slice = $leads_oldest_first[0];

$failures = array();

function idx_test_fail($message)
{
    global $failures;
    $failures[] = $message;
    fwrite(STDERR, "FAIL: $message\n");
}

function idx_test_pass($message)
{
    fwrite(STDOUT, "PASS: $message\n");
}

function idx_test_contains_marker($html, $marker)
{
    if (strpos($html, $marker) !== false) {
        return true;
    }
    $decoded = html_entity_decode($html, ENT_QUOTES, 'UTF-8');
    return strpos($decoded, $marker) !== false;
}

function idx_test_prepare_wordpress($wp_root, $repo_root)
{
    if (is_file($wp_root . '/wp-admin/index.php')) {
        return;
    }
    if (!is_dir(dirname($wp_root))) {
        mkdir(dirname($wp_root), 0777, true);
    }
    $tarball = dirname($wp_root) . '/wordpress-4.9.2.tar.gz';
    if (!is_file($tarball)) {
        $url = 'https://wordpress.org/wordpress-4.9.2.tar.gz';
        $cmd = 'curl -fsSL -o ' . escapeshellarg($tarball) . ' ' . escapeshellarg($url);
        exec($cmd, $out, $code);
        if ($code !== 0) {
            fwrite(STDERR, "Could not download WordPress 4.9.2 from wordpress.org.\n");
            exit(2);
        }
    }
    $extract_dir = dirname($wp_root);
    exec('tar -xzf ' . escapeshellarg($tarball) . ' -C ' . escapeshellarg($extract_dir), $out, $code);
    if ($code !== 0 || !is_dir($extract_dir . '/wordpress')) {
        fwrite(STDERR, "Could not extract WordPress 4.9.2.\n");
        exit(2);
    }
    if (realpath($extract_dir . '/wordpress') !== realpath($wp_root)) {
        rename($extract_dir . '/wordpress', $wp_root);
    }
}

function idx_test_write_wp_config($wp_root, $db_name, $db_user, $db_password, $db_host)
{
    $config = $wp_root . '/wp-config.php';
    $contents = "<?php\n"
        . "define('DB_NAME', " . var_export($db_name, true) . ");\n"
        . "define('DB_USER', " . var_export($db_user, true) . ");\n"
        . "define('DB_PASSWORD', " . var_export($db_password, true) . ");\n"
        . "define('DB_HOST', " . var_export($db_host, true) . ");\n"
        . "define('DB_CHARSET', 'utf8');\n"
        . "define('DB_COLLATE', '');\n"
        . "define('AUTH_KEY', 'test-auth-key');\n"
        . "define('SECURE_AUTH_KEY', 'test-secure-auth-key');\n"
        . "define('LOGGED_IN_KEY', 'test-logged-in-key');\n"
        . "define('NONCE_KEY', 'test-nonce-key');\n"
        . "define('AUTH_SALT', 'test-auth-salt');\n"
        . "define('SECURE_AUTH_SALT', 'test-secure-auth-salt');\n"
        . "define('LOGGED_IN_SALT', 'test-logged-in-salt');\n"
        . "define('NONCE_SALT', 'test-nonce-salt');\n"
        . "define('WP_DEBUG', true);\n"
        . "define('WP_DEBUG_DISPLAY', true);\n"
        . "define('DISABLE_WP_CRON', true);\n"
        . "define('AUTOMATIC_UPDATER_DISABLED', true);\n"
        . "define('FS_METHOD', 'direct');\n"
        . "\$table_prefix = 'wp_';\n"
        . "if (!defined('ABSPATH')) {\n"
        . "    define('ABSPATH', __DIR__ . '/');\n"
        . "}\n"
        . "require_once ABSPATH . 'wp-settings.php';\n";
    file_put_contents($config, $contents);
}

function idx_test_write_mu_plugin($wp_root, $leads, $log_path)
{
    $dir = $wp_root . '/wp-content/mu-plugins';
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    $plugin = $dir . '/idx-test-http-stub.php';
    $code = "<?php\n"
        . "/*\n"
        . " * Test double for the remote IDX Broker API.\n"
        . " * Idx_Api::idx_api() JSON-decodes the body with json_decode(\$body, false)\n"
        . " * and casts the result to an array. Lead objects keep firstName, lastName,\n"
        . " * email, and id. This file never stores or logs the access key value.\n"
        . " */\n"
        . "add_filter('pre_http_request', function (\$pre, \$args, \$url) {\n"
        . "    \$log = " . var_export($log_path, true) . ";\n"
        . "    \$leads = " . var_export($leads, true) . ";\n"
        . "    \$parts = parse_url(\$url);\n"
        . "    \$host = isset(\$parts['host']) ? \$parts['host'] : '';\n"
        . "    \$path = isset(\$parts['path']) ? \$parts['path'] : '';\n"
        . "    if (\$host !== 'api.idxbroker.com') {\n"
        . "        return new WP_Error('idx_test_http_blocked', 'External HTTP is stubbed in this test.');\n"
        . "    }\n"
        . "    \$headers = isset(\$args['headers']) && is_array(\$args['headers']) ? \$args['headers'] : array();\n"
        . "    \$sent = isset(\$headers['accesskey']) ? (string) \$headers['accesskey'] : '';\n"
        . "    \$stored = (string) get_option('idx_broker_apikey');\n"
        . "    \$login = '';\n"
        . "    if (function_exists('wp_get_current_user')) {\n"
        . "        \$user = wp_get_current_user();\n"
        . "        if (\$user && \$user->exists()) {\n"
        . "            \$login = \$user->user_login;\n"
        . "        }\n"
        . "    }\n"
        . "    \$entry = array(\n"
        . "        'user_login' => \$login,\n"
        . "        'path' => \$path,\n"
        . "        'method' => isset(\$args['method']) ? \$args['method'] : 'GET',\n"
        . "        'accesskey_present' => \$sent !== '',\n"
        . "        'accesskey_matches_stored_option' => \$stored !== '' && hash_equals(\$stored, \$sent),\n"
        . "    );\n"
        . "    file_put_contents(\$log, json_encode(\$entry) . \"\\n\", FILE_APPEND);\n"
        . "    if (\$path === '/leads/lead') {\n"
        . "        \$body = json_encode(\$leads);\n"
        . "    } else {\n"
        . "        \$body = '[]';\n"
        . "    }\n"
        . "    return array(\n"
        . "        'headers' => array(),\n"
        . "        'body' => \$body,\n"
        . "        'response' => array('code' => 200, 'message' => 'OK'),\n"
        . "        'cookies' => array(),\n"
        . "        'filename' => null,\n"
        . "    );\n"
        . "}, 10, 3);\n"
        . "add_action('wp_dashboard_setup', function () {\n"
        . "    \$user = wp_get_current_user();\n"
        . "    \$login = \$user && \$user->exists() ? \$user->user_login : '';\n"
        . "    echo \"\\n<!-- authenticated-user:\" . \$login . \" -->\\n\";\n"
        . "}, 0);\n";
    file_put_contents($plugin, $code);
}

function idx_test_bootstrap_server($request_uri, $php_self)
{
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['SERVER_NAME'] = 'localhost';
    $_SERVER['SERVER_PORT'] = '80';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = $request_uri;
    $_SERVER['PHP_SELF'] = $php_self;
    $_SERVER['SCRIPT_NAME'] = $php_self;
    $_SERVER['QUERY_STRING'] = parse_url($request_uri, PHP_URL_QUERY) ?: '';
    $_SERVER['HTTP_USER_AGENT'] = 'idx-disclosure-test';
    $_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
    $_GET = array();
    $_POST = array();
    $_REQUEST = array();
    if ($_SERVER['QUERY_STRING'] !== '') {
        parse_str($_SERVER['QUERY_STRING'], $_GET);
        $_REQUEST = $_GET;
    }
}

idx_test_prepare_wordpress($wp_root, $repo_root);
idx_test_write_wp_config($wp_root, $db_name, $db_user, $db_password, $db_host);

$log_path = $harness . '/lead-requests.log';
if (is_file($log_path)) {
    unlink($log_path);
}
idx_test_write_mu_plugin($wp_root, $leads_oldest_first, $log_path);

$plugin_dir = $wp_root . '/wp-content/plugins/idx-broker-platinum';
if (is_link($plugin_dir) || is_dir($plugin_dir)) {
    if (is_link($plugin_dir)) {
        unlink($plugin_dir);
    }
}
if (!is_link($plugin_dir)) {
    symlink($repo_root, $plugin_dir);
}

mysqli_report(MYSQLI_REPORT_OFF);
$mysqli = @new mysqli($db_host, $db_user, $db_password);
if ($mysqli->connect_errno) {
    fwrite(STDERR, "Cannot connect to MariaDB/MySQL as the configured test user. Create the database before running this test.\n");
    exit(2);
}
$mysqli->query('CREATE DATABASE IF NOT EXISTS `' . $mysqli->real_escape_string($db_name) . '`');
$mysqli->close();

idx_test_bootstrap_server('/', '/index.php');
define('WP_INSTALLING', true);
require $wp_root . '/wp-load.php';

if (!function_exists('wp_install')) {
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
}
if (!is_blog_installed()) {
    wp_install('IDX Disclosure Test', 'siteadmin', 'siteadmin@example.test', false, '', 'placeholder-password');
}

update_option('idx_plugin_version', '2.5.0');
update_option('idx_migrated_old_table', true);
update_option('idx_broker_apikey', $api_key_placeholder);

require_once ABSPATH . 'wp-admin/includes/plugin.php';
$plugin_file = 'idx-broker-platinum/idx-broker-platinum.php';
if (!is_plugin_active($plugin_file)) {
    $activated = activate_plugin($plugin_file);
    if (is_wp_error($activated)) {
        fwrite(STDERR, "Plugin activation failed: " . $activated->get_error_message() . "\n");
        exit(2);
    }
}

$users = array(
    'subscriber_user' => array('role' => 'subscriber', 'email' => 'subscriber_user@example.test', 'display' => 'Subscriber Tester', 'manage' => false),
    'contributor_user' => array('role' => 'contributor', 'email' => 'contributor_user@example.test', 'display' => 'Contributor Tester', 'manage' => false),
    'author_user' => array('role' => 'author', 'email' => 'author_user@example.test', 'display' => 'Author Tester', 'manage' => false),
    'editor_user' => array('role' => 'editor', 'email' => 'editor_user@example.test', 'display' => 'Editor Tester', 'manage' => false),
    'siteadmin' => array('role' => 'administrator', 'email' => 'siteadmin@example.test', 'display' => 'Site Admin', 'manage' => true),
);

foreach ($users as $login => $spec) {
    $existing = get_user_by('login', $login);
    if (!$existing) {
        $created = wp_insert_user(array(
            'user_login' => $login,
            'user_pass' => 'placeholder-password',
            'user_email' => $spec['email'],
            'role' => $spec['role'],
            'display_name' => $spec['display'],
        ));
        if (is_wp_error($created)) {
            fwrite(STDERR, "Could not create $login: " . $created->get_error_message() . "\n");
            exit(2);
        }
        $existing = get_user_by('login', $login);
    } else {
        wp_update_user(array('ID' => $existing->ID, 'display_name' => $spec['display'], 'role' => $spec['role']));
    }
    $can_read = user_can($existing, 'read');
    $can_manage = user_can($existing, 'manage_options');
    if (!$can_read) {
        idx_test_fail("$login is missing the read capability WordPress grants this role");
    }
    if ($can_manage !== $spec['manage']) {
        idx_test_fail("$login manage_options is " . ($can_manage ? 'true' : 'false') . " and the role setup expected the other value");
    }
}

function idx_test_auth_cookie_file($user_id, $path)
{
    $expiration = time() + HOUR_IN_SECONDS;
    $manager = WP_Session_Tokens::get_instance($user_id);
    $token = $manager->create($expiration);
    $payload = array(
        'auth_name' => AUTH_COOKIE,
        'auth' => wp_generate_auth_cookie($user_id, $expiration, 'auth', $token),
        'logged_name' => LOGGED_IN_COOKIE,
        'logged' => wp_generate_auth_cookie($user_id, $expiration, 'logged_in', $token),
    );
    file_put_contents($path, json_encode($payload));
    return $path;
}

function idx_test_clear_lead_cache()
{
    global $wpdb;
    $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '%idx_%cache%'");
}

function idx_test_render($wp_root, $cookie_file, $output_file, $request_uri, $php_self, $method, $post_body)
{
    $runner = sys_get_temp_dir() . '/idx-disclosure-render.php';
    $runner_code = <<<'PHP'
<?php
$cookie_file = $argv[1];
$output_file = $argv[2];
$wp_root = $argv[3];
$request_uri = $argv[4];
$php_self = $argv[5];
$method = $argv[6];
$post_body = $argv[7];

$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['SERVER_PORT'] = '80';
$_SERVER['REQUEST_METHOD'] = $method;
$_SERVER['REQUEST_URI'] = $request_uri;
$_SERVER['PHP_SELF'] = $php_self;
$_SERVER['SCRIPT_NAME'] = $php_self;
$_SERVER['QUERY_STRING'] = parse_url($request_uri, PHP_URL_QUERY) ?: '';
$_SERVER['HTTP_USER_AGENT'] = 'idx-disclosure-test';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_GET = array();
$_POST = array();
$_REQUEST = array();
$_COOKIE = array();
if ($_SERVER['QUERY_STRING'] !== '') {
    parse_str($_SERVER['QUERY_STRING'], $_GET);
}
if ($post_body !== '') {
    parse_str($post_body, $_POST);
}
$_REQUEST = array_merge($_GET, $_POST);
if ($cookie_file !== '' && is_file($cookie_file)) {
    $cookies = json_decode(file_get_contents($cookie_file), true);
    $_COOKIE[$cookies['auth_name']] = $cookies['auth'];
    $_COOKIE[$cookies['logged_name']] = $cookies['logged'];
}

register_shutdown_function(function () use ($output_file) {
    $body = '';
    while (ob_get_level() > 0) {
        $body = ob_get_clean() . $body;
    }
    $err = error_get_last();
    if ($err && in_array($err['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR), true)) {
        $body .= "\nFATAL: {$err['message']} in {$err['file']}:{$err['line']}\n";
    }
    file_put_contents($output_file, $body);
});
ob_start();
require $wp_root . $php_self;
PHP;
    file_put_contents($runner, $runner_code);
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($runner) . ' '
        . escapeshellarg($cookie_file) . ' '
        . escapeshellarg($output_file) . ' '
        . escapeshellarg($wp_root) . ' '
        . escapeshellarg($request_uri) . ' '
        . escapeshellarg($php_self) . ' '
        . escapeshellarg($method) . ' '
        . escapeshellarg($post_body);
    exec($cmd, $out, $code);
    $html = is_file($output_file) ? file_get_contents($output_file) : '';
    return array($code, $html);
}

$cookie_dir = $harness . '/cookies';
if (!is_dir($cookie_dir)) {
    mkdir($cookie_dir, 0777, true);
}
$output_dir = $harness . '/output';
if (!is_dir($output_dir)) {
    mkdir($output_dir, 0777, true);
}

$unprivileged = array('subscriber_user', 'contributor_user', 'author_user', 'editor_user');

foreach ($unprivileged as $login) {
    $user = get_user_by('login', $login);
    idx_test_clear_lead_cache();
    if (is_file($log_path)) {
        unlink($log_path);
    }
    $cookie = idx_test_auth_cookie_file($user->ID, $cookie_dir . '/' . $login . '.json');
    list($code, $html) = idx_test_render(
        $wp_root,
        $cookie,
        $output_dir . '/' . $login . '-dashboard.html',
        '/wp-admin/index.php',
        '/wp-admin/index.php',
        'GET',
        ''
    );
    if (strpos($html, 'FATAL:') !== false) {
        idx_test_fail("$login dashboard render fatal: " . trim(substr($html, strpos($html, 'FATAL:'))));
        continue;
    }
    if (!idx_test_contains_marker($html, 'authenticated-user:' . $login)) {
        idx_test_fail("$login did not reach wp_dashboard_setup as that user. The dashboard request never authenticated them.");
        continue;
    }
    idx_test_pass("$login reached the dashboard setup hook");

    $leaked = array();
    foreach ($shown_leads as $lead) {
        $name = $lead['firstName'] . ' ' . $lead['lastName'];
        if (idx_test_contains_marker($html, $lead['email']) || idx_test_contains_marker($html, $name)) {
            $leaked[] = $lead['email'];
        }
    }
    if ($leaked) {
        idx_test_fail("$login dashboard HTML includes lead identity (" . implode(', ', $leaked) . ") without manage_options");
    } else {
        idx_test_pass("$login dashboard HTML does not include the newest lead names or emails");
    }

    $lines = idx_test_lead_log($log_path);
    $matched = false;
    foreach ($lines as $line) {
        if ($line['user_login'] === $login && $line['path'] === '/leads/lead' && !empty($line['accesskey_matches_stored_option'])) {
            $matched = true;
        }
    }
    if ($leaked && !$matched) {
        idx_test_fail("$login saw lead identity but the lead request did not send the stored API key option");
    }
}

idx_test_clear_lead_cache();
if (is_file($log_path)) {
    unlink($log_path);
}
$admin = get_user_by('login', 'siteadmin');
$admin_cookie = idx_test_auth_cookie_file($admin->ID, $cookie_dir . '/siteadmin.json');
list($code, $admin_html) = idx_test_render(
    $wp_root,
    $admin_cookie,
    $output_dir . '/siteadmin-dashboard.html',
    '/wp-admin/index.php',
    '/wp-admin/index.php',
    'GET',
    ''
);
if (!idx_test_contains_marker($admin_html, 'authenticated-user:siteadmin')) {
    idx_test_fail('administrator did not reach wp_dashboard_setup');
} else {
    idx_test_pass('administrator reached the dashboard setup hook');
}
$admin_lines = idx_test_lead_log($log_path);
$admin_key_ok = false;
foreach ($admin_lines as $line) {
    if ($line['user_login'] === 'siteadmin' && $line['path'] === '/leads/lead' && !empty($line['accesskey_matches_stored_option'])) {
        $admin_key_ok = true;
    }
}
if (!$admin_key_ok) {
    idx_test_fail('administrator dashboard did not request /leads/lead with the stored API key option');
} else {
    idx_test_pass('administrator dashboard requested leads with the stored API key option');
}
$admin_saw_all = strpos($admin_html, 'FATAL:') === false;
foreach ($shown_leads as $lead) {
    $name = $lead['firstName'] . ' ' . $lead['lastName'];
    if (!idx_test_contains_marker($admin_html, $lead['email']) || !idx_test_contains_marker($admin_html, $name)) {
        $admin_saw_all = false;
        idx_test_fail('administrator dashboard is missing ' . $lead['email'] . ' — the widget must keep showing leads to manage_options');
    }
}
if (idx_test_contains_marker($admin_html, $hidden_by_slice['email'])) {
    idx_test_fail('administrator dashboard included the lead outside the five-newest slice, so this is not new_leads() output');
} elseif ($admin_saw_all) {
    idx_test_pass('administrator dashboard shows the five newest leads and not the older one');
}

$subscriber = get_user_by('login', 'subscriber_user');
$subscriber_cookie = idx_test_auth_cookie_file($subscriber->ID, $cookie_dir . '/subscriber_user.json');
list($code, $leads_page) = idx_test_render(
    $wp_root,
    $subscriber_cookie,
    $output_dir . '/subscriber-leads-page.html',
    '/wp-admin/admin.php?page=leads',
    '/wp-admin/admin.php',
    'GET',
    ''
);
if (idx_test_contains_marker($leads_page, 'nora.newest@example.test') || idx_test_contains_marker($leads_page, 'Nora Newest')) {
    idx_test_fail('subscriber leads admin page included lead identity; that screen is supposed to stay limited to manage_options');
} else {
    idx_test_pass('subscriber leads admin page does not include lead identity');
}

list($code, $admin_leads) = idx_test_render(
    $wp_root,
    $admin_cookie,
    $output_dir . '/admin-leads-page.html',
    '/wp-admin/admin.php?page=leads',
    '/wp-admin/admin.php',
    'GET',
    ''
);
if (!idx_test_contains_marker($admin_leads, 'nora.newest@example.test')) {
    idx_test_fail('administrator leads admin page did not include the lead email, so the fixture never reached the authorized screen');
} else {
    idx_test_pass('administrator leads admin page includes the lead email');
}

list($code, $anonymous) = idx_test_render(
    $wp_root,
    '',
    $output_dir . '/anonymous-dashboard.html',
    '/wp-admin/index.php',
    '/wp-admin/index.php',
    'GET',
    ''
);
if (idx_test_contains_marker($anonymous, 'nora.newest@example.test') || idx_test_contains_marker($anonymous, 'authenticated-user:')) {
    idx_test_fail('logged-out dashboard request rendered lead identity or the dashboard hook');
} else {
    idx_test_pass('logged-out request does not render the dashboard widget');
}

idx_test_clear_lead_cache();
list($code, $ajax) = idx_test_render(
    $wp_root,
    $subscriber_cookie,
    $output_dir . '/subscriber-ajax-leads.html',
    '/wp-admin/admin-ajax.php?action=idx_dashboard_leads',
    '/wp-admin/admin-ajax.php',
    'POST',
    'action=idx_dashboard_leads&timeframe=day'
);
if (idx_test_contains_marker($ajax, 'nora.newest@example.test') || idx_test_contains_marker($ajax, 'Nora Newest')) {
    idx_test_fail('subscriber idx_dashboard_leads response includes lead identity');
} else {
    idx_test_pass('subscriber idx_dashboard_leads response does not include lead names or emails');
}

if ($failures) {
    fwrite(STDERR, count($failures) . " assertion(s) failed.\n");
    exit(1);
}
fwrite(STDOUT, "All dashboard lead disclosure assertions passed.\n");
exit(0);

function idx_test_lead_log($log_path)
{
    if (!is_file($log_path)) {
        return array();
    }
    $lines = array();
    foreach (file($log_path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $decoded = json_decode($line, true);
        if (is_array($decoded)) {
            $lines[] = $decoded;
        }
    }
    return $lines;
}
