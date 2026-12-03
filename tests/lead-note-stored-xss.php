<?php
/**
 * Stored XSS in the lead editor when a public form imports a note.
 *
 * Run from the plugin root:
 *   php tests/lead-note-stored-xss.php
 *
 * These assertions describe the safe behavior. They fail while the lead
 * editor decodes HTML entities and prints the result without escaping.
 *
 * The IDX Broker GET /leads/note/:leadID response is not in this repository.
 * Its published contract says note text is HTML-escaped:
 * https://middleware.idxbroker.com/docs/api/api-reference/get-leads-lead-notes/
 * (read 2026-12-03). The stub below applies htmlspecialchars with
 * ENT_COMPAT | ENT_HTML401, which is the escape that produces the
 * &lt; &gt; &quot; sequences this plugin decodes. The request body is the
 * application/x-www-form-urlencoded string this plugin built with
 * http_build_query; parse_str is PHP's decoder for that encoding.
 */

define( 'ABSPATH', sys_get_temp_dir() . '/idx-lead-note-xss-wp/' );
if ( ! is_dir( ABSPATH . 'wp-admin/includes' ) ) {
	mkdir( ABSPATH . 'wp-admin/includes', 0777, true );
}
if ( ! file_exists( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
	file_put_contents( ABSPATH . 'wp-admin/includes/plugin.php', "<?php\n" );
}

$failures = array();

function fail( $message ) {
	global $failures;
	$failures[] = $message;
	fwrite( STDERR, "FAIL {$message}\n" );
}

function pass( $name ) {
	fwrite( STDOUT, "PASS {$name}\n" );
}

/*
 * WordPress 4.9.2 input steps that run before Contact Form 7 hands the
 * submission to this plugin. Copied from the sources read for this test:
 * wp-includes/functions.php add_magic_quotes (called by wp_magic_quotes in
 * wp-includes/load.php), wp-includes/formatting.php wp_check_invalid_utf8,
 * wp-includes/kses.php wp_kses_no_null. Contact Form 7 5.0.4
 * WPCF7_Submission::sanitize_posted_data calls the latter two and does not
 * strip tags (includes/submission.php).
 */
function add_magic_quotes( $array ) {
	foreach ( (array) $array as $k => $v ) {
		if ( is_array( $v ) ) {
			$array[ $k ] = add_magic_quotes( $v );
		} else {
			$array[ $k ] = addslashes( $v );
		}
	}
	return $array;
}

function wp_check_invalid_utf8( $string, $strip = false ) {
	$string = (string) $string;
	if ( 0 === strlen( $string ) ) {
		return '';
	}
	static $is_utf8 = null;
	if ( ! isset( $is_utf8 ) ) {
		$is_utf8 = in_array( get_option( 'blog_charset' ), array( 'utf8', 'utf-8', 'UTF8', 'UTF-8' ), true );
	}
	if ( ! $is_utf8 ) {
		return $string;
	}
	static $utf8_pcre = null;
	if ( ! isset( $utf8_pcre ) ) {
		$utf8_pcre = @preg_match( '/^./u', 'a' );
	}
	if ( ! $utf8_pcre ) {
		return $string;
	}
	if ( 1 === @preg_match( '/^./us', $string ) ) {
		return $string;
	}
	if ( $strip && function_exists( 'iconv' ) ) {
		return iconv( 'utf-8', 'utf-8', $string );
	}
	return '';
}

function wp_kses_no_null( $string, $options = null ) {
	if ( ! isset( $options['slash_zero'] ) ) {
		$options = array( 'slash_zero' => 'remove' );
	}
	$string = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $string );
	if ( 'remove' == $options['slash_zero'] ) {
		$string = preg_replace( '/\\\\+0+/', '', $string );
	}
	return $string;
}

function cf7_sanitize_posted_data( $value ) {
	if ( is_array( $value ) ) {
		$value = array_map( 'cf7_sanitize_posted_data', $value );
	} elseif ( is_string( $value ) ) {
		$value = wp_check_invalid_utf8( $value );
		$value = wp_kses_no_null( $value );
	}
	return $value;
}

function __( $text ) {
	return $text;
}

function is_multisite() {
	return false;
}

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

class Idx_Broker_Plugin {
	const IDX_WP_PLUGIN_VERSION = '2.5.0';
}

class WP_Error {
	public function __construct( $code = '', $message = '' ) {
	}
}

function add_action() {
}

function add_filter() {
	return null;
}

function add_thickbox() {
}

function is_user_logged_in() {
	return true;
}

function current_user_can() {
	return true;
}

function wp_create_nonce() {
	return 'test-nonce';
}

function admin_url( $path = '' ) {
	return 'https://example.test/wp-admin/' . $path;
}

function plugin_dir_path( $file ) {
	return dirname( $file ) . '/';
}

function plugin_dir_url( $file ) {
	return 'https://example.test/plugin/';
}

function get_option( $name, $default = false ) {
	if ( array_key_exists( $name, $GLOBALS['wp_options'] ) ) {
		return $GLOBALS['wp_options'][ $name ];
	}
	return $default;
}

function update_option() {
	return true;
}

function delete_option() {
	return true;
}

function get_transient( $name ) {
	if ( array_key_exists( $name, $GLOBALS['wp_transients'] ) ) {
		return $GLOBALS['wp_transients'][ $name ];
	}
	return false;
}

function set_transient( $name, $value ) {
	$GLOBALS['wp_transients'][ $name ] = $value;
	return true;
}

function selected( $selected, $current = true, $echo = true ) {
	$result = ( (string) $selected === (string) $current ) ? ' selected="selected"' : '';
	if ( $echo ) {
		echo $result;
	}
	return $result;
}

function checked( $checked, $current = true, $echo = true ) {
	$result = ( (string) $checked === (string) $current ) ? ' checked="checked"' : '';
	if ( $echo ) {
		echo $result;
	}
	return $result;
}

/**
 * HTML-escape a note the way GET /leads/note/:leadID documents
 * ("Note text is HTML-escaped in the response").
 */
function idx_api_html_escape_note( $note ) {
	return htmlspecialchars( $note, ENT_COMPAT | ENT_HTML401, 'UTF-8' );
}

function wp_remote_request( $url, $args = array() ) {
	$method = isset( $args['method'] ) ? $args['method'] : 'GET';
	$body   = isset( $args['body'] ) ? $args['body'] : null;
	$GLOBALS['http_calls'][] = array(
		'url'    => $url,
		'method' => $method,
		'body'   => $body,
	);

	if ( 'PUT' === $method && false !== strpos( $url, '/leads/note/' ) ) {
		$parsed = array();
		parse_str( (string) $body, $parsed );
		$GLOBALS['stored_notes'][] = isset( $parsed['note'] ) ? $parsed['note'] : '';
		return array(
			'body'     => '{"newID":9}',
			'response' => array( 'code' => 200 ),
		);
	}

	if ( 'PUT' === $method && false !== strpos( $url, '/leads/lead' ) ) {
		if ( ! empty( $GLOBALS['lead_exists'] ) ) {
			return array(
				'body'     => '"Lead already exists."',
				'response' => array( 'code' => 200 ),
			);
		}
		return array(
			'body'     => '{"newID":42}',
			'response' => array( 'code' => 200 ),
		);
	}

	if ( 'GET' === $method && preg_match( '#/leads/lead$#', $url ) ) {
		return array(
			'body'     => json_encode( $GLOBALS['existing_leads'] ),
			'response' => array( 'code' => 200 ),
		);
	}

	return array(
		'body'     => '[]',
		'response' => array( 'code' => 200 ),
	);
}

function wp_remote_get( $url, $args = array() ) {
	if ( false !== strpos( $url, '/leads/note/' ) ) {
		$notes = array();
		foreach ( $GLOBALS['stored_notes'] as $index => $note ) {
			$notes[] = array(
				'id'      => (string) ( $index + 1 ),
				'note'    => idx_api_html_escape_note( $note ),
				'created' => '2018-01-01 12:00:00',
			);
		}
		$body = json_encode( $notes );
	} elseif ( false !== strpos( $url, '/leads/lead/' ) ) {
		$body = json_encode( $GLOBALS['lead_record'] );
	} elseif ( false !== strpos( $url, '/clients/agents' ) ) {
		$body = json_encode( array( 'agent' => array() ) );
	} else {
		$body = '[]';
	}

	return array(
		'body'     => $body,
		'response' => array( 'code' => 200 ),
	);
}

class WPCF7 {
}

class WPCF7_Submission {
	public static $posted_data = array();

	public static function get_instance() {
		return new self();
	}

	public function get_posted_data() {
		return self::$posted_data;
	}
}

class Fake_Contact_Form {
	public $id = 7;
}

class RGFormsModel {
	public static $form = array();

	public static function get_form_meta( $form_id ) {
		return self::$form;
	}
}

class GFCommon {
	public static function get_label( $field, $input_id = '' ) {
		return $field['label'];
	}
}

function rgar( $array, $name ) {
	if ( isset( $array[ $name ] ) ) {
		return $array[ $name ];
	}
	return '';
}

class NF_Abstracts_Action {
	protected $_settings = array();

	public function __construct() {
	}
}

$root = dirname( __DIR__ );
require $root . '/vendor/autoload.php';
require $root . '/idx/initiate-plugin.php';
require $root . '/idx/idx-api.php';
require $root . '/idx/views/lead-management.php';
require $root . '/idx/leads/class-contact-form-7.php';
require $root . '/idx/leads/class-gravity-forms.php';

define( 'VISITOR_EMAIL', 'visitor@example.test' );

$GLOBALS['wp_options'] = array(
	'idx_broker_apikey' => 'test-access-key',
	'blog_charset'      => 'UTF-8',
	'gmt_offset'        => 0,
	'idx_lead_form_7'   => array(
		'enable_lead' => 1,
		'firstName'   => 'your-name',
		'lastName'    => 'your-last',
		'email'       => 'your-email',
		'category'    => '',
	),
	'idx_lead_form_8'   => array(
		'enable_lead' => 1,
		'category'    => '',
		'agent_id'    => '',
	),
);
$GLOBALS['wp_transients']   = array();
$GLOBALS['stored_notes']    = array();
$GLOBALS['http_calls']      = array();
$GLOBALS['lead_exists']     = false;
$GLOBALS['existing_leads']  = array(
	array(
		'id'    => 42,
		'email' => VISITOR_EMAIL,
	),
);
$GLOBALS['lead_record']     = array(
	'firstName'      => 'Ada',
	'lastName'       => 'Lovelace',
	'phone'          => '',
	'email'          => VISITOR_EMAIL,
	'email2'         => '',
	'address'        => '',
	'city'           => '',
	'stateProvince'  => '',
	'zipCode'        => '',
	'country'        => '',
	'emailFormat'    => 'html',
	'agentOwner'     => '0',
	'actualCategory' => '',
	'disabled'       => 'n',
	'canLogin'       => 'n',
	'receiveUpdates' => 'n',
);

function reset_capture() {
	$GLOBALS['stored_notes']  = array();
	$GLOBALS['http_calls']    = array();
	$GLOBALS['wp_transients'] = array();
	$GLOBALS['lead_exists']   = false;
}

function render_lead_editor() {
	$_GET['leadID'] = '42';
	$manager        = new IDX\Views\Lead_Management();
	ob_start();
	$manager->idx_leads_edit();
	return ob_get_clean();
}

function executable_markup( $html ) {
	$previous = libxml_use_internal_errors( true );
	$dom      = new DOMDocument();
	$dom->loadHTML( '<?xml encoding="utf-8">' . $html );
	libxml_clear_errors();
	libxml_use_internal_errors( $previous );

	$found = array();
	foreach ( $dom->getElementsByTagName( '*' ) as $element ) {
		if ( 'script' === strtolower( $element->tagName ) ) {
			$found[] = 'script';
		}
		if ( $element->hasAttributes() ) {
			foreach ( $element->attributes as $attribute ) {
				if ( 0 === stripos( $attribute->name, 'on' ) ) {
					$found[] = strtolower( $element->tagName ) . ' ' . $attribute->name;
				}
			}
		}
	}
	return $found;
}

function assert_note_is_text( $name, $html ) {
	$executable = executable_markup( $html );
	if ( false === strpos( $html, 'NOTEMARKER' ) ) {
		fail( "{$name}: lead editor did not render the imported note" );
		return;
	}
	if ( $executable ) {
		fail( "{$name}: lead editor rendered executable markup (" . implode( ', ', $executable ) . ')' );
		return;
	}
	pass( $name );
}

function cf7_submit( $message, $lead_exists = false ) {
	reset_capture();
	$GLOBALS['lead_exists'] = $lead_exists;
	$posted = array(
		'your-name'  => 'Ada',
		'your-last'  => 'Lovelace',
		'your-email' => VISITOR_EMAIL,
		'message'    => $message,
		'_wpcf7'     => '7',
	);
	$posted = cf7_sanitize_posted_data( add_magic_quotes( $posted ) );
	WPCF7_Submission::$posted_data = $posted;
	$integration = new IDX_Leads_CF7();
	$integration->idx_put_lead( new Fake_Contact_Form() );
	return render_lead_editor();
}

function gf_submit( $message, $lead_exists = false ) {
	reset_capture();
	$GLOBALS['lead_exists'] = $lead_exists;
	RGFormsModel::$form = array(
		'fields' => array(
			array( 'id' => '1', 'label' => 'Name (First)' ),
			array( 'id' => '2', 'label' => 'Name (Last)' ),
			array( 'id' => '3', 'label' => 'Email' ),
			array( 'id' => '4', 'label' => 'Message' ),
		),
	);
	$entry = array(
		'1' => 'Ada',
		'2' => 'Lovelace',
		'3' => VISITOR_EMAIL,
		'4' => $message,
	);
	IDX_Leads_GF::idx_put_lead( $entry, array( 'id' => 8 ) );
	return render_lead_editor();
}

require $root . '/idx/leads/class-ninja-forms.php';

function nf_submit( $message, $lead_exists = false ) {
	reset_capture();
	$GLOBALS['lead_exists'] = $lead_exists;
	$action = new NF_Lead_Action();
	$action->process(
		array( 'category' => '' ),
		3,
		array(
			'fields' => array(
				array( 'type' => 'firstname', 'label' => 'First', 'value' => 'Ada' ),
				array( 'type' => 'lastname', 'label' => 'Last', 'value' => 'Lovelace' ),
				array( 'type' => 'email', 'label' => 'Email', 'value' => VISITOR_EMAIL ),
				array( 'type' => 'textarea', 'label' => 'Message', 'value' => $message ),
			),
		)
	);
	return render_lead_editor();
}

$script_payload = 'NOTEMARKER<script>alert(1)</script>';
$image_payload  = 'NOTEMARKER<img src="x" onerror="alert(1)">';

$html = cf7_submit( 'Hello plain note NOTEMARKER' );
assert_note_is_text( 'contact_form_7_plain_note_is_text', $html );

$html = cf7_submit( $script_payload );
assert_note_is_text( 'contact_form_7_new_lead_script_is_text', $html );

$html = cf7_submit( $image_payload );
assert_note_is_text( 'contact_form_7_new_lead_event_handler_is_text', $html );

$html = cf7_submit( $script_payload, true );
assert_note_is_text( 'contact_form_7_existing_lead_script_is_text', $html );

$html = cf7_submit( 'NOTEMARKER&lt;script&gt;alert(1)&lt;/script&gt;' );
assert_note_is_text( 'contact_form_7_preescaped_script_is_text', $html );

$html = nf_submit( $script_payload );
assert_note_is_text( 'ninja_forms_new_lead_script_is_text', $html );

$html = nf_submit( $image_payload );
assert_note_is_text( 'ninja_forms_new_lead_event_handler_is_text', $html );

$html = nf_submit( $script_payload, true );
assert_note_is_text( 'ninja_forms_existing_lead_script_is_text', $html );

$html = gf_submit( $script_payload );
assert_note_is_text( 'gravity_forms_new_lead_script_is_text', $html );

$html = gf_submit( $image_payload );
assert_note_is_text( 'gravity_forms_new_lead_event_handler_is_text', $html );

$html = gf_submit( $script_payload, true );
assert_note_is_text( 'gravity_forms_existing_lead_script_is_text', $html );

$html = gf_submit( 'NOTEMARKER&lt;script&gt;alert(1)&lt;/script&gt;' );
assert_note_is_text( 'gravity_forms_preescaped_script_is_text', $html );

if ( $failures ) {
	fwrite( STDERR, count( $failures ) . " assertion(s) failed\n" );
	exit( 1 );
}

fwrite( STDOUT, "all assertions passed\n" );
exit( 0 );
