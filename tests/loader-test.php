<?php
/**
 * Tests load.php: with several copies of the library on one site, only the
 * newest one is loaded, once. No WordPress needed: the few WordPress
 * functions involved are stubbed below.
 *
 * Run: php tests/loader-test.php
 *
 * Each scenario runs in its own PHP process, because the library defines
 * constants and classes that cannot be undone inside one process.
 */

if ( isset( $argv[1] ) && 'scenario' === $argv[1] ) {
	run_scenario( $argv[2], array_slice( $argv, 3 ) );
	exit;
}

$scenarios = array(
	// Name => [ versions in the order plugins load them, expected winner ].
	'newest wins whatever the load order'       => array( array( '0.2.0', '0.3.0', '0.1.0' ), '0.3.0' ),
	'versions compare as numbers, not text'     => array( array( '0.9.0', '0.10.0' ), '0.10.0' ),
	'one copy'                                  => array( array( '1.0.0' ), '1.0.0' ),
	'late require after plugins_loaded'         => array( array( 'late:0.5.0' ), '0.5.0' ),
);

$failed = 0;
foreach ( $scenarios as $name => $case ) {
	list( $versions, $expected ) = $case;

	$command = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' scenario ' . escapeshellarg( $expected ) . ' ' . implode( ' ', array_map( 'escapeshellarg', $versions ) );
	exec( $command . ' 2>&1', $output, $code );

	if ( 0 === $code ) {
		echo "PASS  {$name}\n";
	} else {
		echo "FAIL  {$name}\n      " . implode( "\n      ", $output ) . "\n";
		++$failed;
	}
	$output = array();
}

echo $failed ? "\n{$failed} failed\n" : "\nAll passed\n";
exit( $failed ? 1 : 0 );

/**
 * One site: copies of the package in temporary "plugin" folders, each with
 * its version written into load.php, required in the given order.
 *
 * @param string   $expected Version that must be loaded.
 * @param string[] $versions Versions; "late:" means required after plugins_loaded.
 */
function run_scenario( $expected, array $versions ) {
	define( 'ABSPATH', __DIR__ . '/' );
	require __DIR__ . '/wp-stubs.php';

	$package = dirname( __DIR__ );
	$root    = sys_get_temp_dir() . '/dcl-loader-' . getmypid();
	$dirs    = array();

	foreach ( $versions as $i => $version ) {
		$late    = 0 === strpos( $version, 'late:' );
		$version = $late ? substr( $version, 5 ) : $version;
		$dir     = "{$root}/plugin-{$i}/vendor/dotcamp/library-client";

		copy_dir( $package . '/src', $dir . '/src' );
		$load = file_get_contents( $package . '/load.php' );
		$load = preg_replace( "/\['[0-9.]+'\] = __DIR__/", "['{$version}'] = __DIR__", $load, 1, $count );
		check( 1 === $count, 'could not set the version in load.php' );
		file_put_contents( $dir . '/load.php', $load );

		$dirs[ $version ] = array( $dir, $late );
	}

	// WordPress loads the plugins' main files, then fires plugins_loaded.
	foreach ( $dirs as $version => $info ) {
		if ( ! $info[1] ) {
			require $info[0] . '/load.php';
		}
	}
	do_action( 'plugins_loaded' );
	foreach ( $dirs as $version => $info ) {
		if ( $info[1] ) {
			require $info[0] . '/load.php';
		}
	}

	check( defined( 'DOTCAMP_LIBRARY_CLIENT_VERSION' ), 'no copy was loaded' );
	check( DOTCAMP_LIBRARY_CLIENT_VERSION === $expected, 'loaded ' . DOTCAMP_LIBRARY_CLIENT_VERSION . ", expected {$expected}" );

	// The classes come from the winning copy's folder.
	$class = new ReflectionClass( 'DotCamp\\LibraryClient\\Library' );
	check( 0 === strpos( $class->getFileName(), realpath( $dirs[ $expected ][0] ) ), 'Library came from ' . $class->getFileName() );

	// A product registers through the action, whatever copy won.
	add_action(
		'dotcamp_library_register',
		function ( $library ) {
			$library->register_product( array( 'slug' => 'tableberg', 'label' => 'Tableberg', 'version' => '1.2.1' ) );
			$library->register_product( array( 'slug' => 'broken' ) );
		}
	);
	do_action( 'init' );
	do_action( 'init' ); // A second init must not register twice.

	$products = DotCamp\LibraryClient\Library::instance()->products();
	check( array( 'tableberg' ) === array_keys( $products ), 'products: ' . implode( ',', array_keys( $products ) ) );
	check( array( 'tableberg' ) === $products['tableberg']->block_namespaces, 'default namespace is the slug' );
	check( 1 === $GLOBALS['wp_stub_doing_it_wrong'], 'the broken product was reported' );

	remove_dir( $root );
}

function check( $ok, $message ) {
	if ( ! $ok ) {
		fwrite( STDOUT, $message . "\n" );
		exit( 1 );
	}
}

function copy_dir( $from, $to ) {
	if ( ! is_dir( $to ) ) {
		mkdir( $to, 0777, true );
	}
	foreach ( scandir( $from ) as $name ) {
		if ( '.' === $name || '..' === $name ) {
			continue;
		}
		is_dir( "{$from}/{$name}" ) ? copy_dir( "{$from}/{$name}", "{$to}/{$name}" ) : copy( "{$from}/{$name}", "{$to}/{$name}" );
	}
}

function remove_dir( $dir ) {
	foreach ( scandir( $dir ) as $name ) {
		if ( '.' !== $name && '..' !== $name ) {
			is_dir( "{$dir}/{$name}" ) ? remove_dir( "{$dir}/{$name}" ) : unlink( "{$dir}/{$name}" );
		}
	}
	rmdir( $dir );
}
