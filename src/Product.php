<?php
/**
 * One DotCamp plugin that uses the library, as it registered itself.
 *
 * @package DotCamp\LibraryClient
 */

namespace DotCamp\LibraryClient;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Product {

	/** @var string Slug on the library site, e.g. "tableberg". Also in our REST routes. */
	public $slug;

	/** @var string Name shown on the tab and the button, e.g. "Tableberg". */
	public $label;

	/** @var string Installed version, compared with each pattern's minVersion. */
	public $version;

	/** @var string[] Block namespaces this product's patterns may use, e.g. [ "tableberg" ]. */
	public $block_namespaces;

	/**
	 * @var array<string, string> Blocks that hold raw HTML in one attribute,
	 *                            e.g. [ "tableberg/custom-html" => "content" ].
	 *                            Kept only for users with unfiltered_html.
	 */
	public $raw_html_blocks;

	/** @var string Where "Upgrade to Pro" on a locked pattern leads; '' shows no link. */
	public $upgrade_url;

	/** @var string Image for the header button when this is the only product; '' for the default icon. */
	public $icon_url;

	/** @var callable|bool Whether the pro add-on is active (pro patterns unlocked). */
	private $pro_active;

	/** @var callable|null Returns the pro license key, or '' when there is none. */
	private $license_key;

	/**
	 * Builds a product from what a plugin passed to Library::register_product().
	 *
	 * @param array $args See Library::register_product().
	 * @return Product|null Null when a required field is missing or wrong.
	 */
	public static function from_args( array $args ) {
		$slug    = isset( $args['slug'] ) ? sanitize_key( $args['slug'] ) : '';
		$label   = isset( $args['label'] ) && is_string( $args['label'] ) ? trim( $args['label'] ) : '';
		$version = isset( $args['version'] ) && is_scalar( $args['version'] ) ? (string) $args['version'] : '';

		if ( '' === $slug || '' === $label || ! preg_match( '/^\d+(\.\d+)*/', $version ) ) {
			return null;
		}

		$product          = new self();
		$product->slug    = $slug;
		$product->label   = $label;
		$product->version = $version;

		$namespaces                = isset( $args['block_namespaces'] ) ? (array) $args['block_namespaces'] : array( $slug );
		$product->block_namespaces = array_values( array_filter( array_map( 'sanitize_key', $namespaces ) ) );

		$product->raw_html_blocks = array();
		foreach ( isset( $args['raw_html_blocks'] ) ? (array) $args['raw_html_blocks'] : array() as $block => $attribute ) {
			if ( is_string( $block ) && is_string( $attribute ) ) {
				$product->raw_html_blocks[ $block ] = $attribute;
			}
		}

		$product->upgrade_url = isset( $args['upgrade_url'] ) && is_string( $args['upgrade_url'] ) ? esc_url_raw( $args['upgrade_url'] ) : '';
		$product->icon_url    = isset( $args['icon_url'] ) && is_string( $args['icon_url'] ) ? esc_url_raw( $args['icon_url'] ) : '';

		$product->pro_active  = isset( $args['pro_active'] ) ? $args['pro_active'] : false;
		$product->license_key = isset( $args['license_key'] ) && is_callable( $args['license_key'] ) ? $args['license_key'] : null;

		return $product;
	}

	/**
	 * Asked when needed, not at registration: the pro add-on may load after
	 * the free plugin registered.
	 *
	 * @return bool
	 */
	public function is_pro_active() {
		return is_callable( $this->pro_active ) ? (bool) call_user_func( $this->pro_active ) : (bool) $this->pro_active;
	}

	/**
	 * @return string The license key, or '' when there is none.
	 */
	public function license_key() {
		if ( null === $this->license_key ) {
			return '';
		}

		$key = call_user_func( $this->license_key );

		return is_string( $key ) ? trim( $key ) : '';
	}
}
