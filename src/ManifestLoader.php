<?php
/**
 * Collection manifest loading.
 *
 * @package IconLibrary
 */

namespace IconLibrary;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loads bundled icon collection manifests and SVG files.
 */
class ManifestLoader {
	/**
	 * Base directory for bundled icon collections.
	 *
	 * @var string
	 */
	private $base_dir;

	/**
	 * Production readers, or null for source trees with separate SVG files.
	 *
	 * @var array<string,ArtworkPack|null>
	 */
	private $packs = array();

	/**
	 * In-request manifest cache.
	 *
	 * @var array
	 */
	private $manifests = array();

	/**
	 * Request-local lightweight metadata.
	 *
	 * @var array
	 */
	private $metadata = array();

	/**
	 * Request-local compact Core picker rows.
	 *
	 * @var array<string,array|null>
	 */
	private $picker_rows = array();

	/**
	 * Request-local bundled saved-name indexes.
	 *
	 * @var array<string,array|null>
	 */
	private $saved_indexes = array();

	/**
	 * Ordered shared indexes for production packages only.
	 *
	 * @var array<string,BundledIconIndex|null>
	 */
	private $bundled_indexes = array();

	/**
	 * Drop only the working data for a completed bundled discovery scan.
	 * A filtered manifest must keep its request-specific result. Never evict
	 * another request's copy from a persistent object cache.
	 *
	 * @param string $slug Scanned family.
	 */
	public function release_scan_data( $slug ) {
		if ( ! isset( $this->manifests[ $slug ] ) && ! isset( $this->bundled_indexes[ $slug ] ) ) {
			return;
		}
		// A warm object cache may have supplied the manifest without an index read.
		if ( has_filter( 'icon_library_icon_manifest' ) || ! $this->has_pack( $slug ) ) {
			return;
		}
		unset( $this->manifests[ $slug ], $this->bundled_indexes[ $slug ], $this->packs[ $slug ] );
		if ( ! wp_using_ext_object_cache() ) {
			wp_cache_delete( $this->manifest_cache_key( $slug ), 'icon_library' );
		}
	}

	/**
	 * Separate deterministic package timestamps across plugin upgrades.
	 *
	 * @param string $slug Validated family.
	 * @return string
	 */
	private function manifest_cache_key( $slug ) {
		return 'manifest_' . md5( $this->base_dir ) . '_' . $slug . '_' . ( defined( 'ICON_LIBRARY_VERSION' ) ? ICON_LIBRARY_VERSION : 'dev' );
	}

	/**
	 * Even partial packages must not pick up obsolete loose indexes.
	 *
	 * @param string $slug Validated slug.
	 * @return bool
	 */
	private function has_pack( $slug ) {
		$directory = $this->base_dir . $slug;
		$path      = $directory . '/catalog-index.json';
		return file_exists( $path ) || is_link( $path ) || file_exists( $directory . '/artwork.json' ) || is_link( $directory . '/artwork.json' );
	}

	/**
	 * Source checkouts still use the separate generated indexes.
	 *
	 * @param string $slug Validated slug.
	 * @return BundledIconIndex|null
	 */
	private function bundled_index( $slug ) {
		if ( ! array_key_exists( $slug, $this->bundled_indexes ) ) {
			$directory = $this->base_dir . $slug;
			$path      = $directory . '/catalog-index.json';
			$index     = null;
			if ( $this->has_pack( $slug ) ) {
				$available = ! is_link( $directory ) && ! is_link( $path ) && is_file( $path ) && is_readable( $path );
				$index     = new BundledIconIndex( $slug, $available ? (string) file_get_contents( $path ) : '' );
			}
			$this->bundled_indexes[ $slug ] = $index;
		}
		return $this->bundled_indexes[ $slug ];
	}

	/**
	 * Resolves a saved name from build-time data without hydrating the manifest.
	 *
	 * @param string $slug Collection slug.
	 * @param string $name Saved Core icon name.
	 * @return array|null Null requires the manifest fallback.
	 */
	public function get_saved_icon( $slug, $name ) {
		if ( ! is_string( $slug ) || ! $this->is_valid_slug( $slug ) || ! is_string( $name ) || has_filter( 'icon_library_icon_manifest' ) || has_filter( 'sanitize_key' ) ) {
			return null;
		}

		$index = $this->bundled_index( $slug );
		if ( $index ) {
			$row = $index->saved_row( $name );
			if ( null === $row ) {
				return null;
			}
			$row[] = false;
			$mode  = null;
		} else {
			$source = $this->saved_source_row( $slug, $name );
			if ( null === $source ) {
				return null;
			}
			list( $row, $mode ) = $source;
		}
		$variant = sanitize_key( $row[2] );
		$names   = IconNameIndex::names( $slug, $row[0], $variant, $row[3] );
		if ( ! isset( $names[ $name ] ) || ( null !== $mode && $names[ $name ] !== $mode ) ) {
			return null;
		}
		$mode     = $names[ $name ];
		$manifest = $this->get_metadata( $slug );
		if ( null === $manifest ) {
			return null;
		}

		$entry = array(
			'library'  => $slug,
			'manifest' => $manifest,
			'icon'     => array(
				'coreIconName' => $row[0],
				'label'        => $row[1],
				'variant'      => $row[2],
				'path'         => $row[3],
				'archived'     => $row[4],
			),
		);
		if ( IconNameIndex::MODE_STYLED === $mode ) {
			$entry['style']   = $slug . '-' . $variant;
			$entry['variant'] = $variant;
		} elseif ( IconNameIndex::MODE_LEGACY === $mode ) {
			$entry['legacy'] = true;
		}
		return $entry;
	}

	/**
	 * Reads the source index's icon row and expected alias mode.
	 *
	 * @param string $slug Collection slug.
	 * @param string $name Saved icon name.
	 * @return array|null
	 */
	private function saved_source_row( $slug, $name ) {
		if ( ! array_key_exists( $slug, $this->saved_indexes ) ) {
			$path                         = $this->base_dir . $slug . '/saved-index.json';
			$data                         = is_readable( $path ) ? json_decode( file_get_contents( $path ), true ) : null;
			$this->saved_indexes[ $slug ] = 1 === ( $data['version'] ?? null ) && is_array( $data['names'] ?? null ) && is_array( $data['icons'] ?? null ) ? $data : null;
		}
		$data      = $this->saved_indexes[ $slug ];
		$reference = $data['names'][ $name ] ?? null;
		if ( ! is_int( $reference ) || $reference < 0 || $reference >= count( $data['icons'] ) * IconNameIndex::MODE_COUNT ) {
			return null;
		}
		$row = $data['icons'][ intdiv( $reference, IconNameIndex::MODE_COUNT ) ] ?? null;
		if ( ! is_string( $row[0] ?? null ) || ! is_string( $row[1] ?? null ) || ! is_string( $row[2] ?? null ) || ! is_string( $row[3] ?? null ) || ! is_bool( $row[4] ?? null ) ) {
			return null;
		}
		return array( $row, $reference % IconNameIndex::MODE_COUNT );
	}

	/**
	 * Reads the generated ordered picker index when runtime filters are absent.
	 *
	 * @param string $slug Collection slug.
	 * @return array|null
	 */
	public function get_picker_rows( $slug ) {
		if ( ! is_string( $slug ) || ! $this->is_valid_slug( $slug ) || ( function_exists( 'has_filter' ) && has_filter( 'icon_library_icon_manifest' ) ) ) {
			return null;
		}
		if ( array_key_exists( $slug, $this->picker_rows ) ) {
			return $this->picker_rows[ $slug ];
		}
		$index = $this->bundled_index( $slug );
		if ( $index ) {
			$this->picker_rows[ $slug ] = $index->picker_rows();
			return $this->picker_rows[ $slug ];
		}
		$path = $this->base_dir . $slug . '/picker-index.json';
		if ( ! is_readable( $path ) ) {
			$this->picker_rows[ $slug ] = null;
			return null;
		}
		$rows = json_decode( file_get_contents( $path ), true );
		if ( ! is_array( $rows ) ) {
			$this->picker_rows[ $slug ] = null;
			return null;
		}
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || 4 !== count( $row ) || ! is_string( $row[0] ?? null ) || ! is_string( $row[1] ?? null ) || ! is_string( $row[2] ?? null ) || ! is_string( $row[3] ?? null ) ) {
				$this->picker_rows[ $slug ] = null;
				return null;
			}
		}
		$this->picker_rows[ $slug ] = $rows;
		return $rows;
	}

	/**
	 * Reads generated metadata unless runtime filters require the full manifest.
	 *
	 * @param string $slug Collection slug.
	 * @return array|null
	 */
	public function get_metadata( $slug ) {
		if ( ! is_string( $slug ) || ! $this->is_valid_slug( $slug ) ) {
			return null;
		}
		if ( function_exists( 'has_filter' ) && has_filter( 'icon_library_icon_manifest' ) ) {
			return $this->get_manifest( $slug );
		}
		if ( isset( $this->metadata[ $slug ] ) ) {
			return $this->metadata[ $slug ];
		}
		$path = $this->base_dir . $slug . '/metadata.json';
		if ( is_readable( $path ) ) {
			$data = json_decode( file_get_contents( $path ), true );
			if ( is_array( $data ) && ( $data['slug'] ?? null ) === $slug && isset( $data['iconCount'], $data['variants'] ) ) {
				$this->metadata[ $slug ] = $data;
				return $data;
			}
		}
		return $this->get_manifest( $slug );
	}

	/**
	 * In-request resolved collection directories.
	 *
	 * @var array<string,string|null>
	 */
	private $collection_bases = array();

	/**
	 * Discovered collection slugs for this request.
	 *
	 * @var string[]|null
	 */
	private $collection_slugs;

	/**
	 * Constructor.
	 *
	 * @param string $base_dir Base icon asset directory.
	 */
	public function __construct( $base_dir ) {
		$this->base_dir = trailingslashit( $base_dir );
	}

	/**
	 * Returns available collection slugs.
	 *
	 * @return string[]
	 */
	public function get_collection_slugs() {
		if ( null !== $this->collection_slugs ) {
			return $this->collection_slugs;
		}
		if ( ! is_dir( $this->base_dir ) ) {
			$this->collection_slugs = array();
			return $this->collection_slugs;
		}

		$slugs = array();
		$dirs  = glob( $this->base_dir . '*', GLOB_ONLYDIR );

		if ( ! is_array( $dirs ) ) {
			$this->collection_slugs = array();
			return $this->collection_slugs;
		}

		foreach ( $dirs as $dir ) {
			$slug = basename( $dir );

			if ( $this->is_valid_slug( $slug ) && is_readable( $dir . '/manifest.json' ) ) {
				$slugs[] = $slug;
			}
		}

		sort( $slugs );

		$this->collection_slugs = $slugs;
		return $this->collection_slugs;
	}

	/**
	 * Loads one collection manifest.
	 *
	 * @param string $slug Collection slug.
	 * @return array|null
	 */
	public function get_manifest( $slug ) {
		$slug = is_string( $slug ) ? sanitize_key( $slug ) : '';

		if ( ! $this->is_valid_slug( $slug ) ) {
			return null;
		}

		if ( isset( $this->manifests[ $slug ] ) ) {
			return $this->manifests[ $slug ];
		}

		$path = $this->get_manifest_path( $slug );

		if ( ! is_readable( $path ) ) {
			return null;
		}

		$cache_key = $this->manifest_cache_key( $slug );
		$modified  = (int) filemtime( $path );
		$cached    = wp_cache_get( $cache_key, 'icon_library' );
		$manifest  = is_array( $cached ) && isset( $cached['modified'], $cached['manifest'] ) && $modified === $cached['modified'] ? $cached['manifest'] : false;

		if ( false === $manifest ) {
			if ( function_exists( 'wp_json_file_decode' ) ) {
				$manifest = wp_json_file_decode( $path, array( 'associative' => true ) );
			} else {
				$raw      = file_get_contents( $path );
				$manifest = is_string( $raw ) ? json_decode( $raw, true ) : null;
			}

			if ( ! is_array( $manifest ) || empty( $manifest['slug'] ) || $slug !== $manifest['slug'] ) {
				return null;
			}

			$index = $this->bundled_index( $slug );
			if ( $index || isset( $manifest['icons']['index'] ) ) {
				$manifest['icons'] = $index ? $index->manifest_icons( $manifest['icons'] ?? null ) : null;
				if ( null === $manifest['icons'] ) {
					return null;
				}
			}

			wp_cache_set(
				$cache_key,
				array(
					'modified' => $modified,
					'manifest' => $manifest,
				),
				'icon_library'
			);
		}

		/**
		 * Filters a loaded icon collection manifest for the current request.
		 *
		 * @param array  $manifest Manifest data.
		 * @param string $slug     Collection slug.
		 * @param string $path     Manifest file path.
		 */
		$manifest = apply_filters( 'icon_library_icon_manifest', $manifest, $slug, $path );

		if ( ! is_array( $manifest ) || empty( $manifest['slug'] ) || $slug !== $manifest['slug'] ) {
			return null;
		}

		$this->manifests[ $slug ] = $manifest;

		return $manifest;
	}

	/**
	 * Opens only the requested family's local pack. A broken pack never
	 * falls back to a stray SVG left behind by an older installation.
	 *
	 * @param string $slug Validated family slug.
	 * @return ArtworkPack|null
	 */
	private function get_pack( $slug ) {
		if ( ! array_key_exists( $slug, $this->packs ) ) {
			$directory            = $this->base_dir . $slug;
			$index                = $this->bundled_index( $slug );
			$this->packs[ $slug ] = $index ? new ArtworkPack( $directory, $index ) : null;
		}
		return $this->packs[ $slug ];
	}

	/**
	 * Returns SVG contents from a bundled manifest path.
	 *
	 * @param string $collection_slug Collection slug.
	 * @param string $relative_path   Manifest-relative SVG path.
	 * @return string|null
	 */
	public function get_svg_content( $collection_slug, $relative_path ) {
		if ( ! $this->is_valid_slug( $collection_slug ) ) {
			return null;
		}
		$pack = $this->get_pack( $collection_slug );
		if ( null !== $pack ) {
			return $pack->read( $relative_path );
		}
		$file = $this->get_svg_path( $collection_slug, $relative_path );

		if ( null === $file ) {
			return null;
		}

		$content = file_get_contents( $file );

		return is_string( $content ) ? $content : null;
	}

	/**
	 * Returns an absolute validated SVG path for lazy Core registration.
	 *
	 * @param string $collection_slug Collection slug.
	 * @param string $relative_path   Manifest-relative SVG path.
	 * @return string|null
	 */
	public function get_svg_path( $collection_slug, $relative_path ) {
		if ( ! is_string( $collection_slug ) || ! is_string( $relative_path ) ) {
			return null;
		}
		$collection_slug = sanitize_key( $collection_slug );
		$relative_path   = ltrim( str_replace( '\\', '/', (string) $relative_path ), '/' );

		if ( ! $this->is_valid_slug( $collection_slug ) || false !== strpos( $relative_path, '..' ) || null !== $this->get_pack( $collection_slug ) ) {
			return null;
		}

		if ( ! array_key_exists( $collection_slug, $this->collection_bases ) ) {
			$this->collection_bases[ $collection_slug ] = realpath( $this->base_dir . $collection_slug );
		}
		$base   = $this->collection_bases[ $collection_slug ];
		$source = false !== $base ? $base . '/' . $relative_path : '';
		$file   = false !== $base ? realpath( $source ) : false;

		if ( false === $base || false === $file || is_link( $source ) || 0 !== strpos( $file, $base . DIRECTORY_SEPARATOR ) ) {
			return null;
		}

		if ( ! is_readable( $file ) || 'svg' !== strtolower( pathinfo( $file, PATHINFO_EXTENSION ) ) ) {
			return null;
		}

		return $file;
	}

	/**
	 * Returns the manifest path for a collection.
	 *
	 * @param string $slug Collection slug.
	 * @return string
	 */
	private function get_manifest_path( $slug ) {
		return $this->base_dir . $slug . '/manifest.json';
	}

	/**
	 * Checks collection slug shape.
	 *
	 * @param string $slug Collection slug.
	 * @return bool
	 */
	private function is_valid_slug( $slug ) {
		return is_string( $slug ) && 1 === preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug );
	}
}
