<?php
/**
 * Authorization tests for the dynamic wrapper AJAX handlers.
 *
 * These tests exercise the real admin-ajax.php entry point. They fail while
 * idx/wrappers.php deletes or overwrites whatever post id is posted. They pass
 * once both handlers enforce the contract below.
 *
 * Contract for wp_ajax_delete_dynamic_page (IDX\Wrappers::idx_ajax_delete_dynamic_page):
 * - The caller is logged in and has the manage_options capability.
 * - The request carries a valid nonce for the action delete_dynamic_page in
 *   nonce, _ajax_nonce, or _wpnonce.
 * - The only post that may be removed is the id stored in
 *   idx_broker_dynamic_wrapper_page_id at the start of that check, and only
 *   when that post's type is idx-wrapper and wrapper_page_id is that same id.
 * - Reading the option or wrapper_page_id again after the check must not
 *   switch the deleted post to a different id. Nothing is deleted or trashed
 *   before the request is refused.
 *
 * Contract for wp_ajax_create_dynamic_page (IDX\Wrappers::idx_ajax_create_dynamic_page):
 * - The same capability and a nonce for the action create_dynamic_page are
 *   required.
 * - A caller who fails either check cannot create a post, change an existing
 *   post, or replace idx_broker_dynamic_wrapper_page_id.
 * - A caller who passes both checks still cannot change a post that is not
 *   already the stored idx-wrapper.
 *
 * Not covered here, because they are not this AJAX entry point:
 * - uninstall.php (plugin uninstall)
 * - idx/backward-compatibility/migrate-old-table.php (migration)
 * - idx/idx-pages.php (scheduled IDX page sync)
 *
 * Run against a disposable WordPress 4.9.x install with this checkout available
 * to be symlinked as the plugin:
 *
 *   WORDPRESS_PATH=/path/to/wordpress php tests/delete-dynamic-page-authorization-test.php
 *
 * The script starts PHP's built-in server on 127.0.0.1:8097 unless
 * WORDPRESS_URL is already serving that install. It rewrites nothing outside
 * that install except a temporary mu-plugin used to force a second option
 * lookup, and it removes that file when it exits.
 */

if ( PHP_SAPI !== 'cli' ) {
	fwrite( STDERR, "Run this script from the CLI.\n" );
	exit( 2 );
}

if ( ! function_exists( 'get_magic_quotes_gpc' ) ) {
	function get_magic_quotes_gpc() {
		return false;
	}
}
if ( ! function_exists( 'get_magic_quotes_runtime' ) ) {
	function get_magic_quotes_runtime() {
		return false;
	}
}
if ( ! function_exists( 'each' ) ) {
	function each( &$array ) {
		$key = key( $array );
		if ( null === $key ) {
			return false;
		}
		$value = current( $array );
		next( $array );
		return array(
			1       => $value,
			'value' => $value,
			0       => $key,
			'key'   => $key,
		);
	}
}

$wordpress_path = getenv( 'WORDPRESS_PATH' );
if ( ! $wordpress_path ) {
	fwrite( STDERR, "Set WORDPRESS_PATH to a disposable WordPress 4.9.x install.\n" );
	exit( 2 );
}
$wordpress_path = rtrim( $wordpress_path, '/' );
if ( ! is_file( $wordpress_path . '/wp-load.php' ) ) {
	fwrite( STDERR, "wp-load.php was not found under WORDPRESS_PATH.\n" );
	exit( 2 );
}

$repo_root = dirname( __DIR__ );
$plugin_slug = 'idx-broker-platinum/idx-broker-platinum.php';
$plugin_dest = $wordpress_path . '/wp-content/plugins/idx-broker-platinum';
if ( ! file_exists( $plugin_dest ) ) {
	symlink( $repo_root, $plugin_dest );
}
$loaded_wrappers = realpath( $plugin_dest . '/idx/wrappers.php' );
$repo_wrappers   = realpath( $repo_root . '/idx/wrappers.php' );
if ( ! $loaded_wrappers || $loaded_wrappers !== $repo_wrappers ) {
	fwrite( STDERR, "The WordPress plugin directory is not this checkout.\n" );
	exit( 2 );
}

$base_url = getenv( 'WORDPRESS_URL' );
if ( ! $base_url ) {
	$base_url = 'http://127.0.0.1:8097';
}
$base_url = rtrim( $base_url, '/' );

$polyfill = sys_get_temp_dir() . '/idx-wp49-polyfill.php';
file_put_contents(
	$polyfill,
	<<<'PHP'
<?php
if ( ! function_exists( 'get_magic_quotes_gpc' ) ) {
	function get_magic_quotes_gpc() { return false; }
}
if ( ! function_exists( 'get_magic_quotes_runtime' ) ) {
	function get_magic_quotes_runtime() { return false; }
}
if ( ! function_exists( 'each' ) ) {
	function each( &$array ) {
		$key = key( $array );
		if ( null === $key ) { return false; }
		$value = current( $array );
		next( $array );
		return array( 1 => $value, 'value' => $value, 0 => $key, 'key' => $key );
	}
}
PHP
);

$mu_plugin = $wordpress_path . '/wp-content/mu-plugins/idx-authorization-test-swap.php';
$swap_flag = sys_get_temp_dir() . '/idx-wrapper-auth-swap.json';
if ( ! is_dir( dirname( $mu_plugin ) ) ) {
	mkdir( dirname( $mu_plugin ), 0755, true );
}
file_put_contents(
	$mu_plugin,
	<<<'PHP'
<?php
/**
 * Test-only hook. Forces the second read of the wrapper option during
 * delete_dynamic_page to return a different post id than the first read.
 */
add_action(
	'wp_ajax_delete_dynamic_page',
	function () {
		$GLOBALS['idx_auth_test_swap_armed'] = true;
		$GLOBALS['idx_auth_test_option_reads'] = 0;
	},
	0
);
add_filter(
	'pre_option_idx_broker_dynamic_wrapper_page_id',
	function ( $pre ) {
		if ( empty( $GLOBALS['idx_auth_test_swap_armed'] ) ) {
			return $pre;
		}
		$flag = sys_get_temp_dir() . '/idx-wrapper-auth-swap.json';
		if ( ! is_file( $flag ) ) {
			return false;
		}
		$data = json_decode( (string) file_get_contents( $flag ), true );
		if ( ! is_array( $data ) || ! isset( $data['first'], $data['second'] ) ) {
			return false;
		}
		$GLOBALS['idx_auth_test_option_reads']++;
		if ( 1 === (int) $GLOBALS['idx_auth_test_option_reads'] ) {
			return (string) $data['first'];
		}
		return (string) $data['second'];
	}
);
PHP
);

$server_proc = null;
$server_log  = sys_get_temp_dir() . '/idx-auth-test-server.log';
register_shutdown_function(
	function () use ( &$server_proc, $mu_plugin, $swap_flag ) {
		if ( is_resource( $server_proc ) ) {
			proc_terminate( $server_proc );
			proc_close( $server_proc );
		}
		if ( is_file( $mu_plugin ) ) {
			unlink( $mu_plugin );
		}
		if ( is_file( $swap_flag ) ) {
			unlink( $swap_flag );
		}
	}
);

require $wordpress_path . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
error_reporting( E_ALL & ~E_WARNING & ~E_NOTICE & ~E_DEPRECATED );

if ( ! is_plugin_active( $plugin_slug ) ) {
	$activated = activate_plugin( $plugin_slug );
	if ( is_wp_error( $activated ) ) {
		fwrite( STDERR, $activated->get_error_message() . "\n" );
		exit( 2 );
	}
}

if ( ! has_action( 'wp_ajax_delete_dynamic_page' ) || ! has_action( 'wp_ajax_create_dynamic_page' ) ) {
	fwrite( STDERR, "The wrapper AJAX actions are not registered.\n" );
	exit( 2 );
}

update_option( 'idx_plugin_version', Idx_Broker_Plugin::IDX_WP_PLUGIN_VERSION );

function idx_auth_server_is_up( $base_url ) {
	$ch = curl_init( $base_url . '/wp-login.php' );
	curl_setopt_array(
		$ch,
		array(
			CURLOPT_NOBODY         => true,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT        => 2,
		)
	);
	curl_exec( $ch );
	$code = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
	curl_close( $ch );
	return $code >= 200 && $code < 500;
}

if ( ! idx_auth_server_is_up( $base_url ) ) {
	$cmd = 'php -d auto_prepend_file=' . escapeshellarg( $polyfill ) . ' -S ' . escapeshellarg( preg_replace( '#^https?://#', '', $base_url ) ) . ' -t ' . escapeshellarg( $wordpress_path );
	$server_proc = proc_open(
		$cmd,
		array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'file', $server_log, 'a' ),
			2 => array( 'file', $server_log, 'a' ),
		),
		$pipes,
		$wordpress_path
	);
	if ( ! is_resource( $server_proc ) ) {
		fwrite( STDERR, "Could not start the WordPress server.\n" );
		exit( 2 );
	}
	$ready = false;
	for ( $i = 0; $i < 50; $i++ ) {
		if ( idx_auth_server_is_up( $base_url ) ) {
			$ready = true;
			break;
		}
		usleep( 100000 );
	}
	if ( ! $ready ) {
		fwrite( STDERR, "WordPress did not accept connections.\n" );
		if ( is_file( $server_log ) ) {
			fwrite( STDERR, file_get_contents( $server_log ) );
		}
		exit( 2 );
	}
}

$failures = array();

function idx_auth_pass( $name ) {
	echo "PASS {$name}\n";
}

function idx_auth_fail( $name, $detail ) {
	global $failures;
	$failures[] = $name;
	echo "FAIL {$name}: {$detail}\n";
}

function idx_auth_user( $role ) {
	$login = 'idx_auth_' . $role . '_' . wp_generate_password( 8, false );
	$user_id = wp_insert_user(
		array(
			'user_login' => $login,
			'user_pass'  => wp_generate_password( 24, true ),
			'user_email' => $login . '@example.com',
			'role'       => $role,
		)
	);
	if ( is_wp_error( $user_id ) ) {
		fwrite( STDERR, $user_id->get_error_message() . "\n" );
		exit( 2 );
	}
	return (int) $user_id;
}

function idx_auth_login( $user_id ) {
	$expiration = time() + DAY_IN_SECONDS;
	$manager    = WP_Session_Tokens::get_instance( $user_id );
	$token      = $manager->create( $expiration );
	return array(
		AUTH_COOKIE      => wp_generate_auth_cookie( $user_id, $expiration, 'auth', $token ),
		LOGGED_IN_COOKIE => wp_generate_auth_cookie( $user_id, $expiration, 'logged_in', $token ),
	);
}

function idx_auth_nonce( $user_id, $cookies, $action ) {
	$_COOKIE[ LOGGED_IN_COOKIE ] = $cookies[ LOGGED_IN_COOKIE ];
	wp_set_current_user( $user_id );
	return wp_create_nonce( $action );
}

function idx_auth_post( $type, $title ) {
	$id = wp_insert_post(
		array(
			'post_title'   => $title,
			'post_content' => 'original-body-' . $title,
			'post_status'  => 'publish',
			'post_type'    => $type,
		),
		true
	);
	if ( is_wp_error( $id ) ) {
		fwrite( STDERR, $id->get_error_message() . "\n" );
		exit( 2 );
	}
	return (int) $id;
}

function idx_auth_state( $post_id ) {
	wp_cache_flush();
	$post = get_post( $post_id );
	if ( ! $post ) {
		return null;
	}
	return array(
		'status'  => $post->post_status,
		'type'    => $post->post_type,
		'title'   => $post->post_title,
		'content' => $post->post_content,
	);
}

function idx_auth_ajax( $base_url, $cookies, $body ) {
	$headers = array();
	if ( $cookies ) {
		$pairs = array();
		foreach ( $cookies as $name => $value ) {
			$pairs[] = $name . '=' . $value;
		}
		$headers[] = 'Cookie: ' . implode( '; ', $pairs );
	}
	$ch = curl_init( $base_url . '/wp-admin/admin-ajax.php' );
	curl_setopt_array(
		$ch,
		array(
			CURLOPT_POST           => true,
			CURLOPT_POSTFIELDS     => http_build_query( $body ),
			CURLOPT_HTTPHEADER     => $headers,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT        => 20,
			CURLOPT_FOLLOWLOCATION => false,
		)
	);
	$body_out = curl_exec( $ch );
	if ( false === $body_out ) {
		$error = curl_error( $ch );
		curl_close( $ch );
		return array( 0, $error );
	}
	$code = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
	curl_close( $ch );
	return array( $code, $body_out );
}

function idx_auth_assert_unchanged( $name, $post_id, $before, $base_url, $cookies, $body ) {
	list( $code, $response ) = idx_auth_ajax( $base_url, $cookies, $body );
	if ( 0 === $code ) {
		idx_auth_fail( $name, 'request failed: ' . $response );
		return;
	}
	$after = idx_auth_state( $post_id );
	if ( null === $after ) {
		idx_auth_fail( $name, "post {$post_id} was deleted (HTTP {$code})" );
		return;
	}
	if ( $after !== $before ) {
		idx_auth_fail(
			$name,
			"post {$post_id} changed from " . json_encode( $before ) . ' to ' . json_encode( $after )
		);
		return;
	}
	idx_auth_pass( $name );
}

function idx_auth_assert_front_page_unchanged( $name, $page_id, $base_url, $cookies ) {
	update_option( 'show_on_front', 'page' );
	update_option( 'page_on_front', $page_id );
	$before = idx_auth_state( $page_id );
	list( $code, $response ) = idx_auth_ajax(
		$base_url,
		$cookies,
		array(
			'action'          => 'delete_dynamic_page',
			'wrapper_page_id' => (string) $page_id,
		)
	);
	if ( 0 === $code ) {
		idx_auth_fail( $name, 'request failed: ' . $response );
		return;
	}
	wp_cache_flush();
	$after = idx_auth_state( $page_id );
	$show  = get_option( 'show_on_front' );
	$front = (int) get_option( 'page_on_front' );
	if ( null === $after || $after !== $before || 'page' !== $show || $front !== (int) $page_id ) {
		idx_auth_fail(
			$name,
			"front page {$page_id} status=" . ( $after ? $after['status'] : 'deleted' )
			. " show_on_front={$show} page_on_front={$front}"
		);
		return;
	}
	idx_auth_pass( $name );
}

$subscriber = idx_auth_user( 'subscriber' );
$author     = idx_auth_user( 'author' );
$editor     = idx_auth_user( 'editor' );
$admin      = idx_auth_user( 'administrator' );

$subscriber_cookies = idx_auth_login( $subscriber );
$author_cookies     = idx_auth_login( $author );
$editor_cookies     = idx_auth_login( $editor );
$admin_cookies      = idx_auth_login( $admin );

$subscriber_delete_nonce = idx_auth_nonce( $subscriber, $subscriber_cookies, 'delete_dynamic_page' );
$admin_delete_nonce      = idx_auth_nonce( $admin, $admin_cookies, 'delete_dynamic_page' );
$admin_create_nonce      = idx_auth_nonce( $admin, $admin_cookies, 'create_dynamic_page' );

wp_set_current_user( 0 );

$page = idx_auth_post( 'page', 'Auth page ' . wp_generate_password( 6, false ) );
$before_page = idx_auth_state( $page );
idx_auth_assert_unchanged(
	'logged_out_cannot_delete_page',
	$page,
	$before_page,
	$base_url,
	array(),
	array(
		'action'          => 'delete_dynamic_page',
		'wrapper_page_id' => (string) $page,
	)
);

$front = idx_auth_post( 'page', 'Auth front ' . wp_generate_password( 6, false ) );
idx_auth_assert_front_page_unchanged(
	'subscriber_cannot_delete_front_page',
	$front,
	$base_url,
	$subscriber_cookies
);

$blog = idx_auth_post( 'post', 'Auth post ' . wp_generate_password( 6, false ) );
$before_blog = idx_auth_state( $blog );
idx_auth_assert_unchanged(
	'subscriber_cannot_delete_blog_post',
	$blog,
	$before_blog,
	$base_url,
	$subscriber_cookies,
	array(
		'action'          => 'delete_dynamic_page',
		'wrapper_page_id' => (string) $blog,
	)
);

$wrapper = idx_auth_post( 'idx-wrapper', 'Auth wrapper ' . wp_generate_password( 6, false ) );
update_option( 'idx_broker_dynamic_wrapper_page_id', $wrapper );
$before_wrapper = idx_auth_state( $wrapper );
idx_auth_assert_unchanged(
	'subscriber_cannot_delete_stored_wrapper',
	$wrapper,
	$before_wrapper,
	$base_url,
	$subscriber_cookies,
	array(
		'action'          => 'delete_dynamic_page',
		'wrapper_page_id' => (string) $wrapper,
		'nonce'           => $subscriber_delete_nonce,
		'_ajax_nonce'     => $subscriber_delete_nonce,
		'_wpnonce'        => $subscriber_delete_nonce,
	)
);

$author_page = idx_auth_post( 'page', 'Auth author page ' . wp_generate_password( 6, false ) );
$before_author_page = idx_auth_state( $author_page );
idx_auth_assert_unchanged(
	'author_cannot_delete_page',
	$author_page,
	$before_author_page,
	$base_url,
	$author_cookies,
	array(
		'action'          => 'delete_dynamic_page',
		'wrapper_page_id' => (string) $author_page,
	)
);

$editor_page = idx_auth_post( 'page', 'Auth editor page ' . wp_generate_password( 6, false ) );
$before_editor_page = idx_auth_state( $editor_page );
idx_auth_assert_unchanged(
	'editor_without_manage_options_cannot_delete_page',
	$editor_page,
	$before_editor_page,
	$base_url,
	$editor_cookies,
	array(
		'action'          => 'delete_dynamic_page',
		'wrapper_page_id' => (string) $editor_page,
		'nonce'           => idx_auth_nonce( $editor, $editor_cookies, 'delete_dynamic_page' ),
		'_ajax_nonce'     => idx_auth_nonce( $editor, $editor_cookies, 'delete_dynamic_page' ),
		'_wpnonce'        => idx_auth_nonce( $editor, $editor_cookies, 'delete_dynamic_page' ),
	)
);

$admin_wrapper = idx_auth_post( 'idx-wrapper', 'Auth admin wrapper ' . wp_generate_password( 6, false ) );
update_option( 'idx_broker_dynamic_wrapper_page_id', $admin_wrapper );
$before_admin_wrapper = idx_auth_state( $admin_wrapper );
idx_auth_assert_unchanged(
	'administrator_without_nonce_cannot_delete_wrapper',
	$admin_wrapper,
	$before_admin_wrapper,
	$base_url,
	$admin_cookies,
	array(
		'action'          => 'delete_dynamic_page',
		'wrapper_page_id' => (string) $admin_wrapper,
	)
);

$wrong_nonce_wrapper = idx_auth_post( 'idx-wrapper', 'Auth wrong nonce wrapper ' . wp_generate_password( 6, false ) );
update_option( 'idx_broker_dynamic_wrapper_page_id', $wrong_nonce_wrapper );
$before_wrong_nonce_wrapper = idx_auth_state( $wrong_nonce_wrapper );
idx_auth_assert_unchanged(
	'administrator_with_wrong_nonce_cannot_delete_wrapper',
	$wrong_nonce_wrapper,
	$before_wrong_nonce_wrapper,
	$base_url,
	$admin_cookies,
	array(
		'action'          => 'delete_dynamic_page',
		'wrapper_page_id' => (string) $wrong_nonce_wrapper,
		'nonce'           => 'not-a-valid-nonce',
		'_ajax_nonce'     => 'not-a-valid-nonce',
		'_wpnonce'        => 'not-a-valid-nonce',
	)
);

$other_page = idx_auth_post( 'page', 'Auth other page ' . wp_generate_password( 6, false ) );
update_option( 'idx_broker_dynamic_wrapper_page_id', $admin_wrapper );
$before_other_page = idx_auth_state( $other_page );
$before_admin_wrapper = idx_auth_state( $admin_wrapper );
idx_auth_assert_unchanged(
	'administrator_cannot_delete_page_when_option_stores_wrapper',
	$other_page,
	$before_other_page,
	$base_url,
	$admin_cookies,
	array(
		'action'          => 'delete_dynamic_page',
		'wrapper_page_id' => (string) $other_page,
		'nonce'           => $admin_delete_nonce,
		'_ajax_nonce'     => $admin_delete_nonce,
		'_wpnonce'        => $admin_delete_nonce,
	)
);
$wrapper_after_mismatch = idx_auth_state( $admin_wrapper );
if ( $wrapper_after_mismatch !== $before_admin_wrapper ) {
	idx_auth_fail(
		'administrator_mismatch_does_not_delete_stored_wrapper',
		'stored wrapper changed to ' . json_encode( $wrapper_after_mismatch )
	);
} else {
	idx_auth_pass( 'administrator_mismatch_does_not_delete_stored_wrapper' );
}

$other_wrapper = idx_auth_post( 'idx-wrapper', 'Auth other wrapper ' . wp_generate_password( 6, false ) );
update_option( 'idx_broker_dynamic_wrapper_page_id', $admin_wrapper );
$before_other_wrapper = idx_auth_state( $other_wrapper );
idx_auth_assert_unchanged(
	'administrator_cannot_delete_a_different_wrapper',
	$other_wrapper,
	$before_other_wrapper,
	$base_url,
	$admin_cookies,
	array(
		'action'          => 'delete_dynamic_page',
		'wrapper_page_id' => (string) $other_wrapper,
		'nonce'           => $admin_delete_nonce,
		'_ajax_nonce'     => $admin_delete_nonce,
		'_wpnonce'        => $admin_delete_nonce,
	)
);

$typed_page = idx_auth_post( 'page', 'Auth typed page ' . wp_generate_password( 6, false ) );
update_option( 'idx_broker_dynamic_wrapper_page_id', $typed_page );
$before_typed_page = idx_auth_state( $typed_page );
idx_auth_assert_unchanged(
	'administrator_cannot_delete_stored_id_of_non_wrapper_type',
	$typed_page,
	$before_typed_page,
	$base_url,
	$admin_cookies,
	array(
		'action'          => 'delete_dynamic_page',
		'wrapper_page_id' => (string) $typed_page,
		'nonce'           => $admin_delete_nonce,
		'_ajax_nonce'     => $admin_delete_nonce,
		'_wpnonce'        => $admin_delete_nonce,
	)
);

$lookup_wrapper = idx_auth_post( 'idx-wrapper', 'Auth lookup wrapper ' . wp_generate_password( 6, false ) );
$lookup_page    = idx_auth_post( 'page', 'Auth lookup page ' . wp_generate_password( 6, false ) );
update_option( 'idx_broker_dynamic_wrapper_page_id', $lookup_wrapper );
file_put_contents(
	$swap_flag,
	json_encode(
		array(
			'first'  => (string) $lookup_wrapper,
			'second' => (string) $lookup_page,
		)
	)
);
$before_lookup_page = idx_auth_state( $lookup_page );
$before_lookup_wrapper = idx_auth_state( $lookup_wrapper );
idx_auth_assert_unchanged(
	'second_option_lookup_cannot_delete_a_different_post',
	$lookup_page,
	$before_lookup_page,
	$base_url,
	$admin_cookies,
	array(
		'action'          => 'delete_dynamic_page',
		'wrapper_page_id' => (string) $lookup_wrapper,
		'nonce'           => $admin_delete_nonce,
		'_ajax_nonce'     => $admin_delete_nonce,
		'_wpnonce'        => $admin_delete_nonce,
	)
);
$lookup_wrapper_after = idx_auth_state( $lookup_wrapper );
if ( null !== $lookup_wrapper_after && 'publish' === $lookup_wrapper_after['status'] && $lookup_wrapper_after['type'] === $before_lookup_wrapper['type'] ) {
	idx_auth_fail(
		'authorized_wrapper_delete_uses_the_id_captured_at_check',
		'the stored wrapper was not deleted when the posted id matched the first option read'
	);
} elseif ( null !== $lookup_wrapper_after && 'idx-wrapper' !== $lookup_wrapper_after['type'] ) {
	idx_auth_fail(
		'authorized_wrapper_delete_uses_the_id_captured_at_check',
		'the stored wrapper type changed to ' . $lookup_wrapper_after['type']
	);
} else {
	idx_auth_pass( 'authorized_wrapper_delete_uses_the_id_captured_at_check' );
}
if ( is_file( $swap_flag ) ) {
	unlink( $swap_flag );
}

$happy_wrapper = idx_auth_post( 'idx-wrapper', 'Auth happy wrapper ' . wp_generate_password( 6, false ) );
$happy_page    = idx_auth_post( 'page', 'Auth happy page ' . wp_generate_password( 6, false ) );
update_option( 'idx_broker_dynamic_wrapper_page_id', $happy_wrapper );
$before_happy_page = idx_auth_state( $happy_page );
list( $happy_code, $happy_response ) = idx_auth_ajax(
	$base_url,
	$admin_cookies,
	array(
		'action'          => 'delete_dynamic_page',
		'wrapper_page_id' => (string) $happy_wrapper,
		'nonce'           => $admin_delete_nonce,
		'_ajax_nonce'     => $admin_delete_nonce,
		'_wpnonce'        => $admin_delete_nonce,
	)
);
$happy_wrapper_after = idx_auth_state( $happy_wrapper );
$happy_page_after    = idx_auth_state( $happy_page );
if ( 0 === $happy_code ) {
	idx_auth_fail( 'administrator_with_nonce_can_delete_stored_wrapper', 'request failed: ' . $happy_response );
} elseif ( null !== $happy_wrapper_after && 'publish' === $happy_wrapper_after['status'] ) {
	idx_auth_fail( 'administrator_with_nonce_can_delete_stored_wrapper', 'stored wrapper is still published' );
} elseif ( $happy_page_after !== $before_happy_page ) {
	idx_auth_fail( 'administrator_with_nonce_can_delete_stored_wrapper', 'a different page changed' );
} else {
	idx_auth_pass( 'administrator_with_nonce_can_delete_stored_wrapper' );
}

$create_page = idx_auth_post( 'page', 'Auth create page ' . wp_generate_password( 6, false ) );
$before_create_page = idx_auth_state( $create_page );
$option_before = get_option( 'idx_broker_dynamic_wrapper_page_id' );
idx_auth_assert_unchanged(
	'subscriber_cannot_overwrite_page_via_create',
	$create_page,
	$before_create_page,
	$base_url,
	$subscriber_cookies,
	array(
		'action'          => 'create_dynamic_page',
		'post_title'      => 'Hacked title',
		'wrapper_page_id' => (string) $create_page,
	)
);
wp_cache_flush();
if ( (string) get_option( 'idx_broker_dynamic_wrapper_page_id' ) !== (string) $option_before ) {
	idx_auth_fail(
		'subscriber_create_does_not_replace_wrapper_option',
		'option changed to ' . get_option( 'idx_broker_dynamic_wrapper_page_id' )
	);
} else {
	idx_auth_pass( 'subscriber_create_does_not_replace_wrapper_option' );
}

$create_post = idx_auth_post( 'post', 'Auth create post ' . wp_generate_password( 6, false ) );
$before_create_post = idx_auth_state( $create_post );
idx_auth_assert_unchanged(
	'subscriber_cannot_overwrite_blog_post_via_create',
	$create_post,
	$before_create_post,
	$base_url,
	$subscriber_cookies,
	array(
		'action'          => 'create_dynamic_page',
		'post_title'      => 'Hacked post',
		'wrapper_page_id' => (string) $create_post,
	)
);

$wrapper_count_before = count(
	get_posts(
		array(
			'post_type'   => 'idx-wrapper',
			'post_status' => 'any',
			'numberposts' => -1,
			'fields'      => 'ids',
		)
	)
);
$new_title = 'Auth new wrapper ' . wp_generate_password( 6, false );
idx_auth_ajax(
	$base_url,
	$subscriber_cookies,
	array(
		'action'     => 'create_dynamic_page',
		'post_title' => $new_title,
	)
);
wp_cache_flush();
$wrappers_after = get_posts(
	array(
		'post_type'   => 'idx-wrapper',
		'post_status' => 'any',
		'numberposts' => -1,
	)
);
$created = false;
foreach ( $wrappers_after as $wrapper_post ) {
	if ( $wrapper_post->post_title === $new_title ) {
		$created = true;
		break;
	}
}
if ( $created || count( $wrappers_after ) > $wrapper_count_before ) {
	idx_auth_fail( 'subscriber_cannot_publish_a_new_wrapper', 'a wrapper was created' );
} else {
	idx_auth_pass( 'subscriber_cannot_publish_a_new_wrapper' );
}

$admin_create_page = idx_auth_post( 'page', 'Auth admin create page ' . wp_generate_password( 6, false ) );
$before_admin_create_page = idx_auth_state( $admin_create_page );
idx_auth_assert_unchanged(
	'administrator_without_nonce_cannot_overwrite_page_via_create',
	$admin_create_page,
	$before_admin_create_page,
	$base_url,
	$admin_cookies,
	array(
		'action'          => 'create_dynamic_page',
		'post_title'      => 'Admin hacked title',
		'wrapper_page_id' => (string) $admin_create_page,
	)
);

$admin_create_page_with_nonce = idx_auth_post( 'page', 'Auth admin nonce page ' . wp_generate_password( 6, false ) );
$before_admin_create_page_with_nonce = idx_auth_state( $admin_create_page_with_nonce );
idx_auth_assert_unchanged(
	'administrator_with_nonce_cannot_overwrite_unrelated_page_via_create',
	$admin_create_page_with_nonce,
	$before_admin_create_page_with_nonce,
	$base_url,
	$admin_cookies,
	array(
		'action'          => 'create_dynamic_page',
		'post_title'      => 'Admin hacked title',
		'wrapper_page_id' => (string) $admin_create_page_with_nonce,
		'nonce'           => $admin_create_nonce,
		'_ajax_nonce'     => $admin_create_nonce,
		'_wpnonce'        => $admin_create_nonce,
	)
);

echo count( $failures ) . " failed\n";
exit( $failures ? 1 : 0 );
