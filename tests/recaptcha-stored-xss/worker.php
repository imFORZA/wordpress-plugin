<?php
/**
 * One case of the reCAPTCHA stored-XSS spec, run in its own process so
 * idx_update_recaptcha_key()'s die() cannot abort the runner.
 *
 * Ajax cases enter through wp-admin/admin-ajax.php. Render cases load
 * WordPress and call the shortcode, widget, and settings callbacks.
 */

$case = isset( $argv[1] ) ? $argv[1] : '';
$wp_root = getenv( 'WP_ROOT' );
if ( ! is_string( $wp_root ) || $wp_root === '' ) {
	fwrite( STDERR, "WP_ROOT is not set\n" );
	exit( 2 );
}

$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['SERVER_NAME'] = 'example.test';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

if ( strpos( $case, 'ajax-' ) === 0 ) {
	run_ajax_case( $case, $wp_root );
}

if ( $case === 'render-stored-breakout' ) {
	run_render_case( $wp_root );
}

if ( $case === 'self-check' ) {
	run_self_check( $wp_root );
}

fwrite( STDERR, "Unknown case {$case}\n" );
exit( 2 );

/**
 * @param string $case
 * @param string $wp_root
 */
function run_ajax_case( $case, $wp_root ) {
	$payload = getenv( 'IDX_SITE_KEY' );
	if ( ! is_string( $payload ) ) {
		$payload = '';
	}

	$_SERVER['REQUEST_URI'] = '/wp-admin/admin-ajax.php';
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_GET = array();
	$_POST = array(
		'action' => 'idx_update_recaptcha_key',
		'idx_recaptcha_site_key' => $payload,
	);
	$_REQUEST = array();
	$_COOKIE = array();

	$cookie_file = getenv( 'IDX_COOKIE_FILE' );
	if ( is_string( $cookie_file ) && $cookie_file !== '' && is_file( $cookie_file ) ) {
		$cookies = json_decode( file_get_contents( $cookie_file ), true );
		if ( is_array( $cookies ) ) {
			foreach ( $cookies as $name => $value ) {
				$_COOKIE[ $name ] = $value;
			}
		}
	}

	require $wp_root . '/wp-admin/admin-ajax.php';
	exit( 0 );
}

/**
 * @param string $wp_root
 */
function run_self_check( $wp_root ) {
	$_SERVER['REQUEST_URI'] = '/';
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_GET = array();
	$_POST = array();
	$_REQUEST = array();
	$_COOKIE = array();
	require $wp_root . '/wp-load.php';

	$api = new IDX\Idx_Api();
	$platinum = $api->platinum_account_type();
	$shortcode = shortcode_exists( 'impress_lead_signup' );
	global $wp_widget_factory;
	$widget_registered = isset( $wp_widget_factory->widgets['IDX\Widgets\Impress_Lead_Signup_Widget'] )
		|| isset( $wp_widget_factory->widgets['\IDX\Widgets\Impress_Lead_Signup_Widget'] );

	$failures = array();
	if ( $platinum !== true ) {
		$failures[] = 'platinum_account_type() did not read the seeded account-type cache';
	}
	if ( ! $shortcode ) {
		$failures[] = 'impress_lead_signup shortcode is not registered';
	}
	if ( ! $widget_registered ) {
		$names = implode( ',', array_keys( $wp_widget_factory->widgets ) );
		$failures[] = 'lead signup widget is not registered; factory has: ' . $names;
	}
	if ( $failures ) {
		fwrite( STDERR, implode( "\n", $failures ) . "\n" );
		exit( 1 );
	}
	echo "self-check ok\n";
	exit( 0 );
}

/**
 * @param string $wp_root
 */
function run_render_case( $wp_root ) {
	$_SERVER['REQUEST_URI'] = '/';
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_GET = array();
	$_POST = array();
	$_REQUEST = array();
	$_COOKIE = array();
	require $wp_root . '/wp-load.php';

	$stored = '"><img src=x onerror=alert(1)>';
	update_option( 'idx_recaptcha_site_key', $stored, false );
	delete_option( 'plugin_wp_listings_settings' );

	$admin = get_user_by( 'login', 'admin' );
	if ( ! $admin ) {
		fwrite( STDERR, "admin user is missing\n" );
		exit( 1 );
	}
	wp_set_current_user( $admin->ID );

	$failures = array();

	$shortcode_html = do_shortcode( '[impress_lead_signup]' );
	$failures = array_merge( $failures, attribute_failures( $shortcode_html, 'recaptcha', 'data-sitekey', $stored, 'lead signup shortcode' ) );

	global $wp_widget_factory;
	$widget = null;
	foreach ( $wp_widget_factory->widgets as $candidate ) {
		if ( $candidate instanceof IDX\Widgets\Impress_Lead_Signup_Widget ) {
			$widget = $candidate;
			break;
		}
	}
	if ( ! $widget ) {
		$failures[] = 'lead signup widget is not registered, so its markup was not rendered';
	} else {
		ob_start();
		$widget->widget(
			array(
				'before_widget' => '<div class="widget">',
				'after_widget' => '</div>',
				'before_title' => '<h2>',
				'after_title' => '</h2>',
			),
			array()
		);
		$widget_html = ob_get_clean();
		$failures = array_merge( $failures, attribute_failures( $widget_html, 'recaptcha', 'data-sitekey', $stored, 'lead signup widget' ) );
	}

	$settings = ( new ReflectionClass( 'IDX\\Initiate_Plugin' ) )->newInstanceWithoutConstructor();
	ob_start();
	$settings->idx_broker_platinum_admin_page();
	$admin_html = ob_get_clean();
	$failures = array_merge( $failures, attribute_failures( $admin_html, 'idx_recaptcha_site_key', 'value', $stored, 'plugin settings input' ) );

	if ( $failures ) {
		fwrite( STDERR, implode( "\n", $failures ) . "\n" );
		exit( 1 );
	}
	echo "render ok\n";
	exit( 0 );
}

/**
 * The stored site key has to survive as the attribute value, and it must not
 * become an element or an event handler. esc_attr() does this; writing the
 * option into the attribute with sprintf or echo does not.
 *
 * @param string $html
 * @param string $id
 * @param string $attribute
 * @param string $expected
 * @param string $label
 * @return string[]
 */
function attribute_failures( $html, $id, $attribute, $expected, $label ) {
	$failures = array();
	$previous = libxml_use_internal_errors( true );
	$dom = new DOMDocument();
	$loaded = $dom->loadHTML( '<?xml encoding="utf-8"?><html><body>' . $html . '</body></html>' );
	libxml_clear_errors();
	libxml_use_internal_errors( $previous );

	if ( ! $loaded ) {
		return array( $label . ' did not parse as HTML' );
	}

	$node = $dom->getElementById( $id );
	if ( ! $node ) {
		$failures[] = $label . ' has no element with id ' . $id;
	} else {
		$actual = $node->getAttribute( $attribute );
		if ( $actual !== $expected ) {
			$failures[] = $label . ' attribute ' . $attribute . ' is ' . var_export( $actual, true ) . ' instead of the stored site key';
		}
	}

	foreach ( $dom->getElementsByTagName( 'img' ) as $img ) {
		if ( $img->hasAttribute( 'onerror' ) || $img->getAttribute( 'src' ) === 'x' ) {
			$failures[] = $label . ' contains an injected img element';
			break;
		}
	}
	foreach ( $dom->getElementsByTagName( 'script' ) as $script ) {
		$failures[] = $label . ' contains an injected script element';
		break;
	}

	if ( $failures ) {
		$snippet = preg_replace( '/\s+/', ' ', $html );
		if ( strlen( $snippet ) > 500 ) {
			$snippet = substr( $snippet, 0, 500 );
		}
		$failures[] = $label . ' markup: ' . $snippet;
	}
	return $failures;
}
