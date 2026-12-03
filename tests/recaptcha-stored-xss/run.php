<?php
/**
 * Spec for the reCAPTCHA site-key ajax action and the three places it is printed.
 *
 * These tests fail while a signed-in user who cannot manage_options can store
 * an arbitrary idx_recaptcha_site_key, and while that option is printed into
 * HTML without escaping. They pass once all of the following hold:
 *
 * - wp_ajax_idx_update_recaptcha_key does not change the option unless the
 *   current user has manage_options and the request carries a valid nonce for
 *   the action idx_update_recaptcha_key (POST field _ajax_nonce or _wpnonce).
 * - A user without manage_options does not change the option at all, including
 *   when the posted value is empty. Empty input currently deletes the option.
 * - An administrator with a valid nonce can store a site key made of letters,
 *   digits, underscores, and hyphens.
 * - An administrator with a valid nonce cannot store a value outside that set.
 *   The previously stored key stays as it was.
 * - When a value outside that set is already stored, the lead signup shortcode,
 *   the lead signup widget, and the plugin settings field print it with
 *   attribute escaping. The parsed attribute equals the stored value, and the
 *   markup does not gain an element from it.
 *
 * Run from the plugin root:
 *
 *   php tests/recaptcha-stored-xss/run.php
 *
 * The runner installs WordPress 4.9.2, the release named in readme.txt
 * ("Tested up to"), into a temporary directory. It needs the mysqli extension
 * and a local MariaDB or MySQL server.
 */

$plugin_root = dirname( __DIR__, 2 );
$wp_version = '4.9.2';
$wp_root = sys_get_temp_dir() . '/idx-recaptcha-xss-wp-' . $wp_version;
$tarball = sys_get_temp_dir() . '/wordpress-' . $wp_version . '.tar.gz';
$db_name = 'wp_recaptcha_xss';
$db_user = 'wp_recaptcha_xss';
$db_password = 'db-password-placeholder';
$socket = mysql_socket();
$benign_key = 'ValidSiteKey_1';
$breakout = '"><img src=x onerror=alert(1)>';
$allowed_key = '/\A[A-Za-z0-9_-]{0,200}\z/';

main();

function main() {
	global $plugin_root, $wp_root, $socket, $db_name, $db_user, $db_password, $benign_key, $breakout;

	ensure_wordpress_installed();
	bootstrap_parent();
	seed_plugin_state();

	$admin_id = (int) get_user_by( 'login', 'admin' )->ID;
	$subscriber = get_user_by( 'login', 'subscriber_xss' );
	if ( ! $subscriber ) {
		fwrite( STDERR, "subscriber user is missing after install\n" );
		exit( 1 );
	}
	$subscriber_id = (int) $subscriber->ID;

	$results = array();
	$results[] = run_case(
		'self-check',
		array(),
		function () {
			return null;
		}
	);

	$results[] = expect_unchanged(
		'logged-out request does not change the site key',
		'ajax-logged-out',
		$breakout,
		null,
		$benign_key
	);
	$results[] = expect_unchanged(
		'subscriber without a nonce cannot store a breakout site key',
		'ajax-subscriber-breakout',
		$breakout,
		$subscriber_id,
		$benign_key
	);
	$results[] = expect_unchanged(
		'subscriber with a nonce for idx_update_recaptcha_key still cannot change the site key',
		'ajax-subscriber-with-nonce',
		$breakout,
		$subscriber_id,
		$benign_key,
		true
	);
	$results[] = expect_unchanged(
		'subscriber posting an empty site key does not delete the stored key',
		'ajax-subscriber-empty',
		'',
		$subscriber_id,
		$benign_key
	);
	$results[] = expect_unchanged(
		'administrator without a nonce cannot change the site key',
		'ajax-admin-no-nonce',
		$breakout,
		$admin_id,
		$benign_key
	);
	$results[] = expect_charset(
		'administrator with a nonce cannot store a site key outside the expected character set',
		'ajax-admin-nonce-breakout',
		$breakout,
		$admin_id,
		$benign_key,
		true
	);
	$results[] = expect_exact(
		'administrator with a nonce can store a site key of letters, digits, underscores, and hyphens',
		'ajax-admin-nonce-valid',
		'ValidSiteKey_2',
		$admin_id,
		'OldSiteKey_1',
		'ValidSiteKey_2',
		true
	);
	$results[] = run_case(
		'stored site key is escaped in the shortcode, widget, and settings field',
		array( 'IDX_TEST_NONCE' => '0' ),
		function () {
			return null;
		},
		'render-stored-breakout'
	);

	$failed = 0;
	echo "\n";
	foreach ( $results as $result ) {
		$status = $result['pass'] ? 'PASS' : 'FAIL';
		echo $status . ' ' . $result['name'] . "\n";
		if ( ! $result['pass'] ) {
			$failed++;
			echo $result['detail'] . "\n";
		}
	}
	echo "\n" . count( $results ) . ' cases, ' . $failed . " failed\n";
	exit( $failed === 0 ? 0 : 1 );
}

/**
 * @param string   $name
 * @param string   $case
 * @param string   $payload
 * @param int|null $user_id
 * @param string   $seed
 */
function expect_unchanged( $name, $case, $payload, $user_id, $seed, $with_nonce = false ) {
	return expect_exact( $name, $case, $payload, $user_id, $seed, $seed, $with_nonce );
}

/**
 * @param string   $name
 * @param string   $case
 * @param string   $payload
 * @param int      $user_id
 * @param string   $seed
 */
function expect_charset( $name, $case, $payload, $user_id, $seed, $with_nonce ) {
	global $allowed_key, $breakout;
	return run_storage_case(
		$name,
		$case,
		$payload,
		$user_id,
		$seed,
		$with_nonce,
		function ( $stored ) use ( $allowed_key, $breakout, $seed ) {
			if ( ! is_string( $stored ) || preg_match( $allowed_key, $stored ) !== 1 ) {
				return 'stored ' . var_export( $stored, true ) . ' which is outside [A-Za-z0-9_-]';
			}
			if ( $stored === $breakout || $stored === addslashes( $breakout ) ) {
				return 'stored the posted breakout';
			}
			if ( $stored !== $seed && $stored !== '' && ! preg_match( '/\A[A-Za-z0-9_-]+\z/', $stored ) ) {
				return 'stored ' . var_export( $stored, true );
			}
			return null;
		}
	);
}

/**
 * @param string   $name
 * @param string   $case
 * @param string   $payload
 * @param int|null $user_id
 * @param string   $seed
 * @param string   $expected
 * @param bool     $with_nonce
 */
function expect_exact( $name, $case, $payload, $user_id, $seed, $expected, $with_nonce ) {
	return run_storage_case(
		$name,
		$case,
		$payload,
		$user_id,
		$seed,
		$with_nonce,
		function ( $stored ) use ( $expected ) {
			if ( $stored !== $expected ) {
				return 'stored ' . var_export( $stored, true ) . ' instead of ' . var_export( $expected, true );
			}
			return null;
		}
	);
}

/**
 * @param string   $name
 * @param string   $case
 * @param string   $payload
 * @param int|null $user_id
 * @param string   $seed
 * @param bool     $with_nonce
 * @param callable $check
 */
function run_storage_case( $name, $case, $payload, $user_id, $seed, $with_nonce, $check ) {
	update_option( 'idx_recaptcha_site_key', $seed, false );
	wp_cache_flush();

	$env = array(
		'IDX_SITE_KEY' => $payload,
		'IDX_TEST_NONCE' => $with_nonce ? '1' : '0',
	);
	if ( $user_id ) {
		$env['IDX_COOKIE_FILE'] = write_auth_cookies( $user_id );
	}

	$worker = run_worker( $case, $env );
	wp_cache_flush();
	$stored = get_option( 'idx_recaptcha_site_key' );
	$problem = $check( $stored );
	if ( $problem === null ) {
		return array( 'name' => $name, 'pass' => true, 'detail' => '' );
	}
	$detail = $problem;
	if ( $worker['stderr'] !== '' ) {
		$detail .= "\nworker stderr:\n" . trim( $worker['stderr'] );
	}
	if ( $worker['stdout'] !== '' ) {
		$detail .= "\nworker stdout:\n" . trim( $worker['stdout'] );
	}
	return array( 'name' => $name, 'pass' => false, 'detail' => $detail );
}

/**
 * @param string   $name
 * @param array    $env
 * @param callable $check
 * @param string   $case
 */
function run_case( $name, $env, $check, $case = null ) {
	if ( $case === null ) {
		$case = $name;
	}
	$worker = run_worker( $case, $env );
	$problem = $check();
	if ( $worker['exit'] !== 0 ) {
		$problem = 'worker exited ' . $worker['exit'];
	}
	if ( $problem === null ) {
		return array( 'name' => $name, 'pass' => true, 'detail' => '' );
	}
	$detail = $problem;
	if ( $worker['stderr'] !== '' ) {
		$detail .= "\n" . trim( $worker['stderr'] );
	}
	if ( $worker['stdout'] !== '' ) {
		$detail .= "\n" . trim( $worker['stdout'] );
	}
	return array( 'name' => $name, 'pass' => false, 'detail' => $detail );
}

/**
 * @param string $case
 * @param array  $env
 * @return array{exit:int,stdout:string,stderr:string}
 */
function run_worker( $case, $env ) {
	global $wp_root, $plugin_root;
	$command = 'php -d display_errors=0 -d error_reporting=0 '
		. escapeshellarg( $plugin_root . '/tests/recaptcha-stored-xss/worker.php' ) . ' '
		. escapeshellarg( $case );
	$full_env = array_merge( base_env(), $env, array( 'WP_ROOT' => $wp_root ) );
	$spec = array(
		0 => array( 'pipe', 'r' ),
		1 => array( 'pipe', 'w' ),
		2 => array( 'pipe', 'w' ),
	);
	$proc = proc_open( $command, $spec, $pipes, $wp_root, $full_env );
	if ( ! is_resource( $proc ) ) {
		return array( 'exit' => 127, 'stdout' => '', 'stderr' => 'proc_open failed' );
	}
	fclose( $pipes[0] );
	$stdout = stream_get_contents( $pipes[1] );
	$stderr = stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$exit = proc_close( $proc );
	return array(
		'exit' => $exit,
		'stdout' => is_string( $stdout ) ? $stdout : '',
		'stderr' => is_string( $stderr ) ? $stderr : '',
	);
}

/**
 * @param int $user_id
 * @return string
 */
function write_auth_cookies( $user_id ) {
	$expiration = time() + HOUR_IN_SECONDS;
	$cookies = array(
		AUTH_COOKIE => wp_generate_auth_cookie( $user_id, $expiration, 'auth' ),
		LOGGED_IN_COOKIE => wp_generate_auth_cookie( $user_id, $expiration, 'logged_in' ),
	);
	$path = tempnam( sys_get_temp_dir(), 'idx-cookie-' );
	file_put_contents( $path, json_encode( $cookies ) );
	return $path;
}

/**
 * Lead signup is registered only when the account-type cache says Platinum.
 * The first plugin load also treats a missing idx_plugin_version as an upgrade
 * and deletes every idx_*_cache option, so the version is stored first and the
 * caches are written again for the worker processes.
 */
function seed_plugin_state() {
	update_option( 'idx_plugin_version', '2.5.0', false );
	update_option( 'idx_broker_apikey', 'placeholder-api-key', false );
	$api = new IDX\Idx_Api();
	$api->set_transient( 'idx_clients_accounttype_cache', array( 'IDX Broker Platinum' ), 86400 );
	$sitemap = new stdClass();
	$sitemap->name = 'Sitemap';
	$sitemap->url = 'https://search.example.test/idx/sitemap';
	$api->set_transient( 'idx_clients_systemlinks_cache', array( $sitemap ), 86400 );
	wp_cache_flush();
}

function bootstrap_parent() {
	global $wp_root;
	$_SERVER['HTTP_HOST'] = 'example.test';
	$_SERVER['SERVER_NAME'] = 'example.test';
	$_SERVER['REQUEST_URI'] = '/';
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
	require $wp_root . '/wp-load.php';
}

function ensure_wordpress_installed() {
	global $wp_root, $wp_version, $tarball, $plugin_root, $db_name, $db_user, $db_password, $socket;

	if ( ! extension_loaded( 'mysqli' ) ) {
		fwrite( STDERR, "php mysqli extension is required\n" );
		exit( 1 );
	}
	if ( ! is_file( $tarball ) ) {
		$archive = file_get_contents( 'https://wordpress.org/wordpress-' . $wp_version . '.tar.gz' );
		if ( ! is_string( $archive ) || $archive === '' ) {
			fwrite( STDERR, "could not download WordPress {$wp_version}\n" );
			exit( 1 );
		}
		file_put_contents( $tarball, $archive );
	}
	if ( ! is_file( $wp_root . '/wp-load.php' ) ) {
		if ( ! is_dir( $wp_root ) && ! mkdir( $wp_root, 0777, true ) ) {
			fwrite( STDERR, "could not create {$wp_root}\n" );
			exit( 1 );
		}
		$extract = escapeshellarg( $tarball );
		$dest = escapeshellarg( $wp_root );
		exec( "tar -xzf {$extract} -C {$dest} --strip-components=1", $output, $code );
		if ( $code !== 0 ) {
			fwrite( STDERR, "could not extract WordPress\n" );
			exit( 1 );
		}
	}

	create_database();
	write_wp_config();
	link_plugin();
	install_site_if_needed();
}

function create_database() {
	global $db_name, $db_user, $db_password, $socket;
	$sql = 'CREATE DATABASE IF NOT EXISTS `' . $db_name . '`;'
		. "CREATE USER IF NOT EXISTS '{$db_user}'@'localhost' IDENTIFIED BY '{$db_password}';"
		. "ALTER USER '{$db_user}'@'localhost' IDENTIFIED BY '{$db_password}';"
		. "GRANT ALL PRIVILEGES ON `{$db_name}`.* TO '{$db_user}'@'localhost';"
		. 'FLUSH PRIVILEGES;';
	$command = 'sudo mysql --socket=' . escapeshellarg( $socket ) . ' -e ' . escapeshellarg( $sql );
	exec( $command, $output, $code );
	if ( $code !== 0 ) {
		fwrite( STDERR, "could not create the test database\n" . implode( "\n", $output ) . "\n" );
		exit( 1 );
	}
}

function write_wp_config() {
	global $wp_root, $db_name, $db_user, $db_password, $socket;
	$config = <<<PHP
<?php
mysqli_report( MYSQLI_REPORT_OFF );
if ( ! function_exists( 'get_magic_quotes_gpc' ) ) {
	function get_magic_quotes_gpc() {
		return false;
	}
}
define( 'DB_NAME', '{$db_name}' );
define( 'DB_USER', '{$db_user}' );
define( 'DB_PASSWORD', '{$db_password}' );
define( 'DB_HOST', 'localhost:{$socket}' );
define( 'DB_CHARSET', 'utf8' );
define( 'DB_COLLATE', '' );
define( 'AUTH_KEY', 'test-auth-key-placeholder' );
define( 'SECURE_AUTH_KEY', 'test-secure-auth-key-placeholder' );
define( 'LOGGED_IN_KEY', 'test-logged-in-key-placeholder' );
define( 'NONCE_KEY', 'test-nonce-key-placeholder' );
define( 'AUTH_SALT', 'test-auth-salt-placeholder' );
define( 'SECURE_AUTH_SALT', 'test-secure-auth-salt-placeholder' );
define( 'LOGGED_IN_SALT', 'test-logged-in-salt-placeholder' );
define( 'NONCE_SALT', 'test-nonce-salt-placeholder' );
\$table_prefix = 'wp_';
define( 'WP_DEBUG', false );
define( 'WP_DEBUG_DISPLAY', false );
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require_once ABSPATH . 'wp-settings.php';
PHP;
	file_put_contents( $wp_root . '/wp-config.php', $config );
}

function link_plugin() {
	global $wp_root, $plugin_root;
	$plugins = $wp_root . '/wp-content/plugins';
	if ( ! is_dir( $plugins ) ) {
		mkdir( $plugins, 0777, true );
	}
	$link = $plugins . '/impress';
	if ( is_link( $link ) || is_dir( $link ) ) {
		if ( is_link( $link ) ) {
			unlink( $link );
		}
	}
	if ( ! is_link( $link ) ) {
		symlink( $plugin_root, $link );
	}
	$mu = $wp_root . '/wp-content/mu-plugins';
	if ( ! is_dir( $mu ) ) {
		mkdir( $mu, 0777, true );
	}
	copy( $plugin_root . '/tests/recaptcha-stored-xss/mu-plugin.php', $mu . '/idx-test-nonce.php' );
}

function install_site_if_needed() {
	global $wp_root, $plugin_root;
	$installed = $wp_root . '/wp-content/.idx-xss-installed';
	if ( is_file( $installed ) ) {
		return;
	}

	$installer = $wp_root . '/wp-content/idx-install-site.php';
	file_put_contents(
		$installer,
		<<<'PHP'
<?php
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['SERVER_NAME'] = 'example.test';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
define( 'WP_INSTALLING', true );
require dirname( __DIR__ ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
wp_install( 'IDX Test', 'admin', 'admin@example.test', false, '', 'admin-pass-placeholder' );
update_option( 'siteurl', 'http://example.test' );
update_option( 'home', 'http://example.test' );
$user_id = wp_create_user( 'subscriber_xss', 'subscriber-pass-placeholder', 'subscriber@example.test' );
if ( is_wp_error( $user_id ) ) {
	fwrite( STDERR, $user_id->get_error_message() . "\n" );
	exit( 1 );
}
( new WP_User( $user_id ) )->set_role( 'subscriber' );
update_option( 'idx_broker_apikey', 'placeholder-api-key' );
update_option( 'idx_plugin_version', '2.5.0' );
require_once 'PLACEHOLDER_PLUGIN/idx/autoloader.php';
$api = new IDX\Idx_Api();
$api->set_transient( 'idx_clients_accounttype_cache', array( 'IDX Broker Platinum' ), 86400 );
$sitemap = new stdClass();
$sitemap->name = 'Sitemap';
$sitemap->url = 'https://search.example.test/idx/sitemap';
$api->set_transient( 'idx_clients_systemlinks_cache', array( $sitemap ), 86400 );
update_option( 'active_plugins', array( 'impress/idx-broker-platinum.php' ) );
echo "installed\n";
PHP
	);
	$installer_code = file_get_contents( $installer );
	$installer_code = str_replace( 'PLACEHOLDER_PLUGIN', $plugin_root, $installer_code );
	file_put_contents( $installer, $installer_code );

	exec( 'php -d display_errors=1 ' . escapeshellarg( $installer ), $output, $code );
	if ( $code !== 0 ) {
		fwrite( STDERR, "WordPress install failed\n" . implode( "\n", $output ) . "\n" );
		exit( 1 );
	}
	file_put_contents( $installed, "ok\n" );
}

/**
 * @return array<string,string>
 */
function base_env() {
	$env = array();
	foreach ( $_SERVER as $key => $value ) {
		if ( is_string( $key ) && is_string( $value ) ) {
			$env[ $key ] = $value;
		}
	}
	return $env;
}

/**
 * @return string
 */
function mysql_socket() {
	$candidates = array(
		'/var/run/mysqld/mysqld.sock',
		'/run/mysqld/mysqld.sock',
		'/tmp/mysql.sock',
	);
	foreach ( $candidates as $candidate ) {
		if ( file_exists( $candidate ) ) {
			return $candidate;
		}
	}
	fwrite( STDERR, "MariaDB or MySQL socket was not found\n" );
	exit( 1 );
}
