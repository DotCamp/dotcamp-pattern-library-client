<?php
/**
 * The library on this site: the products that registered and the hooks that
 * serve them. Only the newest copy's Library exists (see load.php).
 *
 * How a plugin joins, from anywhere in its main file:
 *
 *     add_action( 'dotcamp_library_register', function ( $library ) {
 *         $library->register_product( array(
 *             'slug'             => 'tableberg',
 *             'label'            => 'Tableberg',
 *             'version'          => TABLEBERG_VERSION,
 *             'block_namespaces' => array( 'tableberg' ),
 *             'raw_html_blocks'  => array( 'tableberg/custom-html' => 'content' ),
 *             'pro_active'       => function () { return (bool) apply_filters( 'tableberg/is_pro_runtime_active', false ); },
 *             'license_key'      => function () { return (string) apply_filters( 'tableberg/pattern_library_license_key', '' ); },
 *         ) );
 *     } );
 *
 * An action instead of a function call, so the plugin does not care which
 * copy won or whether the library loaded yet. This is the contract between
 * the library and every released plugin: fields may be added, never removed
 * or changed in meaning (see docs/DECISIONS.md, "Compatibility").
 *
 * @package DotCamp\LibraryClient
 */

namespace DotCamp\LibraryClient;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Library {

	/** @var Library|null */
	private static $instance;

	/** @var array<string, Product> Keyed by slug. */
	private $products = array();

	/** @var bool */
	private $registration_done = false;

	/**
	 * @return Library
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function boot() {
		// Early on init: REST routes and editor assets come later and need
		// the products.
		add_action( 'init', array( $this, 'collect_products' ), 1 );

		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes() {
		// Normally done on init already; it runs once, so this only matters
		// if something fired rest_api_init early.
		$this->collect_products();

		( new Rest_Controller( $this ) )->register_routes();
	}

	/**
	 * Asks every plugin to register. Runs once.
	 */
	public function collect_products() {
		if ( $this->registration_done ) {
			return;
		}

		/**
		 * Plugins register their product here.
		 *
		 * @param Library $library
		 */
		do_action( 'dotcamp_library_register', $this );

		$this->registration_done = true;
	}

	/**
	 * Adds a product. Called from the dotcamp_library_register action.
	 *
	 * @param array $args {
	 *     @type string        $slug             Required. Product slug on the library site.
	 *     @type string        $label            Required. Name shown to users.
	 *     @type string        $version          Required. Installed plugin version.
	 *     @type string[]      $block_namespaces Block namespaces patterns may use. Default: the slug.
	 *     @type array         $raw_html_blocks  Block name => attribute that holds raw HTML.
	 *     @type callable|bool $pro_active       Whether the pro add-on is active. Default false.
	 *     @type callable      $license_key      Returns the pro license key or ''.
	 * }
	 * @return bool False when the arguments are not usable.
	 */
	public function register_product( array $args ) {
		$product = Product::from_args( $args );

		if ( null === $product ) {
			_doing_it_wrong( __METHOD__, 'A product needs a slug, a label and a version.', DOTCAMP_LIBRARY_CLIENT_VERSION );
			return false;
		}

		$this->products[ $product->slug ] = $product;

		return true;
	}

	/**
	 * @return array<string, Product>
	 */
	public function products() {
		return $this->products;
	}

	/**
	 * @param string $slug
	 * @return Product|null
	 */
	public function product( $slug ) {
		return isset( $this->products[ $slug ] ) ? $this->products[ $slug ] : null;
	}
}
