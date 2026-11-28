<?php
/**
 * Talks to the DotCamp Pattern Library server for one product.
 *
 * The site never keeps the whole library. It keeps:
 *
 * - The index (titles, categories, flags, thumbnails; no markup) in one
 *   option per product. It is small even for a big library, and it is what
 *   still opens when the library site is down. An option, not a transient,
 *   because an object cache may drop a transient at any time. Checked again
 *   after a day, with the stored ETag, so an unchanged index answers 304.
 * - The markup of the patterns someone actually looked at, one transient
 *   each for a day. The key holds the pattern's `modified` time, so an
 *   edited pattern is fetched again, and WordPress deletes expired ones.
 *
 * A failed request never replaces anything stored. It sets a wait before
 * the next try (15 minutes, then 1 hour, then 6 hours), so a dead library
 * site is not asked again every time the library opens.
 *
 * Pro markup is only asked for with the product's pro license key (see
 * Product::license_key()). The server checks the key with Freemius.
 *
 * Moved here from Tableberg (Tableberg\PatternLibrary\LibraryClient).
 *
 * @package DotCamp\LibraryClient
 */

namespace DotCamp\LibraryClient;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Client {

	/** Index option: dotcamp_library_{product}. Not autoloaded. */
	const OPTION_PREFIX = 'dotcamp_library_';

	/** Markup transients: dotcamp_lib_{md5}. */
	const CONTENT_PREFIX = 'dotcamp_lib_';

	/** Set for 10 minutes after the server refused the license key. */
	const REJECTED_PREFIX = 'dotcamp_lib_rejected_';

	const API_PATH    = '/wp-json/dotcamp-patterns/v1/';
	const DEFAULT_URL = 'https://blockslibrary.com';

	const RETRY_DELAYS = array( 900, 3600, 21600 );

	/**
	 * A manual refresh asks the library site at most this often, also while
	 * automatic tries are waiting after a failure.
	 */
	const MIN_REFRESH_GAP = 60;

	/** The most slugs the library accepts in one content request. */
	const MAX_SLUGS = 50;

	/** @var Product */
	private $product;

	public function __construct( Product $product ) {
		$this->product = $product;
	}

	/**
	 * The library site, without a trailing slash. A development site points
	 * somewhere else with the DOTCAMP_LIBRARY_URL constant in wp-config.php.
	 *
	 * @return string
	 */
	public static function library_url() {
		$url = defined( 'DOTCAMP_LIBRARY_URL' ) ? DOTCAMP_LIBRARY_URL : self::DEFAULT_URL;

		return untrailingslashit( (string) apply_filters( 'dotcamp_library_url', $url ) );
	}

	/**
	 * @return string
	 */
	public function option_name() {
		return self::OPTION_PREFIX . $this->product->slug;
	}

	/**
	 * The index, from the stored copy or from the library site.
	 *
	 * `state` is `fresh` (checked within a day), `stale` (an older copy,
	 * because the library site could not be reached) or `unavailable` (no
	 * copy and no connection; `data` is null).
	 *
	 * @param bool $refresh Check the library site now (someone pressed
	 *                      Refresh), even if the copy is less than a day old
	 *                      or the last try failed.
	 * @return array{state: string, checked_at: int, data: array|null, error: string, retry_after: int}
	 */
	public function get_index( $refresh = false ) {
		$cache    = $this->read_cache();
		$now      = time();
		$has_copy = is_array( $cache['data'] );
		$age      = $now - $cache['checked_at'];

		if ( $has_copy && $age < DAY_IN_SECONDS && ( ! $refresh || $age < self::MIN_REFRESH_GAP ) ) {
			return $this->result( 'fresh', $cache );
		}

		$may_retry_now = $refresh && $now - $cache['attempted_at'] >= self::MIN_REFRESH_GAP;
		if ( $now < $cache['retry_after'] && ! $may_retry_now ) {
			return $this->result( $has_copy ? 'stale' : 'unavailable', $cache );
		}

		$cache['attempted_at'] = $now;
		$headers               = array();
		if ( $has_copy && '' !== $cache['etag'] ) {
			$headers['If-None-Match'] = $cache['etag'];
		}

		$response = $this->request( 'GET', '/index', $headers );
		$code     = $this->status( $response );

		if ( 304 === $code && $has_copy ) {
			return $this->result( 'fresh', $this->succeeded( $cache, $now ) );
		}

		if ( 200 === $code ) {
			$data = $this->validate_index( $this->json( $response ) );
			if ( null !== $data ) {
				$cache['data'] = $data;
				$cache['etag'] = (string) wp_remote_retrieve_header( $response, 'etag' );
				return $this->result( 'fresh', $this->succeeded( $cache, $now ) );
			}
		}

		$this->failed( $cache, $response, $now );

		return $this->result( $has_copy ? 'stale' : 'unavailable', $this->read_cache() );
	}

	/**
	 * The markup of the given index patterns, by slug. A pattern that could
	 * not be loaded is missing from the result.
	 *
	 * @param array[] $patterns Index entries (needs `slug`, `modified`, `pro`).
	 * @return array{contents: array<string, string>, license_rejected: bool}
	 */
	public function get_contents( array $patterns ) {
		$contents = array();
		$missing  = array();

		foreach ( $patterns as $pattern ) {
			$stored = get_transient( $this->content_key( $pattern ) );
			if ( is_string( $stored ) ) {
				$contents[ $pattern['slug'] ] = $stored;
			} else {
				$missing[ $pattern['slug'] ] = $pattern;
			}
		}

		$rejected_key     = self::REJECTED_PREFIX . $this->product->slug;
		$license_rejected = (bool) get_transient( $rejected_key );

		if ( empty( $missing ) || time() < $this->read_cache()['retry_after'] ) {
			return array(
				'contents'         => $contents,
				'license_rejected' => $license_rejected,
			);
		}

		$license_key = $license_rejected ? '' : $this->product->license_key();

		$needs_license = false;
		foreach ( $missing as $pattern ) {
			$needs_license = $needs_license || $pattern['pro'];
		}

		// Pro markup needs the license request; without a usable key only the
		// free patterns are asked for.
		$use_license = $needs_license && '' !== $license_key;
		if ( ! $use_license ) {
			$missing = self::free_only( $missing );
		}

		foreach ( array_chunk( $missing, self::MAX_SLUGS, true ) as $chunk ) {
			$slugs    = array_keys( $chunk );
			$response = $use_license
				? $this->request(
					'POST',
					'/content',
					array( 'Content-Type' => 'application/json' ),
					wp_json_encode(
						array(
							'slugs'   => $slugs,
							'license' => array( 'key' => $license_key ),
						)
					)
				)
				: $this->request( 'GET', '/content?slugs=' . rawurlencode( implode( ',', $slugs ) ) );
			$code     = $this->status( $response );

			if ( $use_license && ( 401 === $code || 403 === $code ) ) {
				// Expired or invalid: stop sending the key for a while and
				// still load the free patterns.
				set_transient( $rejected_key, 1, 10 * MINUTE_IN_SECONDS );
				$license_rejected = true;
				$use_license      = false;
				$free             = self::free_only( $chunk );
				if ( empty( $free ) ) {
					continue;
				}
				$chunk    = $free;
				$response = $this->request( 'GET', '/content?slugs=' . rawurlencode( implode( ',', array_keys( $free ) ) ) );
				$code     = $this->status( $response );
			}

			$received = 200 === $code ? $this->validate_contents( $this->json( $response ) ) : null;
			if ( null === $received ) {
				$this->failed( $this->read_cache(), $response, time() );
				break;
			}

			foreach ( $received as $slug => $content ) {
				if ( ! isset( $chunk[ $slug ] ) ) {
					continue;
				}
				set_transient( $this->content_key( $chunk[ $slug ] ), $content, DAY_IN_SECONDS );
				$contents[ $slug ] = $content;
			}
		}

		return array(
			'contents'         => $contents,
			'license_rejected' => $license_rejected,
		);
	}

	/**
	 * @param array[] $patterns Keyed by slug.
	 * @return array[]
	 */
	private static function free_only( array $patterns ) {
		return array_filter(
			$patterns,
			function ( $pattern ) {
				return ! $pattern['pro'];
			}
		);
	}

	private function content_key( array $pattern ) {
		// Transient names may be at most 172 characters; a hash keeps it short.
		return self::CONTENT_PREFIX . md5( $this->product->slug . '|' . $pattern['slug'] . '|' . $pattern['modified'] );
	}

	private function succeeded( array $cache, $now ) {
		$cache['checked_at']  = $now;
		$cache['failures']    = 0;
		$cache['retry_after'] = 0;
		$cache['error']       = '';
		$this->write_cache( $cache );

		return $cache;
	}

	private function failed( array $cache, $response, $now ) {
		++$cache['failures'];
		$delays               = self::RETRY_DELAYS;
		$cache['retry_after'] = $now + $delays[ min( $cache['failures'], count( $delays ) ) - 1 ];
		$cache['error']       = is_wp_error( $response )
			? $response->get_error_message()
			: 'HTTP ' . $this->status( $response );
		$this->write_cache( $cache );
	}

	private function result( $state, array $cache ) {
		return array(
			'state'       => $state,
			'checked_at'  => $cache['checked_at'],
			'data'        => $cache['data'],
			'error'       => $cache['error'],
			'retry_after' => $cache['retry_after'],
		);
	}

	private function status( $response ) {
		return is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
	}

	private function json( $response ) {
		return json_decode( wp_remote_retrieve_body( $response ), true );
	}

	private function request( $method, $path, array $headers = array(), $body = null ) {
		$url  = self::library_url() . self::API_PATH . $this->product->slug . $path;
		$args = array(
			'method'              => $method,
			'timeout'             => 10,
			'headers'             => array_merge( array( 'Accept' => 'application/json' ), $headers ),
			// WordPress's default user agent carries the site's address; the
			// library needs nothing about the site.
			'user-agent'          => $this->product->slug . '/' . $this->product->version . ' dotcamp-library-client/' . DOTCAMP_LIBRARY_CLIENT_VERSION,
			'limit_response_size' => 5 * MB_IN_BYTES,
		);
		if ( null !== $body ) {
			$args['body'] = $body;
		}

		return self::with_library_host(
			function () use ( $url, $args ) {
				return wp_safe_remote_request( $url, $args );
			}
		);
	}

	/**
	 * Runs $request (an HTTP call to the library site) so that it also works
	 * against a library on this machine during development.
	 *
	 * wp_safe_remote_*() (and download_url(), which uses it) refuse hosts
	 * that resolve to this machine. That is right on a live site, and it also
	 * blocks a library running on a Local site. A local or development
	 * install may reach the library host; nothing else changes.
	 *
	 * @param callable $request Makes the request and returns its result.
	 * @return mixed What $request returned.
	 */
	public static function with_library_host( callable $request ) {
		$host       = wp_parse_url( self::library_url(), PHP_URL_HOST );
		$allow_host = function ( $is_external, $request_host ) use ( $host ) {
			return $is_external || $request_host === $host;
		};
		$is_dev     = in_array( wp_get_environment_type(), array( 'local', 'development' ), true );

		if ( $is_dev ) {
			add_filter( 'http_request_host_is_external', $allow_host, 10, 2 );
		}

		$result = call_user_func( $request );

		if ( $is_dev ) {
			remove_filter( 'http_request_host_is_external', $allow_host, 10 );
		}

		return $result;
	}

	/**
	 * Keeps only the fields the library uses, with the types it expects
	 * (API v1).
	 *
	 * @param mixed $body Decoded JSON.
	 * @return array|null Null when this is not a v1 index.
	 */
	private function validate_index( $body ) {
		if ( ! is_array( $body ) || ! isset( $body['apiVersion'], $body['patterns'] ) || 1 !== (int) $body['apiVersion'] || ! is_array( $body['patterns'] ) ) {
			return null;
		}

		$patterns = array();
		foreach ( $body['patterns'] as $pattern ) {
			if ( ! is_array( $pattern ) || ! isset( $pattern['slug'] ) || ! is_string( $pattern['slug'] ) ) {
				continue;
			}

			$min_version = $this->string_field( $pattern, 'minVersion' );

			$patterns[] = array(
				'slug'        => sanitize_title( $pattern['slug'] ),
				'title'       => sanitize_text_field( $this->string_field( $pattern, 'title' ) ),
				'description' => sanitize_text_field( wp_strip_all_tags( $this->string_field( $pattern, 'description' ) ) ),
				'categories'  => $this->slugs( isset( $pattern['categories'] ) ? $pattern['categories'] : array() ),
				'pro'         => ! empty( $pattern['pro'] ),
				'minVersion'  => preg_match( '/^\d+(\.\d+)*$/', $min_version ) ? $min_version : '',
				'thumbnail'   => esc_url_raw( $this->string_field( $pattern, 'thumbnail' ) ),
				'modified'    => sanitize_text_field( $this->string_field( $pattern, 'modified' ) ),
			);
		}

		$categories = array();
		foreach ( isset( $body['categories'] ) && is_array( $body['categories'] ) ? $body['categories'] : array() as $category ) {
			if ( ! is_array( $category ) || ! isset( $category['slug'] ) || ! is_string( $category['slug'] ) ) {
				continue;
			}
			$categories[] = array(
				'slug'  => sanitize_key( $category['slug'] ),
				'label' => sanitize_text_field( $this->string_field( $category, 'label' ) ),
			);
		}

		return array(
			'updated'    => sanitize_text_field( $this->string_field( $body, 'updated' ) ),
			'categories' => $categories,
			'patterns'   => $patterns,
		);
	}

	/**
	 * The markup kept as it came, by slug: Sanitizer cleans it for each
	 * response, so a better sanitizer in a library update also covers what
	 * is stored.
	 *
	 * @param mixed $body Decoded JSON.
	 * @return array<string, string>|null Null when this is not a v1 answer.
	 */
	private function validate_contents( $body ) {
		if ( ! is_array( $body ) || ! isset( $body['apiVersion'], $body['patterns'] ) || 1 !== (int) $body['apiVersion'] || ! is_array( $body['patterns'] ) ) {
			return null;
		}

		$contents = array();
		foreach ( $body['patterns'] as $pattern ) {
			if ( is_array( $pattern ) && isset( $pattern['slug'], $pattern['content'] ) && is_string( $pattern['slug'] ) && is_string( $pattern['content'] ) ) {
				$contents[ sanitize_title( $pattern['slug'] ) ] = $pattern['content'];
			}
		}

		return $contents;
	}

	private function string_field( array $source, $key ) {
		return isset( $source[ $key ] ) && is_scalar( $source[ $key ] ) ? (string) $source[ $key ] : '';
	}

	private function slugs( $list ) {
		if ( ! is_array( $list ) ) {
			return array();
		}

		return array_values(
			array_filter(
				array_map(
					function ( $slug ) {
						return is_string( $slug ) ? sanitize_key( $slug ) : '';
					},
					$list
				)
			)
		);
	}

	private function read_cache() {
		$stored = get_option( $this->option_name() );

		return wp_parse_args(
			is_array( $stored ) ? $stored : array(),
			array(
				'data'         => null,
				'etag'         => '',
				'checked_at'   => 0,
				'failures'     => 0,
				'retry_after'  => 0,
				'attempted_at' => 0,
				'error'        => '',
			)
		);
	}

	private function write_cache( array $cache ) {
		// Not autoloaded: only the library routes need it.
		update_option( $this->option_name(), $cache, false );
	}
}
