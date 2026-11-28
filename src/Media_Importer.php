<?php
/**
 * Copies the images a pattern uses into this site's media library when the
 * pattern is inserted, and points the pattern at the copies.
 *
 * Without it a pattern's images stay on the library site: the post would
 * load them from blockslibrary.com forever (and break if they ever move),
 * and ids such as `"imgID":323` would name an attachment of the library
 * site, which here is some other image or none at all.
 *
 * Steps for one pattern:
 *
 * 1. Find image URLs on the library's host (blockslibrary.com, or the host
 *    in DOTCAMP_LIBRARY_URL), in every attribute string and in the HTML.
 *    Nothing from any other host is downloaded.
 * 2. For each URL: reuse the attachment made for it before (attachment
 *    meta _dotcamp_library_source holds the URL it came from), or download
 *    it with download_url() and add it with media_handle_sideload(), which
 *    checks that the file really is an allowed image type.
 * 3. Replace the URLs everywhere. Where an attribute holds exactly such a
 *    URL, its sibling id attribute (id, imgID, mediaId, ...) gets the new
 *    attachment id, and `wp-image-{old id}` classes in the HTML follow.
 *
 * An image that cannot be copied keeps its library URL, so a failed
 * download never blocks the insert. Users who may not upload files get the
 * pattern unchanged.
 *
 * @package DotCamp\LibraryClient
 */

namespace DotCamp\LibraryClient;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Media_Importer {

	/** Attachment meta: the library URL an attachment was copied from. */
	const SOURCE_META = '_dotcamp_library_source';

	/** At most this many images are copied for one pattern. */
	const MAX_IMAGES = 30;

	/** Seconds per download. */
	const TIMEOUT = 30;

	/** @var string[] Hosts images may be copied from. */
	private $hosts;

	/** @var array<string, array{id: int, url: string}> Library URL => copy on this site. */
	private $copies = array();

	/** @var array<int, int> Library attachment id => id of the copy here. */
	private $ids = array();

	/** @var array{copied: int, reused: int, failed: int} */
	private $stats = array(
		'copied' => 0,
		'reused' => 0,
		'failed' => 0,
	);

	public function __construct() {
		$hosts = array( wp_parse_url( Client::library_url(), PHP_URL_HOST ) );

		/**
		 * Hosts pattern images may be copied from. Add a CDN host here if the
		 * library site serves its uploads from one.
		 *
		 * @param string[] $hosts Default: the library site's host.
		 */
		$this->hosts = array_values( array_filter( (array) apply_filters( 'dotcamp_library_media_hosts', $hosts ) ) );
	}

	/**
	 * @param string $content Sanitized block markup.
	 * @return array{content: string, images: array{copied: int, reused: int, failed: int}}
	 */
	public function import( $content ) {
		$urls = array_slice( $this->find_urls( $content ), 0, self::MAX_IMAGES );

		if ( empty( $urls ) || ! current_user_can( 'upload_files' ) ) {
			return array(
				'content' => $content,
				'images'  => $this->stats,
			);
		}

		foreach ( $urls as $url ) {
			$copy = $this->copy_of( $url );
			if ( null !== $copy ) {
				$this->copies[ $url ] = $copy;
			}
		}

		if ( empty( $this->copies ) ) {
			return array(
				'content' => $content,
				'images'  => $this->stats,
			);
		}

		$blocks = array();
		foreach ( parse_blocks( $content ) as $block ) {
			$blocks[] = $this->replace_in_block( $block );
		}
		// Ids are known only after every block was walked, so the
		// wp-image-{id} classes are fixed in a second pass.
		$blocks = array_map( array( $this, 'replace_image_classes' ), $blocks );

		return array(
			'content' => serialize_blocks( $blocks ),
			'images'  => $this->stats,
		);
	}

	/**
	 * Image URLs on an allowed host, each once, in the order they appear.
	 * Block comments hold attributes as JSON, where "/" may be written "\/",
	 * so the content is searched as it is and with slashes unescaped.
	 *
	 * @param string $content
	 * @return string[]
	 */
	private function find_urls( $content ) {
		if ( empty( $this->hosts ) ) {
			return array();
		}

		$hosts   = implode( '|', array_map( 'preg_quote', $this->hosts, array_fill( 0, count( $this->hosts ), '#' ) ) );
		$pattern = '#https?://(?:' . $hosts . ')/[^\s"\'<>()\\\\]+?\.(?:jpe?g|png|gif|webp|avif)(?=[\s"\'<>()?\\\\]|$)#i';

		preg_match_all( $pattern, str_replace( '\\/', '/', $content ), $matches );

		return array_values( array_unique( $matches[0] ) );
	}

	/**
	 * The attachment here for a library image: one made earlier, or a new
	 * copy. Null when it cannot be copied.
	 *
	 * @param string $url
	 * @return array{id: int, url: string}|null
	 */
	private function copy_of( $url ) {
		$existing = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => self::SOURCE_META,
				'meta_value'     => $url,
				'no_found_rows'  => true,
			)
		);
		if ( $existing && wp_get_attachment_url( $existing[0] ) ) {
			++$this->stats['reused'];
			return array(
				'id'  => (int) $existing[0],
				'url' => wp_get_attachment_url( $existing[0] ),
			);
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$file = Client::with_library_host(
			function () use ( $url ) {
				return download_url( $url, self::TIMEOUT );
			}
		);
		if ( is_wp_error( $file ) ) {
			++$this->stats['failed'];
			return null;
		}

		// media_handle_sideload() moves the file into uploads and checks its
		// real type against the allowed image types, whatever the name says.
		$id = media_handle_sideload(
			array(
				'name'     => sanitize_file_name( wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ),
				'tmp_name' => $file,
			),
			0
		);
		if ( is_wp_error( $id ) ) {
			if ( file_exists( $file ) ) {
				wp_delete_file( $file );
			}
			++$this->stats['failed'];
			return null;
		}

		update_post_meta( $id, self::SOURCE_META, $url );
		++$this->stats['copied'];

		return array(
			'id'  => (int) $id,
			'url' => wp_get_attachment_url( $id ),
		);
	}

	/**
	 * @param array $block Parsed block.
	 * @return array
	 */
	private function replace_in_block( array $block ) {
		// core/image and similar blocks keep the URL only in their HTML
		// (<img src="..." class="wp-image-323">) and the id as an attribute,
		// so the two are not next to each other in the attributes. When the
		// HTML shows exactly one copied image and the class names the id,
		// that id belongs to that image.
		if ( is_array( $block['attrs'] ) && isset( $block['attrs']['id'] ) && is_int( $block['attrs']['id'] ) ) {
			$old   = $block['attrs']['id'];
			$found = array();
			foreach ( $this->copies as $from => $copy ) {
				if ( strpos( $block['innerHTML'], $from ) !== false ) {
					$found[] = $copy;
				}
			}
			if ( 1 === count( $found ) && preg_match( '/\bwp-image-' . $old . '\b/', $block['innerHTML'] ) ) {
				$this->ids[ $old ]     = $found[0]['id'];
				$block['attrs']['id'] = $found[0]['id'];
			}
		}

		if ( is_array( $block['attrs'] ) ) {
			$block['attrs'] = $this->replace_in_value( $block['attrs'] );
		}

		foreach ( $block['innerContent'] as $index => $chunk ) {
			if ( is_string( $chunk ) ) {
				$block['innerContent'][ $index ] = $this->replace_urls( $chunk );
			}
		}
		$block['innerHTML'] = $this->replace_urls( $block['innerHTML'] );

		foreach ( $block['innerBlocks'] as $index => $inner ) {
			$block['innerBlocks'][ $index ] = $this->replace_in_block( $inner );
		}

		return $block;
	}

	/**
	 * Replaces URLs in all strings of an attribute value. In an array that
	 * holds a copied image's URL as a whole value, the id attributes next to
	 * it ({"url":"...","id":323}, {"imgURL":"...","imgID":323}) become the
	 * copy's id.
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	private function replace_in_value( $value ) {
		if ( is_string( $value ) ) {
			return $this->replace_urls( $value );
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}

		$copy = null;
		foreach ( $value as $key => $child ) {
			if ( is_string( $child ) && isset( $this->copies[ $child ] ) ) {
				$copy = $this->copies[ $child ];
			}
			$value[ $key ] = $this->replace_in_value( $child );
		}

		if ( null !== $copy ) {
			foreach ( $value as $key => $child ) {
				if ( is_string( $key ) && is_int( $child ) && preg_match( '/^(id|.*(Id|ID))$/', $key ) ) {
					if ( $child > 0 ) {
						$this->ids[ $child ] = $copy['id'];
					}
					$value[ $key ] = $copy['id'];
				}
			}
		}

		return $value;
	}

	/**
	 * @param string $text
	 * @return string
	 */
	private function replace_urls( $text ) {
		foreach ( $this->copies as $from => $copy ) {
			$text = str_replace( $from, $copy['url'], $text );
		}

		return $text;
	}

	/**
	 * `wp-image-323` (core/image and friends) to `wp-image-{new id}`.
	 *
	 * @param array $block Parsed block.
	 * @return array
	 */
	private function replace_image_classes( array $block ) {
		if ( $this->ids ) {
			$swap = function ( $html ) {
				return preg_replace_callback(
					'/\bwp-image-(\d+)\b/',
					function ( $match ) {
						$old = (int) $match[1];
						return isset( $this->ids[ $old ] ) ? 'wp-image-' . $this->ids[ $old ] : $match[0];
					},
					$html
				);
			};

			foreach ( $block['innerContent'] as $index => $chunk ) {
				if ( is_string( $chunk ) ) {
					$block['innerContent'][ $index ] = $swap( $chunk );
				}
			}
			$block['innerHTML'] = $swap( $block['innerHTML'] );
		}

		$block['innerBlocks'] = array_map( array( $this, 'replace_image_classes' ), $block['innerBlocks'] );

		return $block;
	}
}
