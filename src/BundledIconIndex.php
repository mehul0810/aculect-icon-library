<?php
/**
 * Shared production index for picker rows, saved names and full manifests.
 *
 * @package IconLibrary
 */

namespace IconLibrary;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Keeps one ordered lookup per bundled family; no SVG reads are needed here. */
final class BundledIconIndex {
	public const VERSION = 2;

	/** Collection slug.
	 *
	 * @var string
	 */
	private $slug;

	/** Ordered variant => stem => location and label entries.
	 *
	 * @var array
	 */
	private $items;

	/** Noncanonical saved aliases whose suffix differs from the current name.
	 *
	 * @var array
	 */
	private $aliases;

	/** Legacy artwork files without a picker row.
	 *
	 * @var array
	 */
	private $legacy;

	/** Identifies the generated manifest/index pair, not an artwork checksum.
	 *
	 * @var string
	 */
	private $digest;

	/**
	 * Read a generated index without loading the manifest or artwork.
	 *
	 * @param string $slug Family slug.
	 * @param string $json Generated index bytes.
	 */
	public function __construct( $slug, $json ) {
		$data = json_decode( $json, true, 5 );
		if ( self::VERSION !== ( $data['version'] ?? null ) || ( $data['slug'] ?? null ) !== $slug || ! is_array( $data['items'] ?? null ) || ! is_array( $data['aliases'] ?? null ) || ! is_array( $data['legacy'] ?? null ) ) {
			return;
		}
		foreach ( $data['items'] as $variant => $group ) {
			if ( ! is_string( $variant ) || ! is_array( $group ) || ! preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $variant ) ) {
				return;
			}
		}
		$this->slug    = $slug;
		$this->items   = $data['items'];
		$this->aliases = $data['aliases'];
		$this->legacy  = $data['legacy'];
		$this->digest  = hash( 'crc32b', $json );
	}

	/**
	 * Test the binding on either the pack header or the compact manifest.
	 *
	 * @param mixed $digest Catalog digest.
	 * @return bool
	 */
	public function matches( $digest ) {
		return null !== $this->digest && $digest === $this->digest;
	}

	/**
	 * Resolve a complete key without scanning any other rows or SVGs.
	 *
	 * @param string $path Validated, exact relative SVG path.
	 * @return array|null Offset and length relative to the SVG array.
	 */
	public function location( $path ) {
		$record = $this->legacy[ $path ] ?? null;
		if ( null === $record ) {
			$parts = explode( '/', substr( $path, 0, -4 ), 2 );
			if ( ! isset( $parts[1] ) ) {
				return null;
			}
			$record = $this->items[ $parts[0] ][ $parts[1] ] ?? null;
		}
		if ( ! is_string( $record ) || ! preg_match( '/^[0-9a-f]{12}/', $record ) ) {
			return null;
		}
		return array( hexdec( substr( $record, 0, 7 ) ), hexdec( substr( $record, 7, 5 ) ) );
	}

	/**
	 * Expand just the fields the caller needs. The packager verifies the
	 * stem-variant convention against every original icon before shipping.
	 *
	 * @param array      $items   Ordered variants, stems and labels.
	 * @param array|null $columns Optional full-manifest fields.
	 * @return array|null
	 */
	private function rows( $items, $columns = null ) {
		$rows   = array();
		$prefix = $this->slug . '/';
		foreach ( $items as $variant => $group ) {
			$directory = $variant . '/';
			$suffix    = '-' . $variant;
			foreach ( $group as $stem => $record ) {
				if ( ! is_string( $record ) || strlen( $record ) <= ArtworkPack::LOCATION_BYTES || ! preg_match( '/^[a-z0-9][a-z0-9_-]*$/D', (string) $stem ) ) {
					return null;
				}
				$label = substr( $record, ArtworkPack::LOCATION_BYTES );
				$path  = $directory . $stem . '.svg';
				$name  = $prefix . $stem . $suffix;
				if ( null === $columns ) {
					$rows[] = array( $name, $label, $variant, $path );
					continue;
				}
				$i        = count( $rows );
				$category = $columns['categories'][ $i ] ?? null;
				if ( ! is_int( $category ) || ! is_array( $columns['sets'][ $category ] ?? null ) || ! array_key_exists( $i, $columns['keywords'] ) ||
					( null !== $columns['keywords'][ $i ] && ! is_array( $columns['keywords'][ $i ] ) ) ) {
					return null;
				}
				$rows[] = array(
					'id'           => $prefix . $directory . $stem,
					'coreIconName' => $name,
					'label'        => $label,
					'variant'      => $variant,
					'categories'   => $columns['sets'][ $category ],
					'keywords'     => $columns['keywords'][ $i ] ?? explode( '-', (string) $stem ),
					'path'         => $path,
					'sha256'       => substr( $columns['sha256'], $i * 64, 64 ),
				);
			}
		}
		return $rows;
	}

	/**
	 * Resolve one row without scanning the collection or loading search data.
	 * The caller verifies the complete namespace and alias via IconNameIndex.
	 *
	 * @param string $name Saved icon name.
	 * @return array|null
	 */
	public function saved_row( $name ) {
		$separator = strpos( $name, '/' );
		if ( null === $this->items || false === $separator ) {
			return null;
		}
		$suffix = $this->aliases[ $name ] ?? substr( $name, $separator + 1 );
		if ( ! is_string( $suffix ) ) {
			return null;
		}
		foreach ( $this->items as $variant => $group ) {
			$offset = -strlen( $variant ) - 1;
			if ( substr( $suffix, $offset ) === '-' . $variant ) {
				$stem = substr( $suffix, 0, $offset );
				if ( isset( $group[ $stem ] ) ) {
					return $this->rows( array( $variant => array( $stem => $group[ $stem ] ) ) )[0] ?? null;
				}
			}
		}
		return null;
	}

	/**
	 * Recreate the same ordered picker rows used in a source install.
	 *
	 * @return array|null
	 */
	public function picker_rows() {
		return null === $this->items ? null : $this->rows( $this->items );
	}

	/**
	 * Restore the source schema before caching or applying manifest filters.
	 *
	 * @param array $columns Manifest-only fields in index order.
	 * @return array|null
	 */
	public function manifest_icons( $columns ) {
		if ( ! $this->matches( $columns['index'] ?? null ) ) {
			return null;
		}
		$count = array_sum( array_map( 'count', $this->items ) );
		if ( ! is_array( $columns['sets'] ?? null ) || ! is_array( $columns['categories'] ?? null ) || count( $columns['categories'] ) !== $count ||
			! is_array( $columns['keywords'] ?? null ) || count( $columns['keywords'] ) !== $count ||
			! is_string( $columns['sha256'] ?? null ) || strlen( $columns['sha256'] ) !== 4 * (int) ceil( $count * 32 / 3 ) ) {
			return null;
		}
		$hashes = base64_decode( $columns['sha256'], true );
		if ( false === $hashes || strlen( $hashes ) !== $count * 32 || base64_encode( $hashes ) !== $columns['sha256'] ) {
			return null;
		}
		$columns['sha256'] = bin2hex( $hashes );
		return $this->rows( $this->items, $columns );
	}
}
