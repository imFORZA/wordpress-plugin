<?php
/**
 * Subprocess entry. Sets the same superglobals a browser POST to
 * /wp-admin/admin-ajax.php would, then loads WordPress's admin-ajax.php
 * (the product entry point). admin-ajax.php ends in wp_die(), which exits.
 */

error_reporting( E_ERROR | E_PARSE );
ini_set( 'display_errors', '1' );

$spec_path = getenv( 'IDX_AJAX_SPEC' );
if ( ! $spec_path || ! is_readable( $spec_path ) ) {
    fwrite( STDERR, "IDX_AJAX_SPEC is missing\n" );
    exit( 2 );
}

$spec = json_decode( file_get_contents( $spec_path ), true );
if ( ! is_array( $spec ) ) {
    fwrite( STDERR, "IDX_AJAX_SPEC is not JSON\n" );
    exit( 2 );
}

$wp_root = getenv( 'IDX_WP_ROOT' );
if ( ! $wp_root ) {
    fwrite( STDERR, "IDX_WP_ROOT is missing\n" );
    exit( 2 );
}

$_SERVER['HTTP_HOST']      = 'localhost';
$_SERVER['SERVER_NAME']    = 'localhost';
$_SERVER['SERVER_PORT']    = '80';
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI']    = '/wp-admin/admin-ajax.php';
$_SERVER['SCRIPT_NAME']    = '/wp-admin/admin-ajax.php';
$_SERVER['PHP_SELF']       = '/wp-admin/admin-ajax.php';
$_SERVER['HTTPS']          = '';
$_SERVER['REMOTE_ADDR']    = '127.0.0.1';

$_GET     = array();
$_POST    = isset( $spec['post'] ) ? $spec['post'] : array();
$_REQUEST = $_POST;
$_COOKIE  = isset( $spec['cookies'] ) ? $spec['cookies'] : array();

require $wp_root . '/wp-admin/admin-ajax.php';
