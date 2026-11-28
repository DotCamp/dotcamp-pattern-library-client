<?php
/**
 * The library routes for the editor. Both are called only while the library
 * is open, so the library site is never contacted on a normal page load.
 *
 * - `GET /dotcamp-library/v1/{product}/index`: the index, with what this
 *   site can use:
 *   - `locked`: a pro pattern while the product's pro add-on is not active.
 *     Shown with its thumbnail only, since the pro blocks it uses are not
 *     registered.
 *   - `needsUpdate`: made with a newer plugin version than the one installed.
 * - `GET /dotcamp-library/v1/{product}/content?slugs=a,b`: sanitized markup
 *   for the patterns the grid is showing (see Sanitizer). Locked and
 *   needs-update patterns, and patterns that could not be loaded, are left
 *   out.
 * - `POST /dotcamp-library/v1/{product}/import` `{ "slug": "a" }`: the markup
 *   to insert, with the pattern's images copied into this site's media
 *   library (see Media_Importer). Called when someone picks a pattern.
 *
 * {product} is the slug a plugin registered (Library::register_product()).
 * An unknown one answers 404.
 *
 * Moved here from Tableberg (Tableberg\PatternLibrary\RestController,
 * routes tableberg/v1/library and tableberg/v1/library/content).
 *
 * @package DotCamp\LibraryClient
 */

namespace DotCamp\LibraryClient;

use WP_Error;
use WP_REST_Request;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Rest_Controller {

	const NAMESPACE_V1 = 'dotcamp-library/v1';

	/** Slugs per content request: a page or two of the grid. */
	const MAX_SLUGS = 50;

	/** @var Library */
	private $library;

	public function __construct( Library $library ) {
		$this->library = $library;
	}

	public function register_routes() {
		$product_arg = array(
			'type'     => 'string',
			'required' => true,
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/(?P<product>[a-z0-9_-]+)/index',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_index' ),
				'permission_callback' => array( $this, 'can_edit' ),
				'args'                => array(
					'product' => $product_arg,
					'refresh' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/(?P<product>[a-z0-9_-]+)/content',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_content' ),
				'permission_callback' => array( $this, 'can_edit' ),
				'args'                => array(
					'product' => $product_arg,
					'slugs'   => array(
						'type'     => 'array',
						'items'    => array( 'type' => 'string' ),
						'required' => true,
						'maxItems' => self::MAX_SLUGS,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/(?P<product>[a-z0-9_-]+)/import',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'import' ),
				'permission_callback' => array( $this, 'can_edit' ),
				'args'                => array(
					'product' => $product_arg,
					'slug'    => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * @return bool
	 */
	public function can_edit() {
		return current_user_can( 'edit_posts' );
	}

	/**
	 * @param WP_REST_Request $request
	 * @return \WP_REST_Response|WP_Error
	 */
	public function get_index( WP_REST_Request $request ) {
		$product = $this->library->product( $request['product'] );
		if ( null === $product ) {
			return $this->unknown_product();
		}

		$index = ( new Client( $product ) )->get_index( (bool) $request['refresh'] );
		$data  = $index['data'];

		$patterns = array();
		foreach ( $data ? $data['patterns'] : array() as $pattern ) {
			$patterns[] = $this->with_flags( $product, $pattern );
		}

		$response = array(
			'state'      => $index['state'],
			'checkedAt'  => $index['checked_at'] ? gmdate( 'c', $index['checked_at'] ) : null,
			'proActive'  => $product->is_pro_active(),
			'updated'    => $data ? $data['updated'] : null,
			'categories' => $data ? $data['categories'] : array(),
			'patterns'   => $patterns,
		);

		// Why the library could not be reached, for whoever can fix it.
		if ( current_user_can( 'manage_options' ) && '' !== $index['error'] ) {
			$response['error']   = $index['error'];
			$response['retryAt'] = $index['retry_after'] ? gmdate( 'c', $index['retry_after'] ) : null;
		}

		return rest_ensure_response( $response );
	}

	/**
	 * @param WP_REST_Request $request
	 * @return \WP_REST_Response|WP_Error
	 */
	public function get_content( WP_REST_Request $request ) {
		$product = $this->library->product( $request['product'] );
		if ( null === $product ) {
			return $this->unknown_product();
		}

		$client    = new Client( $product );
		$usable    = $this->usable_patterns( $product, $client, (array) $request['slugs'] );
		$loaded    = $client->get_contents( $usable );
		$sanitizer = new Sanitizer( $product, current_user_can( 'unfiltered_html' ) );

		$patterns = array();
		foreach ( $loaded['contents'] as $slug => $content ) {
			$content = $sanitizer->sanitize( $content );
			if ( '' !== $content ) {
				$patterns[] = array(
					'slug'    => $slug,
					'content' => $content,
				);
			}
		}

		return rest_ensure_response(
			array(
				'patterns'        => $patterns,
				'licenseRejected' => $loaded['license_rejected'],
			)
		);
	}

	/**
	 * The pattern's markup, ready to insert: sanitized, with its images
	 * copied into this site's media library where possible.
	 *
	 * @param WP_REST_Request $request
	 * @return \WP_REST_Response|WP_Error
	 */
	public function import( WP_REST_Request $request ) {
		$product = $this->library->product( $request['product'] );
		if ( null === $product ) {
			return $this->unknown_product();
		}

		$slug    = sanitize_title( $request['slug'] );
		$client  = new Client( $product );
		$usable  = $this->usable_patterns( $product, $client, array( $slug ) );
		$content = $usable ? $client->get_contents( $usable )['contents'] : array();
		$content = isset( $content[ $slug ] ) ? ( new Sanitizer( $product, current_user_can( 'unfiltered_html' ) ) )->sanitize( $content[ $slug ] ) : '';

		if ( '' === $content ) {
			return new WP_Error( 'dotcamp_library_pattern_unavailable', 'This pattern cannot be inserted on this site.', array( 'status' => 404 ) );
		}

		$imported = ( new Media_Importer() )->import( $content );

		return rest_ensure_response(
			array(
				'slug'    => $slug,
				'content' => $imported['content'],
				'images'  => $imported['images'],
			)
		);
	}

	/**
	 * Index entries for the given slugs that this site can use: not locked,
	 * not made for a newer plugin version.
	 *
	 * @param Product  $product
	 * @param Client   $client
	 * @param string[] $slugs
	 * @return array[]
	 */
	private function usable_patterns( Product $product, Client $client, array $slugs ) {
		$data   = $client->get_index()['data'];
		$wanted = array_flip( array_map( 'sanitize_title', $slugs ) );
		$usable = array();

		foreach ( $data ? $data['patterns'] : array() as $pattern ) {
			$pattern = $this->with_flags( $product, $pattern );
			if ( isset( $wanted[ $pattern['slug'] ] ) && ! $pattern['locked'] && ! $pattern['needsUpdate'] ) {
				$usable[] = $pattern;
			}
		}

		return $usable;
	}

	private function with_flags( Product $product, array $pattern ) {
		$pattern['locked']      = $pattern['pro'] && ! $product->is_pro_active();
		$pattern['needsUpdate'] = '' !== $pattern['minVersion'] && version_compare( $product->version, $pattern['minVersion'], '<' );

		return $pattern;
	}

	private function unknown_product() {
		return new WP_Error( 'dotcamp_library_unknown_product', 'No plugin on this site registered this product.', array( 'status' => 404 ) );
	}
}
