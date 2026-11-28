<?php
/**
 * Entry point of the DotCamp library client. Every plugin that ships the
 * library requires this file from its main plugin file:
 *
 *     require_once __DIR__ . '/vendor/dotcamp/library-client/load.php';
 *
 * A site can have several DotCamp plugins, each with its own copy of the
 * library, in different versions. Loading every copy would declare the same
 * classes twice (a fatal error), and loading the first one found would run
 * whatever copy happens to sit in the first plugin. So each copy only says
 * "I am version X, in folder Y" here, and on plugins_loaded the newest copy
 * is the one that is loaded, once. Freemius and Action Scheduler work the
 * same way.
 *
 * Not loaded through Composer's autoloader on purpose: Composer runs a
 * "files" entry only once per package name across ALL plugins, so a second
 * plugin's (maybe newer) copy would never get to register.
 *
 * Keep this file PHP 7.0 compatible: it runs on every site where any DotCamp
 * plugin is active.
 *
 * @package DotCamp\LibraryClient
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// This copy. Bump on every release (see docs/RELEASING.md).
$GLOBALS['dotcamp_library_client_copies']['1.1.0'] = __DIR__;

if ( ! function_exists( 'dotcamp_library_client_load' ) ) {
	/**
	 * Loads the newest registered copy, once.
	 *
	 * Whichever copy's load.php runs first defines this function, so an old
	 * copy's version of it may be the one that runs. Never change what it
	 * does: it only picks a folder and hands over to that copy's bootstrap.
	 */
	function dotcamp_library_client_load() {
		if ( defined( 'DOTCAMP_LIBRARY_CLIENT_VERSION' ) || empty( $GLOBALS['dotcamp_library_client_copies'] ) ) {
			return;
		}

		$copies = $GLOBALS['dotcamp_library_client_copies'];
		uksort( $copies, 'version_compare' );
		end( $copies );

		define( 'DOTCAMP_LIBRARY_CLIENT_VERSION', (string) key( $copies ) );
		define( 'DOTCAMP_LIBRARY_CLIENT_DIR', current( $copies ) );

		require DOTCAMP_LIBRARY_CLIENT_DIR . '/src/bootstrap.php';
	}

	// Every plugin's main file has run by then, so every copy is registered.
	add_action( 'plugins_loaded', 'dotcamp_library_client_load', 1 );
}

// A plugin that requires this file late (after plugins_loaded) still gets a
// library: load now. Copies registered after this point are ignored.
if ( did_action( 'plugins_loaded' ) ) {
	dotcamp_library_client_load();
}
