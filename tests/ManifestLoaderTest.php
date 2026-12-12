<?php
/**
 * Manifest loader cache tests.
 *
 * @package IconLibrary
 */

use IconLibrary\ManifestLoader;
use IconLibrary\IconNameIndex;
use IconLibrary\BundledIconIndex;
use IconLibrary\Build\BundledIndexBuilder;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/scripts/lib/ArtworkPackBuilder.php';
require_once dirname( __DIR__ ) . '/scripts/lib/BundledIndexBuilder.php';

/** Tests manifest loading and request-specific filtering over shared raw manifests. */
class ManifestLoaderTest extends TestCase {
	/**
	 * Temporary fixture directory.
	 *
	 * @var string
	 */
	private $directory;

	/** Creates a temporary collection fixture. */
	protected function setUp(): void {
		$this->directory = sys_get_temp_dir() . '/icon-library-manifest-' . getmypid();
		wp_mkdir_p( $this->directory . '/test' );
		file_put_contents( $this->directory . '/test/manifest.json', '{"slug":"test","name":"Raw"}' );
		$GLOBALS['icon_library_test_cache']   = array();
		$GLOBALS['icon_library_test_filters'] = array();
	}

	/** Removes the temporary collection fixture. */
	protected function tearDown(): void {
		foreach ( glob( $this->directory . '/test/*.json' ) as $file ) {
			unlink( $file );
		}
		rmdir( $this->directory . '/test' );
		rmdir( $this->directory );
	}

	/** A small family with one numeric stem and two independent styles. */
	private function fixture_manifest() {
		$icons = array();
		foreach ( array( 'solid', 'default' ) as $variant ) {
			$icons[] = array(
				'id'           => 'test/' . $variant . '/0',
				'coreIconName' => 'test/0-' . $variant,
				'label'        => 'Zero',
				'variant'      => $variant,
				'categories'   => array( 'general' ),
				'keywords'     => array( '0' ),
				'path'         => $variant . '/0.svg',
				'sha256'       => hash( 'sha256', $variant ),
			);
		}
		return array(
			'slug'  => 'test',
			'icons' => $icons,
		);
	}

	/**
	 * Matching artwork for the two numeric stems.
	 *
	 * @return array
	 */
	private function fixture_artwork() {
		return array(
			'solid/0.svg'   => '<svg>solid</svg>',
			'default/0.svg' => '<svg>default</svg>',
		);
	}

	/** Releasing the last scan must not hide a corrupt pack or evict shared entries. */
	public function test_packed_scan_releases_local_data_only() {
		$source                 = $this->fixture_manifest();
		list( $json, $compact ) = BundledIndexBuilder::build( $source, $this->fixture_artwork() );
		$root                   = $this->directory . '/test/';
		file_put_contents( $root . 'manifest.json', json_encode( $compact ) );
		file_put_contents( $root . 'catalog-index.json', $json );
		$loader = new ManifestLoader( $this->directory );
		$this->assertSame( $source, $loader->get_manifest( 'test' ) );
		$loader->release_scan_data( 'test' );
		$this->assertSame( array(), $GLOBALS['icon_library_test_cache'] );
		file_put_contents( $root . 'catalog-index.json', str_replace( '"test"', '"other"', $json ) );
		$this->assertNull( $loader->get_manifest( 'test' ) );
		$loader->release_scan_data( 'test' );
		file_put_contents( $root . 'catalog-index.json', $json );
		$GLOBALS['icon_library_test_external_cache'] = true;
		try {
			$this->assertSame( $source, $loader->get_manifest( 'test' ) );
			$loader->release_scan_data( 'test' );
			$this->assertCount( 1, $GLOBALS['icon_library_test_cache'] );
			$warm = new ManifestLoader( $this->directory );
			$this->assertSame( $source, $warm->get_manifest( 'test' ) );
			$warm->release_scan_data( 'test' );
			$this->assertCount( 1, $GLOBALS['icon_library_test_cache'] );
			$GLOBALS['icon_library_test_cache'] = array();
			file_put_contents( $root . 'catalog-index.json', '{}' );
			$this->assertNull( $warm->get_manifest( 'test' ) );
		} finally {
			unset( $GLOBALS['icon_library_test_external_cache'] );
		}
	}

	/** Extensions see the complete source schema, not the packed columns. */
	public function test_packed_manifest_filters_receive_exact_unfiltered_data() {
		$source                 = $this->fixture_manifest();
		list( $json, $compact ) = BundledIndexBuilder::build( $source, $this->fixture_artwork() );
		file_put_contents( $this->directory . '/test/manifest.json', json_encode( $compact ) );
		file_put_contents( $this->directory . '/test/catalog-index.json', $json );
		$GLOBALS['icon_library_test_filters']['icon_library_icon_manifest'] = array(
			function ( $manifest ) use ( $source ) {
				$this->assertSame( $source, $manifest );
				$manifest['icons'][0]['label'] = 'Filtered';
				return $manifest;
			},
		);
		try {
			$loader = new ManifestLoader( $this->directory );
			$this->assertNull( $loader->get_picker_rows( 'test' ) );
			$this->assertNull( $loader->get_saved_icon( 'test', 'test/0-solid' ) );
			$this->assertSame( 'Filtered', $loader->get_manifest( 'test' )['icons'][0]['label'] );
			$loader->release_scan_data( 'test' );
			$this->assertSame( 'Filtered', $loader->get_manifest( 'test' )['icons'][0]['label'] );
		} finally {
			unset( $GLOBALS['icon_library_test_filters']['icon_library_icon_manifest'] );
		}
		$this->assertSame( $source, ( new ManifestLoader( $this->directory ) )->get_manifest( 'test' ) );
	}

	/** Missing or broken packages must not use stale loose indexes or wrong variants. */
	public function test_packed_index_rejects_bad_aliases_and_partial_installs() {
		list( $json, $compact ) = BundledIndexBuilder::build( $this->fixture_manifest(), $this->fixture_artwork() );
		$root                   = $this->directory . '/test/';
		file_put_contents( $root . 'manifest.json', json_encode( $compact ) );
		file_put_contents( $root . 'artwork.json', '[]' );
		file_put_contents( $root . 'picker-index.json', '[["test/old","Old","default","old.svg"]]' );
		file_put_contents( $root . 'saved-index.json', '{"version":1,"names":{"test/old":0},"icons":[["test/old","Old","default","old.svg",false]]}' );
		file_put_contents( $root . 'metadata.json', '{"slug":"test","iconCount":2,"variants":[]}' );
		foreach ( array( null, 'invalid', substr( $json, 0, -4 ), str_replace( '"test"', '"other"', $json ) ) as $bytes ) {
			if ( null !== $bytes ) {
				file_put_contents( $root . 'catalog-index.json', $bytes );
			}
			$loader = new ManifestLoader( $this->directory );
			$this->assertNull( $loader->get_picker_rows( 'test' ) );
			$this->assertNull( $loader->get_saved_icon( 'test', 'test/old' ) );
			$this->assertNull( $loader->get_manifest( 'test' ) );
		}
		file_put_contents( $root . 'catalog-index.json', $json );
		$loader = new ManifestLoader( $this->directory );
		$this->assertNull( $loader->get_svg_content( 'test', 'solid/0.svg' ) );
		$this->assertSame( 'solid/0.svg', $loader->get_saved_icon( 'test', 'test-solid/0-solid' )['icon']['path'] );
		foreach ( array( 'other/0-solid', 'test-default/0-solid', 'test-solid/0', 'test/unknown-solid', '0-solid' ) as $name ) {
			$this->assertNull( $loader->get_saved_icon( 'test', $name ) );
		}
	}

	/** The reader checks the pairing, lengths and category references before use. */
	public function test_mismatched_or_truncated_catalog_columns_are_rejected() {
		list( $json, $compact ) = BundledIndexBuilder::build( $this->fixture_manifest(), $this->fixture_artwork() );
		$index                  = new BundledIconIndex( 'test', $json );
		foreach ( array(
			'index'      => 'stale',
			'sha256'     => str_repeat( '0', 127 ),
			'categories' => array( 0, 44 ),
			'sets'       => array(),
			'keywords'   => array( null, 'invalid' ),
		) as $column => $value ) {
			$bad            = $compact['icons'];
			$bad[ $column ] = $value;
			$this->assertNull( $index->manifest_icons( $bad ) );
		}
	}

	/** A new source field cannot silently disappear from a packed manifest. */
	public function test_compiler_rejects_lossy_round_trip() {
		$manifest                         = $this->fixture_manifest();
		$manifest['icons'][0]['archived'] = true;
		$this->expectException( RuntimeException::class );
		BundledIndexBuilder::build( $manifest, $this->fixture_artwork() );
	}

	/** Persistent cache stores raw data and filters each request independently. */
	public function test_bundled_metadata_does_not_hydrate_icon_records() {
		$loader = $this->getMockBuilder( ManifestLoader::class )->setConstructorArgs( array( ICON_LIBRARY_DIR . 'assets/icons' ) )->onlyMethods( array( 'get_manifest' ) )->getMock();
		$loader->expects( $this->never() )->method( 'get_manifest' );
		$registry    = new IconLibrary\CollectionRegistry( $loader );
		$collections = $registry->get_collections();
		foreach ( array( 'bootstrap-icons', 'font-awesome', 'heroicons', 'tabler-icons' ) as $slug ) {
			$this->assertArrayHasKey( $slug, $collections );
		}
		$this->assertSame( 648, $registry->get_collection( 'heroicons' )['iconCount'] );
		$this->assertSame( 1012, $registry->get_collection( 'tabler-icons' )['iconCount'] );
	}

	/** Runtime manifest filters bypass generated metadata. */
	public function test_manifest_filter_bypasses_generated_metadata() {
		$GLOBALS['icon_library_test_filters']['icon_library_icon_manifest'] = array(
			static function ( $manifest ) {
				$manifest['name'] = 'Filtered';
				return $manifest;
			},
		);
		$this->assertSame( 'Filtered', ( new ManifestLoader( ICON_LIBRARY_DIR . 'assets/icons' ) )->get_metadata( 'heroicons' )['name'] );
	}

	/** Generated picker rows preserve order and are bypassed when filters can change them. */
	public function test_generated_picker_index_is_ordered_compact_and_bypassed_for_filters() {
		$loader = new ManifestLoader( ICON_LIBRARY_DIR . 'assets/icons' );
		$rows   = $loader->get_picker_rows( 'heroicons' );
		$this->assertIsArray( $rows );
		$this->assertSame( array( 'heroicons/academic-cap-outline', 'Academic Cap', 'outline', 'outline/academic-cap.svg' ), $rows[0] );
		$this->assertLessThan( filesize( ICON_LIBRARY_DIR . 'assets/icons/heroicons/manifest.json' ), filesize( ICON_LIBRARY_DIR . 'assets/icons/heroicons/picker-index.json' ) );

		$GLOBALS['icon_library_test_filters']['icon_library_icon_manifest'] = array(
			static function ( $manifest ) {
				$manifest['icons'] = array();
				return $manifest;
			},
		);
		try {
			$this->assertNull( ( new ManifestLoader( ICON_LIBRARY_DIR . 'assets/icons' ) )->get_picker_rows( 'heroicons' ) );
		} finally {
			unset( $GLOBALS['icon_library_test_filters']['icon_library_icon_manifest'] );
		}
	}

	/** The generated path resolves every packaged name exactly as the runtime manifest index. */
	public function test_generated_saved_index_preserves_all_bundled_names() {
		$loader = $this->getMockBuilder( ManifestLoader::class )->setConstructorArgs( array( ICON_LIBRARY_DIR . 'assets/icons' ) )->onlyMethods( array( 'get_manifest' ) )->getMock();
		$loader->expects( $this->never() )->method( 'get_manifest' );
		foreach ( $loader->get_collection_slugs() as $slug ) {
			$manifest = json_decode( file_get_contents( ICON_LIBRARY_DIR . 'assets/icons/' . $slug . '/manifest.json' ), true );
			$expected = IconNameIndex::build( $slug, $manifest );
			$packed   = json_decode( file_get_contents( ICON_LIBRARY_DIR . 'assets/icons/' . $slug . '/saved-index.json' ), true );
			$this->assertSame( array_keys( $expected ), array_keys( $packed['names'] ) );
			foreach ( $expected as $name => $entry ) {
				$icon       = $entry['icon'];
				$resolved   = $loader->get_saved_icon( $slug, $name );
				$projection = array(
					'library' => $slug,
					'icon'    => array(
						'coreIconName' => $icon['coreIconName'],
						'label'        => $icon['label'],
						'variant'      => $icon['variant'] ?? '',
						'path'         => $icon['path'],
						'archived'     => ! empty( $icon['archived'] ),
					),
				);
				unset( $resolved['manifest'] );
				$this->assertSame( $projection + array_intersect_key( $entry, array_flip( array( 'style', 'variant', 'legacy' ) ) ), $resolved, $name );
			}
		}
		$this->assertNull( $loader->get_saved_icon( 'heroicons', 'heroicons/not-an-icon' ) );
	}

	/** A plausible row for a different name must not replace saved artwork. */
	public function test_saved_index_rejects_invalid_references() {
		$path = $this->directory . '/test/saved-index.json';
		file_put_contents( $path, '{"version":1,"names":{"test/wrong-name":0,"test/one":1,"test/missing-row":99},"icons":[["test/one","One","solid","one.svg",false]]}' );
		try {
			$loader = new ManifestLoader( $this->directory );
			foreach ( array( 'test/wrong-name', 'test/one', 'test/missing-row' ) as $name ) {
				$this->assertNull( $loader->get_saved_icon( 'test', $name ) );
			}
		} finally {
			unlink( $path );
		}
	}

	/** Missing indexes and runtime hooks preserve manifest-based lookup. */
	public function test_saved_index_defers_to_runtime_manifest_when_needed() {
		$this->assertNull( ( new ManifestLoader( $this->directory ) )->get_saved_icon( 'test', 'test/anything' ) );
		$loader = new ManifestLoader( ICON_LIBRARY_DIR . 'assets/icons' );
		$this->assertNotEmpty( $loader->get_saved_icon( 'heroicons', 'heroicons/academic-cap-24-solid' ) );
		foreach ( array( 'icon_library_icon_manifest', 'sanitize_key' ) as $filter ) {
			$GLOBALS['icon_library_test_filters'][ $filter ] = array(
				static function ( $value ) {
								return $value;
				},
			);
			try {
				$this->assertNull( $loader->get_saved_icon( 'heroicons', 'heroicons/academic-cap-24-solid' ) );
			} finally {
				unset( $GLOBALS['icon_library_test_filters'][ $filter ] );
			}
		}
	}

	/** Persistent cache stores raw data and filters each request independently. */
	public function test_filter_result_is_not_shared_through_persistent_cache() {
		$GLOBALS['icon_library_test_filters']['icon_library_icon_manifest'] = array(
			static function ( $manifest ) {
				$manifest['name'] = 'First request';
				return $manifest;
			},
		);
		$this->assertSame( 'First request', ( new ManifestLoader( $this->directory ) )->get_manifest( 'test' )['name'] );

		$GLOBALS['icon_library_test_filters']['icon_library_icon_manifest'] = array(
			static function ( $manifest ) {
				$manifest['name'] = 'Second request';
				return $manifest;
			},
		);
		$this->assertSame( 'Second request', ( new ManifestLoader( $this->directory ) )->get_manifest( 'test' )['name'] );
	}
}
