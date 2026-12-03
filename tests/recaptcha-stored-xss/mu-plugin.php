<?php
/**
 * Test-only helper copied into the temporary WordPress mu-plugins directory.
 *
 * admin-ajax.php dispatches the ajax action immediately after admin_init
 * (wp-admin/admin-ajax.php). A nonce has to be attached at admin_init, after
 * the request user is authenticated and before that dispatch, so the nonce is
 * created for the same session the request cookie belongs to.
 *
 * The plugin settings script posts idx_update_recaptcha_key with no nonce.
 * Tests that set IDX_TEST_NONCE=1 attach one the signed-in user could generate
 * for the action idx_update_recaptcha_key. Tests that leave the variable unset
 * send the request the way the settings script does.
 */

add_action(
	'admin_init',
	function () {
		if ( getenv( 'IDX_TEST_NONCE' ) !== '1' ) {
			return;
		}
		$nonce = wp_create_nonce( 'idx_update_recaptcha_key' );
		$_POST['_ajax_nonce'] = $nonce;
		$_REQUEST['_ajax_nonce'] = $nonce;
	},
	1
);
