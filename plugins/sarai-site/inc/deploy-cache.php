<?php
/**
 * Clears the page and minified CSS caches after a deploy.
 *
 * A visitor who loads a page while a deploy is copying files makes Breeze cache
 * the old assets, and nothing expires them when the new files land. The deploy
 * workflows call this endpoint once they finish.
 *
 * The endpoint is public because it only acts when the installed code differs
 * from the code seen at the last purge. Repeat calls do nothing.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fingerprint of the installed theme and active plugins.
 *
 * @return string
 */
function sarai_site_code_fingerprint() {
	$files = array( get_stylesheet_directory() . '/style.css' );
	foreach ( (array) get_option( 'active_plugins', array() ) as $plugin ) {
		$files[] = WP_PLUGIN_DIR . '/' . $plugin;
	}
	sort( $files );

	$parts = array();
	foreach ( $files as $file ) {
		$parts[] = $file . ':' . ( file_exists( $file ) ? filemtime( $file ) . ':' . md5_file( $file ) : 'missing' );
	}

	return md5( implode( '|', $parts ) );
}

/**
 * Purges Breeze when the installed code changed since the last purge.
 *
 * @return WP_REST_Response
 */
function sarai_site_purge_after_deploy() {
	$fingerprint = sarai_site_code_fingerprint();
	$purged      = false;

	if ( get_option( 'sarai_site_code_fingerprint' ) !== $fingerprint ) {
		// Recorded first so simultaneous calls don't each purge.
		update_option( 'sarai_site_code_fingerprint', $fingerprint, false );
		do_action( 'breeze_clear_all_cache' );
		$purged = true;
	}

	$response = new WP_REST_Response( array( 'purged' => $purged ) );
	$response->header( 'Cache-Control', 'no-store' );

	return $response;
}

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'sarai-site/v1',
			'/deployed',
			array(
				'methods'             => 'POST',
				'callback'            => 'sarai_site_purge_after_deploy',
				'permission_callback' => '__return_true',
			)
		);
	}
);
