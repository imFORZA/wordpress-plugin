<?php
/**
 * Disposable must-use plugin for the security suite.
 *
 * WordPress 4.9.2 WP_Http::request applies pre_http_request and returns that
 * value immediately when it is not false (wp-includes/class-http.php). These
 * tests return a WP_Error from that filter so plugin code still builds the
 * outbound request, including the accesskey header, and nothing is sent.
 */

add_filter(
    'pre_http_request',
    function ( $pre, $args, $url ) {
        $record = array(
            'url'       => $url,
            'method'    => isset( $args['method'] ) ? $args['method'] : '',
            'accesskey' => '',
        );
        if ( isset( $args['headers']['accesskey'] ) ) {
            $record['accesskey'] = $args['headers']['accesskey'];
        }
        $log = getenv( 'IDX_HTTP_LOG' );
        if ( ! $log ) {
            $log = '/tmp/idx-outbound-http.log';
        }
        file_put_contents( $log, wp_json_encode( $record ) . "\n", FILE_APPEND );
        return new WP_Error( 'idx_test_http_blocked', 'outbound HTTP is blocked in tests' );
    },
    10,
    3
);
