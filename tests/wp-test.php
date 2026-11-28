<?php
/**
 * Library client test inside a real WordPress site.
 *
 * A. Sanitizer on hand-made hostile and normal markup.
 * B. Client with a fake library server: the index (first fetch, 304,
 *    failures, back-off, no copy, bad JSON, manual refresh, size of a
 *    1000-pattern index) and pattern markup on demand (transients, edited
 *    patterns, pro with and without a license, rejected license, failures).
 * C. The real routes against a running library server
 *    (DOTCAMP_LIBRARY_URL env, default http://blockslibrary.local).
 *    Skipped when it cannot be reached.
 * D. Media_Importer with fake downloads: images copied into the media
 *    library, URLs and ids replaced, reuse, failures, permissions.
 *
 * Uses the product slug "tableberg" because the server has Tableberg
 * patterns. Stored index and markup are removed at the end.
 *
 * Run with wp-cli from a WordPress site where no plugin loads another copy of
 * the library, e.g. Local's blockslibrary.local (also the default server for C):
 *   wp eval-file /path/to/dotcamp-library-client/tests/wp-test.php
 *
 * Moved here from Tableberg (fixtures/pattern-library-test.php).
 */

use DotCamp\LibraryClient\Client;
use DotCamp\LibraryClient\Library;
use DotCamp\LibraryClient\Product;
use DotCamp\LibraryClient\Sanitizer;

// plugins_loaded has run, so load.php loads this copy right away, unless a
// plugin already loaded another copy.
require_once dirname( __DIR__ ) . '/load.php';
if ( realpath( DOTCAMP_LIBRARY_CLIENT_DIR ) !== realpath( dirname( __DIR__ ) ) ) {
	echo 'Another copy is loaded on this site (' . DOTCAMP_LIBRARY_CLIENT_DIR . "), stopping.\n";
	exit( 1 );
}

$failures = 0;
$check    = function ( $label, $ok, $detail = '' ) use ( &$failures ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : "\n      {$detail}" ) . "\n";
	if ( ! $ok ) {
		++$failures;
	}
};

$first_attrs = function ( $markup, $name ) {
	$find = function ( $blocks ) use ( &$find, $name ) {
		foreach ( $blocks as $block ) {
			if ( $block['blockName'] === $name ) {
				return $block['attrs'];
			}
			$found = $find( $block['innerBlocks'] );
			if ( null !== $found ) {
				return $found;
			}
		}
		return null;
	};
	return $find( parse_blocks( $markup ) );
};

// The product, as Tableberg will register it. Pro state and key are
// switched by the tests through these two variables.
$pro_active = true;
$license    = '';
$library    = Library::instance();
$library->register_product(
	array(
		'slug'             => 'tableberg',
		'label'            => 'Tableberg',
		'version'          => '1.2.1',
		'block_namespaces' => array( 'tableberg' ),
		'raw_html_blocks'  => array( 'tableberg/custom-html' => 'content' ),
		'pro_active'       => function () use ( &$pro_active ) {
			return $pro_active;
		},
		'license_key'      => function () use ( &$license ) {
			return $license;
		},
	)
);
$product = $library->product( 'tableberg' );
$client  = new Client( $product );
$option  = $client->option_name();

// Attachments made by this test (the importer) are deleted at the end.
$first_new_post_id = (int) $GLOBALS['wpdb']->get_var( "SELECT MAX(ID) FROM {$GLOBALS['wpdb']->posts}" ) + 1;

$clear_contents = function () {
	global $wpdb;
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_dotcamp\\_lib\\_%' OR option_name LIKE '\\_transient\\_timeout\\_dotcamp\\_lib\\_%'" );
	wp_cache_flush();
};

// ---------------------------------------------------------------------------
echo "A. Sanitizer\n";

$sanitizer = new Sanitizer( $product, false );
$trusted   = new Sanitizer( $product, true );

$text  = '<!-- wp:tableberg/text {"content":"<strong>Pro</strong> plan<script>alert(1)</script><img src=x onerror=\"alert(2)\">","styles":{"color":"#ff0000"},"bindings":{"content":{"source":"post-meta","key":"_secret"}}} /-->';
$attrs = $first_attrs( $sanitizer->sanitize( $text ), 'tableberg/text' );
$check( 'text: <strong> kept', strpos( $attrs['content'], '<strong>Pro</strong>' ) !== false, $attrs['content'] );
$check( 'text: <script> removed', strpos( $attrs['content'], '<script' ) === false, $attrs['content'] );
$check( 'text: onerror removed', strpos( $attrs['content'], 'onerror' ) === false, $attrs['content'] );
$check( 'text: bindings removed', ! isset( $attrs['bindings'] ) );
$check( 'text: plain colour untouched', '#ff0000' === $attrs['styles']['color'] );

$button = '<!-- wp:tableberg/button {"content":"Pros & Cons","link":{"url":"javascript:alert(1)","target":"_blank"}} /--><!-- wp:tableberg/button {"link":{"url":"https://example.com/buy?a=1&b=2"}} /-->';
$out    = parse_blocks( $sanitizer->sanitize( $button ) );
$check( 'button: javascript: link emptied', '' === $out[0]['attrs']['link']['url'], wp_json_encode( $out[0]['attrs']['link'] ) );
$check( 'button: text without tags untouched', 'Pros & Cons' === $out[0]['attrs']['content'], $out[0]['attrs']['content'] );
$check( 'button: https link kept', 'https://example.com/buy?a=1&b=2' === $out[1]['attrs']['link']['url'], $out[1]['attrs']['link']['url'] );

$image = '<!-- wp:tableberg/image {"media":{"url":"https://blockslibrary.local/a.jpg","id":12},"href":"javascript:void(0)","alt":"A <b>cat</b>"} /-->';
$attrs = $first_attrs( $sanitizer->sanitize( $image ), 'tableberg/image' );
$check( 'image: media url kept', 'https://blockslibrary.local/a.jpg' === $attrs['media']['url'] );
$check( 'image: javascript: href emptied', '' === $attrs['href'], $attrs['href'] );

$html = '<!-- wp:tableberg/custom-html {"content":"<script>track()</script>"} /-->';
$check( 'raw HTML block: dropped without unfiltered_html', '' === $sanitizer->sanitize( $html ) );
$attrs = $first_attrs( $trusted->sanitize( $html ), 'tableberg/custom-html' );
$check( 'raw HTML block: kept raw with unfiltered_html', $attrs && '<script>track()</script>' === $attrs['content'] );

$foreign = '<!-- wp:core/group --><div class="wp-block-group"><!-- wp:core/html --><script>x()</script><!-- /wp:core/html --><!-- wp:core/paragraph --><p onclick="x()">Hi</p><!-- /wp:core/paragraph --></div><!-- /wp:core/group --><!-- wp:evil/block /-->';
$out     = $sanitizer->sanitize( $foreign );
$group   = parse_blocks( $out )[0];
$check( 'unknown blocks dropped', strpos( $out, 'wp:html' ) === false && strpos( $out, 'evil/block' ) === false, $out );
$check( 'allowed core child kept, innerContent in step', 1 === count( $group['innerBlocks'] ) && 1 === count( array_filter( $group['innerContent'], 'is_null' ) ) );
$check( 'core paragraph onclick removed', strpos( $out, 'onclick' ) === false && strpos( $out, '<p>Hi</p>' ) !== false, $out );

// Another product only gets its own blocks.
$other = Product::from_args(
	array(
		'slug'    => 'ultimate-blocks',
		'label'   => 'Ultimate Blocks',
		'version' => '3.0.0',
		'block_namespaces' => array( 'ub' ),
	)
);
$out = ( new Sanitizer( $other, true ) )->sanitize( '<!-- wp:tableberg/text {"content":"x"} /--><!-- wp:ub/button {"buttonText":"Buy"} /-->' );
$check( 'other product: tableberg block dropped, its own kept', strpos( $out, 'tableberg/text' ) === false && strpos( $out, 'wp:ub/button' ) !== false, $out );


// ---------------------------------------------------------------------------
echo "\nB. Client (fake HTTP)\n";

$fake_url = function () {
	return 'https://library.test';
};
add_filter( 'dotcamp_library_url', $fake_url );

// Fake library: answers by method and path; every request is logged.
$requests = array();
$answers  = array();
$fake     = function ( $pre, $args, $url ) use ( &$requests, &$answers ) {
	if ( strpos( $url, 'https://library.test/' ) !== 0 ) {
		return $pre;
	}
	$path       = substr( wp_parse_url( $url, PHP_URL_PATH ), strlen( '/wp-json/dotcamp-patterns/v1/tableberg' ) );
	$requests[] = array(
		'method' => $args['method'],
		'path'   => $path,
		'url'    => $url,
		'args'   => $args,
	);
	$key        = $args['method'] . ' ' . $path;
	return isset( $answers[ $key ] ) ? $answers[ $key ] : new WP_Error( 'http_request_failed', 'no fake answer for ' . $key );
};
add_filter( 'pre_http_request', $fake, 10, 3 );

$reply        = function ( $code, $body = '', $headers = array() ) {
	return array(
		'headers'  => $headers,
		'body'     => is_string( $body ) ? $body : wp_json_encode( $body ),
		'response' => array(
			'code'    => $code,
			'message' => '',
		),
		'cookies'  => array(),
		'filename' => null,
	);
};
$entry        = function ( $slug, $pro = false, $modified = '2026-11-17T10:00:00+00:00' ) {
	return array(
		'slug'        => $slug,
		'title'       => ucfirst( $slug ),
		'description' => '',
		'categories'  => array( 'pricing' ),
		'pro'         => $pro,
		'minVersion'  => '1.0.0',
		'thumbnail'   => null,
		'modified'    => $modified,
	);
};
$index_body   = array(
	'apiVersion' => 1,
	'product'    => array(
		'slug'  => 'tableberg',
		'label' => 'Tableberg',
	),
	'updated'    => '2026-11-17T10:00:00+00:00',
	'categories' => array(
		array(
			'slug'  => 'pricing',
			'label' => 'Pros & Cons',
			'count' => 3,
		),
	),
	'patterns'   => array( $entry( 'one' ), $entry( 'two' ), $entry( 'gold', true ) ),
);
$index_body['patterns'][0]['title'] = 'One <b>Pattern</b>';
$markup       = function ( $slug ) {
	return '<!-- wp:paragraph --><p>' . $slug . '</p><!-- /wp:paragraph -->';
};
$content_body = function ( array $slugs ) use ( $markup ) {
	return array(
		'apiVersion' => 1,
		'patterns'   => array_map(
			function ( $slug ) use ( $markup ) {
				return array(
					'slug'     => $slug,
					'modified' => '2026-11-17T10:00:00+00:00',
					'content'  => $markup( $slug ),
				);
			},
			$slugs
		),
	);
};

$stored        = function () use ( $option ) {
	return get_option( $option );
};
$set_cache     = function ( array $changes ) use ( $option ) {
	update_option( $option, array_merge( get_option( $option ), $changes ), false );
};
$age           = function ( $seconds ) use ( $set_cache ) {
	$set_cache( array( 'checked_at' => time() - $seconds ) );
};
$reset_backoff = function () use ( $set_cache ) {
	$set_cache(
		array(
			'failures'    => 0,
			'retry_after' => 0,
		)
	);
};

echo "  index\n";
delete_option( $option );
$requests = array();
$answers  = array( 'GET /index' => $reply( 200, $index_body, array( 'etag' => 'W/"abc"' ) ) );
$r        = $client->get_index();
$check( 'first open fetches the index: fresh, 3 patterns', 'fresh' === $r['state'] && 3 === count( $r['data']['patterns'] ) && 1 === count( $requests ) && '/index' === $requests[0]['path'] );
$check( 'index stores no markup', ! array_key_exists( 'content', $r['data']['patterns'][0] ) );
$check( 'user agent: product/version and library version only', 'tableberg/1.2.1 dotcamp-library-client/' . DOTCAMP_LIBRARY_CLIENT_VERSION === $requests[0]['args']['user-agent'], $requests[0]['args']['user-agent'] );
$check( 'title tags stripped on store', 'One Pattern' === $r['data']['patterns'][0]['title'], $r['data']['patterns'][0]['title'] );
$check( 'category label "&" kept as text', 'Pros & Cons' === $r['data']['categories'][0]['label'], $r['data']['categories'][0]['label'] );
$check( 'ETag stored as received', 'W/"abc"' === $stored()['etag'] );
$check( 'index option per product, not autoloaded', 'dotcamp_library_tableberg' === $option && ! array_key_exists( $option, wp_load_alloptions() ) );

$requests = array();
$r        = $client->get_index();
$check( 'second open within a day: no request', 'fresh' === $r['state'] && 0 === count( $requests ) );

$age( 2 * DAY_IN_SECONDS );
$requests = array();
$answers  = array( 'GET /index' => $reply( 304 ) );
$r        = $client->get_index();
$check( 'after a day: sends If-None-Match, 304 keeps the copy', 1 === count( $requests ) && 'W/"abc"' === $requests[0]['args']['headers']['If-None-Match'] && 'fresh' === $r['state'] && 3 === count( $r['data']['patterns'] ) );

$age( 2 * DAY_IN_SECONDS );
$answers = array( 'GET /index' => $reply( 500, 'oops' ) );
$r       = $client->get_index();
$cache   = $stored();
$check( '500: old copy served as stale, waits 15 min', 'stale' === $r['state'] && 3 === count( $r['data']['patterns'] ) && 1 === $cache['failures'] && abs( $cache['retry_after'] - time() - 900 ) < 5 );

$requests = array();
$r        = $client->get_index();
$check( 'during the wait: no automatic request', 'stale' === $r['state'] && 0 === count( $requests ) );
$r = $client->get_index( true );
$check( 'refresh within a minute of the failed try: no request', 'stale' === $r['state'] && 0 === count( $requests ) );
$check( 'error and next try reported', 'HTTP 500' === $r['error'] && $r['retry_after'] > time() );

$set_cache( array( 'attempted_at' => time() - 120 ) );
$answers = array( 'GET /index' => $reply( 200, $index_body, array( 'etag' => 'W/"abc"' ) ) );
$r       = $client->get_index( true );
$check( 'refresh during the wait, a minute later: asks the library', 1 === count( $requests ) && 'fresh' === $r['state'] && 0 === $stored()['failures'] );

$age( 2 * DAY_IN_SECONDS );
$answers = array( 'GET /index' => $reply( 500, 'oops' ) );
$client->get_index();
$set_cache( array( 'retry_after' => time() - 1 ) );
$answers = array();
$r       = $client->get_index();
$cache   = $stored();
$check( 'second failure (no connection): waits 1 hour', 'stale' === $r['state'] && 2 === $cache['failures'] && abs( $cache['retry_after'] - time() - 3600 ) < 5 );

delete_option( $option );
$answers = array( 'GET /index' => $reply( 500, 'oops' ) );
$r       = $client->get_index();
$check( 'no copy + failure: unavailable, nothing cached as data', 'unavailable' === $r['state'] && null === $r['data'] && null === $stored()['data'] );

delete_option( $option );
$answers = array( 'GET /index' => $reply( 200, '<html>maintenance</html>' ) );
$r       = $client->get_index();
$check( 'HTML instead of JSON counts as a failure', 'unavailable' === $r['state'] && 1 === $stored()['failures'] );

delete_option( $option );
$answers = array( 'GET /index' => $reply( 200, $index_body, array( 'etag' => 'W/"abc"' ) ) );
$client->get_index();
$age( 10 );
$requests = array();
$client->get_index( true );
$check( 'refresh 10s after a check: ignored', 0 === count( $requests ) );
$age( 120 );
$answers  = array( 'GET /index' => $reply( 304 ) );
$requests = array();
$r        = $client->get_index( true );
$check( 'refresh 2 min after a check: asks the library', 1 === count( $requests ) && 'fresh' === $r['state'] );

// Size of the stored index for a big library (the reason markup is not in it).
$big             = $index_body;
$big['patterns'] = array();
for ( $i = 0; $i < 1000; $i++ ) {
	$big['patterns'][] = array_merge(
		$entry( 'pattern-number-' . $i ),
		array(
			'title'       => 'Pricing table with highlighted plan ' . $i,
			'description' => 'A three column pricing table with a highlighted middle plan and feature list.',
			'thumbnail'   => 'https://blockslibrary.com/wp-content/uploads/2026/11/pattern-number-' . $i . '-1024x768.png',
		)
	);
}
delete_option( $option );
$answers = array( 'GET /index' => $reply( 200, $big ) );
$client->get_index();
$bytes = strlen( serialize( $stored() ) );
echo '      stored index for 1000 patterns: ' . round( $bytes / 1024 ) . " KB\n";
$check( '1000-pattern index stays under 1 MB', $bytes < MB_IN_BYTES );

echo "  content\n";
delete_option( $option );
$answers = array( 'GET /index' => $reply( 200, $index_body ) );
$by_slug = array_column( $client->get_index()['data']['patterns'], null, 'slug' );
$clear_contents();

$requests               = array();
$answers['GET /content'] = $reply( 200, $content_body( array( 'one', 'two' ) ) );
$r                      = $client->get_contents( array( $by_slug['one'], $by_slug['two'] ) );
$check( 'two free patterns: one GET with both slugs', 1 === count( $requests ) && 'GET' === $requests[0]['method'] && strpos( $requests[0]['url'], 'slugs=one%2Ctwo' ) !== false, isset( $requests[0] ) ? $requests[0]['url'] : '' );
$check( 'markup returned for both', isset( $r['contents']['one'], $r['contents']['two'] ) && $markup( 'one' ) === $r['contents']['one'] );

$requests = array();
$r        = $client->get_contents( array( $by_slug['one'], $by_slug['two'] ) );
$check( 'second time: from transients, no request', 0 === count( $requests ) && 2 === count( $r['contents'] ) );

$requests               = array();
$edited                 = array_merge( $by_slug['one'], array( 'modified' => '2026-11-18T09:00:00+00:00' ) );
$answers['GET /content'] = $reply( 200, $content_body( array( 'one' ) ) );
$client->get_contents( array( $edited, $by_slug['two'] ) );
$check( 'edited pattern (new modified): fetched again, only that one', 1 === count( $requests ) && strpos( $requests[0]['url'], 'slugs=one' ) !== false && strpos( $requests[0]['url'], 'two' ) === false );

$license  = '';
$requests = array();
$r        = $client->get_contents( array( $by_slug['gold'] ) );
$check( 'pro without a license: not asked for', 0 === count( $requests ) && ! isset( $r['contents']['gold'] ) );

$license                  = 'sk_test_123';
$requests                 = array();
$answers['POST /content'] = $reply( 200, $content_body( array( 'gold' ) ) );
$r                        = $client->get_contents( array( $by_slug['gold'] ) );
$sent                     = isset( $requests[0] ) ? json_decode( $requests[0]['args']['body'], true ) : null;
$check( 'pro with a license: POST with slugs and key in the body', 1 === count( $requests ) && 'POST' === $requests[0]['method'] && array( 'gold' ) === $sent['slugs'] && 'sk_test_123' === $sent['license']['key'] );
$check( 'license key not in the URL', strpos( $requests[0]['url'], 'sk_test' ) === false );
$check( 'pro markup returned', isset( $r['contents']['gold'] ) );

$clear_contents();
$reset_backoff();
$requests                 = array();
$answers['POST /content'] = $reply( 403, array( 'code' => 'dcpl_invalid_license' ) );
$answers['GET /content']  = $reply( 200, $content_body( array( 'one' ) ) );
$r                        = $client->get_contents( array( $by_slug['one'], $by_slug['gold'] ) );
$check( 'rejected license: flagged, free still loaded', $r['license_rejected'] && isset( $r['contents']['one'] ) && ! isset( $r['contents']['gold'] ) );
$check( 'rejected license: POST then GET for the free one', 2 === count( $requests ) && 'POST' === $requests[0]['method'] && 'GET' === $requests[1]['method'] );
$check( 'rejected flag is per product', false !== get_transient( Client::REJECTED_PREFIX . 'tableberg' ) );
$requests = array();
$client->get_contents( array( $by_slug['gold'] ) );
$check( 'after a rejection: key not sent again for a while', 0 === count( $requests ) );
$license = '';

$clear_contents();
$reset_backoff();
$answers['GET /content'] = $reply( 502, 'bad gateway' );
$requests                = array();
$r                       = $client->get_contents( array( $by_slug['two'] ) );
$check( 'content failure: nothing returned, nothing stored', empty( $r['contents'] ) );
$check( 'content failure: library backs off', $stored()['retry_after'] > time() );
$requests = array();
$client->get_contents( array( $by_slug['two'] ) );
$check( 'during the wait: content not asked for', 0 === count( $requests ) );

remove_filter( 'dotcamp_library_url', $fake_url );
remove_filter( 'pre_http_request', $fake, 10 );
$clear_contents();
delete_transient( Client::REJECTED_PREFIX . 'tableberg' );


// ---------------------------------------------------------------------------
$server = getenv( 'DOTCAMP_LIBRARY_URL' ) ? getenv( 'DOTCAMP_LIBRARY_URL' ) : 'http://blockslibrary.local';
$to_server = function () use ( $server ) {
	return $server;
};
add_filter( 'dotcamp_library_url', $to_server );
echo "\nC. Routes against " . Client::library_url() . "\n";

$probe      = wp_remote_get( Client::library_url() . '/wp-json/dotcamp-patterns/v1/tableberg/index', array( 'timeout' => 10 ) );
$probe_code = is_wp_error( $probe ) ? $probe->get_error_message() : wp_remote_retrieve_response_code( $probe );
if ( 200 !== $probe_code ) {
	echo 'SKIP  the library server cannot be reached (' . $probe_code . ")\n";
} else {
	delete_option( $option );
	$route = '/dotcamp-library/v1/tableberg';

	wp_set_current_user( 0 );
	$check( 'logged out: index 401', 401 === rest_do_request( new WP_REST_Request( 'GET', $route . '/index' ) )->get_status() );
	$request = new WP_REST_Request( 'GET', $route . '/content' );
	$request->set_param( 'slugs', 'a' );
	$check( 'logged out: content 401', 401 === rest_do_request( $request )->get_status() );

	$admins = get_users(
		array(
			'role'   => 'administrator',
			'number' => 1,
			'fields' => 'ID',
		)
	);
	wp_set_current_user( (int) $admins[0] );

	$check( 'unknown product: 404', 404 === rest_do_request( new WP_REST_Request( 'GET', '/dotcamp-library/v1/nope/index' ) )->get_status() );

	$response = rest_do_request( new WP_REST_Request( 'GET', $route . '/index' ) );
	$data     = $response->get_data();
	$check( 'admin: index 200 fresh', 200 === $response->get_status() && 'fresh' === $data['state'], wp_json_encode( array( 'status' => $response->get_status() ) ) );
	echo '      ' . count( $data['patterns'] ) . ' patterns, categories: ' . wp_json_encode( $data['categories'] ) . "\n";

	$free    = array_values(
		array_filter(
			$data['patterns'],
			function ( $p ) {
				return ! $p['pro'] && ! $p['needsUpdate'];
			}
		)
	);
	$slugs   = array_slice( array_column( $free, 'slug' ), 0, 24 );
	$request = new WP_REST_Request( 'GET', $route . '/content' );
	$request->set_param( 'slugs', implode( ',', $slugs ) );
	$content = rest_do_request( $request )->get_data();
	$check( 'content: markup for the requested free patterns', isset( $content['patterns'] ) && count( $content['patterns'] ) === count( $slugs ), wp_json_encode( $content ) );

	$pro_active = false;
	$data       = rest_do_request( new WP_REST_Request( 'GET', $route . '/index' ) )->get_data();
	$pro        = array_values(
		array_filter(
			$data['patterns'],
			function ( $p ) {
				return $p['pro'];
			}
		)
	);
	$check( 'pro inactive: pro patterns locked', $pro && ! in_array( false, array_column( $pro, 'locked' ), true ) );
	if ( $pro ) {
		$request = new WP_REST_Request( 'GET', $route . '/content' );
		$request->set_param( 'slugs', $pro[0]['slug'] );
		$check( 'pro inactive: locked pattern gets no markup', array() === rest_do_request( $request )->get_data()['patterns'] );
	}
	$pro_active = true;

	$cache                                     = get_option( $option );
	$cache['data']['patterns'][0]['minVersion'] = '99.0';
	update_option( $option, $cache, false );
	$data = rest_do_request( new WP_REST_Request( 'GET', $route . '/index' ) )->get_data();
	$check( 'newer minVersion: needsUpdate', $data['patterns'][0]['needsUpdate'] );

	// Import route: a free pattern whose image is on the library server.
	delete_option( $option );
	$data   = rest_do_request( new WP_REST_Request( 'GET', $route . '/index' ) )->get_data();
	$images = array_values(
		array_filter(
			$data['patterns'],
			function ( $p ) {
				return 'free-image-pattern' === $p['slug'] && ! $p['locked'] && ! $p['needsUpdate'];
			}
		)
	);
	if ( $images ) {
		$request = new WP_REST_Request( 'POST', $route . '/import' );
		$request->set_body_params( array( 'slug' => 'free-image-pattern' ) );
		$response = rest_do_request( $request );
		$body     = $response->get_data();
		$check( 'import route: 200 with one image copied', 200 === $response->get_status() && 1 === $body['images']['copied'], wp_json_encode( $response->get_data() ) );

		// The original URL is gone, the copy's URL is in. (When this site is
		// the library server itself, the copy is on the same host.)
		$copies = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'fields'         => 'ids',
				'posts_per_page' => 1,
				'orderby'        => 'ID',
				'meta_key'       => DotCamp\LibraryClient\Media_Importer::SOURCE_META,
			)
		);
		$source = $copies ? get_post_meta( $copies[0], DotCamp\LibraryClient\Media_Importer::SOURCE_META, true ) : '';
		$check( 'import route: original URL replaced by the copy', $source && strpos( $body['content'], $source ) === false && strpos( $body['content'], wp_get_attachment_url( $copies[0] ) ) !== false, $source . ' | ' . $body['content'] );
		$again = rest_do_request( $request )->get_data();
		$check( 'import route again: image reused, not copied twice', 1 === $again['images']['reused'] && 0 === $again['images']['copied'] );
	} else {
		echo "SKIP  import route: the server has no free-image-pattern\n";
	}

	$request = new WP_REST_Request( 'POST', $route . '/import' );
	$request->set_body_params( array( 'slug' => 'no-such-pattern' ) );
	$check( 'import route: unknown pattern 404', 404 === rest_do_request( $request )->get_status() );
}
remove_filter( 'dotcamp_library_url', $to_server );

// ---------------------------------------------------------------------------
echo "\nD. Media importer (fake downloads)\n";

$admins = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	)
);
wp_set_current_user( (int) $admins[0] );
add_filter( 'dotcamp_library_url', $fake_url );

// A 1x1 PNG. Downloads from library.test get it, or a 404 for missing.png.
$png       = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==' );
$downloads = array();
$fake_file = function ( $pre, $args, $url ) use ( $png, &$downloads ) {
	if ( strpos( $url, 'https://library.test/wp-content/uploads/' ) !== 0 ) {
		return $pre;
	}
	$downloads[] = $url;
	$missing     = strpos( $url, 'missing' ) !== false;
	if ( ! $missing && ! empty( $args['stream'] ) ) {
		file_put_contents( $args['filename'], $png );
	}
	return array(
		'headers'  => array( 'content-type' => 'image/png' ),
		'body'     => '',
		'response' => array(
			'code'    => $missing ? 404 : 200,
			'message' => $missing ? 'Not Found' : 'OK',
		),
		'cookies'  => array(),
		'filename' => $missing ? null : $args['filename'],
	);
};
add_filter( 'pre_http_request', $fake_file, 10, 3 );

$cat     = 'https://library.test/wp-content/uploads/2024/06/cat.png';
$dog     = 'https://library.test/wp-content/uploads/2024/06/dog.png';
$foreign = 'https://elsewhere.test/wp-content/uploads/a.png';
$content = '<!-- wp:image {"id":323,"sizeSlug":"large"} -->' . "\n"
	. '<figure class="wp-block-image size-large"><img src="' . $cat . '" alt="" class="wp-image-323"/></figure>' . "\n"
	. '<!-- /wp:image -->'
	. '<!-- wp:ub/review {"imgURL":"' . $cat . '","imgID":323,"authorName":"x"} /-->'
	. '<!-- wp:paragraph --><p><img src="' . $foreign . '"> and ' . $dog . '</p><!-- /wp:paragraph -->';

$result = ( new DotCamp\LibraryClient\Media_Importer() )->import( $content );
$out    = $result['content'];
$blocks = parse_blocks( $out );
$cat_id = (int) $blocks[0]['attrs']['id'];
$cat_to = wp_get_attachment_url( $cat_id );

$check( 'two library images copied, the other host left alone', 2 === $result['images']['copied'] && 0 === $result['images']['failed'] && 2 === count( $downloads ), wp_json_encode( $result['images'] ) . ' ' . wp_json_encode( $downloads ) );
$check( 'copy remembers where it came from', $cat === get_post_meta( $cat_id, DotCamp\LibraryClient\Media_Importer::SOURCE_META, true ) );
$check( 'core/image: id attribute is the copy', 323 !== $cat_id && 'attachment' === get_post_type( $cat_id ) );
$check( 'core/image: src and wp-image class follow', strpos( $blocks[0]['innerHTML'], $cat_to ) !== false && strpos( $blocks[0]['innerHTML'], 'wp-image-' . $cat_id ) !== false && strpos( $out, 'wp-image-323' ) === false, $blocks[0]['innerHTML'] );
$check( 'block attribute URL and its id (imgURL/imgID) follow', $cat_to === $blocks[1]['attrs']['imgURL'] && $cat_id === $blocks[1]['attrs']['imgID'], wp_json_encode( $blocks[1]['attrs'] ) );
$check( 'URL inside text replaced too', strpos( $out, $dog ) === false && strpos( $out, 'library.test' ) === false, $out );
$check( 'other host untouched', strpos( $out, $foreign ) !== false );
$check( 'core/image still valid markup', strpos( $out, '<!-- wp:image {"id":' . $cat_id ) !== false, $out );

$downloads = array();
$again     = ( new DotCamp\LibraryClient\Media_Importer() )->import( $content );
$check( 'second insert: both reused, nothing downloaded', 2 === $again['images']['reused'] && 0 === $again['images']['copied'] && array() === $downloads, wp_json_encode( $again['images'] ) );
$check( 'second insert: same attachment', $cat_id === (int) parse_blocks( $again['content'] )[0]['attrs']['id'] );

$missing = 'https://library.test/wp-content/uploads/2024/06/missing.png';
$broken  = ( new DotCamp\LibraryClient\Media_Importer() )->import( '<!-- wp:ub/review {"imgURL":"' . $missing . '","imgID":9} /-->' );
$check( 'download fails: counted, library URL kept, insert not blocked', 1 === $broken['images']['failed'] && strpos( $broken['content'], $missing ) !== false && strpos( $broken['content'], '"imgID":9' ) !== false );

$contributor = wp_insert_user(
	array(
		'user_login' => 'dcl_test_contributor_' . wp_rand(),
		'user_pass'  => wp_generate_password(),
		'role'       => 'contributor',
	)
);
wp_set_current_user( $contributor );
$downloads = array();
$plain     = ( new DotCamp\LibraryClient\Media_Importer() )->import( $content );
$check( 'user without upload_files: pattern unchanged, nothing downloaded', $content === $plain['content'] && array() === $downloads );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $contributor );
wp_set_current_user( (int) $admins[0] );

remove_filter( 'pre_http_request', $fake_file, 10 );
remove_filter( 'dotcamp_library_url', $fake_url );

// ---------------------------------------------------------------------------
delete_option( $option );
$clear_contents();
foreach ( get_posts( array( 'post_type' => 'attachment', 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids', 'meta_key' => DotCamp\LibraryClient\Media_Importer::SOURCE_META ) ) as $attachment ) {
	if ( $attachment >= $first_new_post_id ) {
		wp_delete_attachment( $attachment, true );
	}
}

echo "\n" . ( 0 === $failures ? "ALL GREEN\n" : "{$failures} FAILED\n" );
exit( 0 === $failures ? 0 : 1 );
