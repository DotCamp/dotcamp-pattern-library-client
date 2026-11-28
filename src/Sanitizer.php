<?php
/**
 * Makes a library pattern safe to put into the editor.
 *
 * The markup comes from another site, so it is treated like user input.
 * Running wp_kses_post() over the markup is not enough: blocks such as
 * Tableberg's save nothing but a block comment, and all their text sits in
 * JSON attributes inside that comment, where kses never looks. So the markup
 * is parsed and every block is checked:
 *
 * - Only the product's blocks (its block namespaces) and a short list of
 *   core blocks are kept.
 * - Any attribute string that contains a tag goes through wp_kses_post().
 *   A string without "<" cannot hold a tag, so plain values such as colours
 *   and sizes are left exactly as they are.
 * - `url`, `href` and `src` strings go through esc_url_raw(), which drops
 *   `javascript:` links.
 * - `bindings` are removed: a pattern has no business reading the site's
 *   post meta.
 * - Blocks that hold raw HTML (the product's raw_html_blocks, e.g.
 *   tableberg/custom-html) are kept only for users who may post raw HTML
 *   anyway (`unfiltered_html`), with that one attribute untouched.
 *
 * Moved here from Tableberg (Tableberg\PatternLibrary\PatternSanitizer).
 *
 * @package DotCamp\LibraryClient
 */

namespace DotCamp\LibraryClient;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Sanitizer {

	const CORE_BLOCKS = array(
		'core/paragraph',
		'core/heading',
		'core/list',
		'core/list-item',
		'core/image',
		'core/buttons',
		'core/button',
		'core/group',
		'core/columns',
		'core/column',
		'core/spacer',
		'core/separator',
	);

	const URL_KEYS = array( 'url', 'href', 'src' );

	/** @var Product */
	private $product;

	/** @var bool */
	private $allow_raw_html;

	/** @var string[] */
	private $core_blocks;

	/**
	 * @param Product $product        Whose blocks are allowed.
	 * @param bool    $allow_raw_html Whether the current user may insert raw HTML.
	 */
	public function __construct( Product $product, $allow_raw_html ) {
		$this->product        = $product;
		$this->allow_raw_html = (bool) $allow_raw_html;

		/**
		 * Core blocks a product's patterns may contain.
		 *
		 * @param string[] $blocks
		 * @param string   $product Product slug.
		 */
		$this->core_blocks = (array) apply_filters( 'dotcamp_library_core_blocks', self::CORE_BLOCKS, $product->slug );
	}

	/**
	 * @param string $content Block markup from the library.
	 * @return string Safe block markup; empty when nothing was left.
	 */
	public function sanitize( $content ) {
		$blocks = array();
		foreach ( parse_blocks( $content ) as $block ) {
			$block = $this->sanitize_block( $block );
			if ( null !== $block ) {
				$blocks[] = $block;
			}
		}

		$markup = serialize_blocks( $blocks );

		return '' === trim( $markup ) ? '' : $markup;
	}

	/**
	 * @param array $block A parsed block.
	 * @return array|null Null when the block (with its children) is dropped.
	 */
	private function sanitize_block( array $block ) {
		$name = $block['blockName'];

		// Text between blocks.
		if ( null === $name ) {
			return $this->sanitize_html( $block );
		}

		if ( ! $this->is_allowed( $name ) ) {
			return null;
		}

		$attrs = is_array( $block['attrs'] ) ? $block['attrs'] : array();
		unset( $attrs['bindings'] );

		// Raw HTML is the whole point of such a block; it only reaches users
		// allowed to write raw HTML (checked in is_allowed()).
		$raw_key = isset( $this->product->raw_html_blocks[ $name ] ) ? $this->product->raw_html_blocks[ $name ] : null;
		$raw     = null !== $raw_key && isset( $attrs[ $raw_key ] ) ? $attrs[ $raw_key ] : null;
		$attrs   = $this->sanitize_value( $attrs, '' );
		if ( null !== $raw ) {
			$attrs[ $raw_key ] = $raw;
		}
		$block['attrs'] = $attrs;

		// innerContent holds the HTML pieces with a null where each inner
		// block goes; a dropped inner block takes its null with it.
		$inner_blocks  = array();
		$inner_content = array();
		$index         = 0;
		foreach ( $block['innerContent'] as $chunk ) {
			if ( is_string( $chunk ) ) {
				$inner_content[] = wp_kses_post( $chunk );
				continue;
			}

			$child = isset( $block['innerBlocks'][ $index ] ) ? $this->sanitize_block( $block['innerBlocks'][ $index ] ) : null;
			++$index;
			if ( null !== $child ) {
				$inner_blocks[]  = $child;
				$inner_content[] = null;
			}
		}

		$block['innerBlocks']  = $inner_blocks;
		$block['innerContent'] = $inner_content;
		$block['innerHTML']    = implode( '', array_filter( $inner_content, 'is_string' ) );

		return $block;
	}

	private function sanitize_html( array $block ) {
		$html                  = wp_kses_post( $block['innerHTML'] );
		$block['innerHTML']    = $html;
		$block['innerContent'] = array( $html );

		return $block;
	}

	private function is_allowed( $name ) {
		if ( isset( $this->product->raw_html_blocks[ $name ] ) ) {
			return $this->allow_raw_html;
		}

		foreach ( $this->product->block_namespaces as $namespace ) {
			if ( strpos( $name, $namespace . '/' ) === 0 ) {
				return true;
			}
		}

		return in_array( $name, $this->core_blocks, true );
	}

	/**
	 * @param mixed      $value
	 * @param int|string $key The attribute (or nearest named parent) it sits under.
	 * @return mixed
	 */
	private function sanitize_value( $value, $key ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $child_key => $child ) {
				$value[ $child_key ] = $this->sanitize_value( $child, is_string( $child_key ) ? $child_key : $key );
			}
			return $value;
		}

		if ( ! is_string( $value ) ) {
			return $value;
		}

		if ( in_array( strtolower( (string) $key ), self::URL_KEYS, true ) ) {
			return esc_url_raw( $value );
		}

		if ( strpos( $value, '<' ) !== false ) {
			return wp_kses_post( $value );
		}

		return $value;
	}
}
