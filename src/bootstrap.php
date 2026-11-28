<?php
/**
 * Runs for the newest copy only (see load.php), once per request.
 *
 * Classes are autoloaded from THIS copy's src/ folder. The plugins' own
 * Composer autoloaders do not know the DotCamp\LibraryClient namespace, so
 * no class can come from an older copy by accident.
 *
 * @package DotCamp\LibraryClient
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

spl_autoload_register(
	function ( $class ) {
		$prefix = 'DotCamp\\LibraryClient\\';

		if ( strpos( $class, $prefix ) !== 0 ) {
			return;
		}

		// DotCamp\LibraryClient\Rest\Controller => src/Rest/Controller.php
		$file = __DIR__ . '/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';

		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

DotCamp\LibraryClient\Library::instance()->boot();
