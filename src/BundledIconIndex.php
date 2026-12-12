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
	public const VERSION = 1;

	/** Collection slug.
	 *
	 * @var string
	 */
	private $slug;

	/** Ordered variant => stem => label entries.
	 *
	 * @var array
	 */
	private $items;

	/** Noncanonical saved aliases whose suffix differs from the current name.
	 *
	 * @var array
	 */
	private $aliases;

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
		if ( self::VERSION !== ( $data['version'] ?? null ) || ( $data['slug'] ?? null ) !== $slug || ! is_array( $data['items'] ?? null ) || ! is_array( $data['aliases'] ?? null ) ) {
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
		$this->digest  = hash( 'crc32b', $json );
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
			foreach ( $group as $stem => $label ) {
				if ( ! is_string( $label ) || ! preg_match( '/^[a-z0-9][a-z0-9_-]*$/D', (string) $stem ) ) {
					return null;
				}
				$path = $directory . $stem . '.svg';
				$name = $prefix . $stem . $suffix;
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
		if ( null === $this->items || ( $columns['index'] ?? null ) !== $this->digest ) {
			return null;
		}
		$count = array_sum( array_map( 'count', $this->items ) );
		if ( ! is_array( $columns['sets'] ?? null ) || ! is_array( $columns['categories'] ?? null ) || count( $columns['categories'] ) !== $count ||
			! is_array( $columns['keywords'] ?? null ) || count( $columns['keywords'] ) !== $count ||
			! is_string( $columns['sha256'] ?? null ) || strlen( $columns['sha256'] ) !== $count * 64 || 1 !== preg_match( '/^[a-f0-9]+$/D', $columns['sha256'] ) ) {
			return null;
		}
		return $this->rows( $this->items, $columns );
	}
}
