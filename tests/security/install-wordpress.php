<?php
/**
 * One-shot installer for the disposable WordPress 4.9.2 tree.
 * Loaded with WP_INSTALLING so wp_not_installed() does not redirect and exit.
 */

error_reporting( E_ERROR | E_PARSE );
ini_set( 'display_errors', '1' );

$wp_root = getenv( 'IDX_WP_ROOT' );
if ( ! $wp_root ) {
    fwrite( STDERR, "IDX_WP_ROOT is missing\n" );
    exit( 2 );
}

define( 'WP_INSTALLING', true );
require $wp_root . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

if ( ! is_blog_installed() ) {
    wp_install( 'IDX Test', 'admin', 'admin@example.com', true, '', 'placeholder-admin-password' );
}

$plugin = 'idx-broker-platinum/idx-broker-platinum.php';
if ( ! is_plugin_active( $plugin ) ) {
    $activated = activate_plugin( $plugin );
    if ( is_wp_error( $activated ) ) {
        fwrite( STDERR, $activated->get_error_message() . "\n" );
        exit( 2 );
    }
}

echo "installed\n";
