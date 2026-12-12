<?php
/**
 * Tests the single bundled release package.
 *
 * @package IconLibrary
 */

use PHPUnit\Framework\TestCase;

/** Tests bundled package contents, exclusions and reproducibility. */
class LeanPackageTest extends TestCase {
	/**
	 * Temporary project root.
	 *
	 * @var string
	 */
	private $root;
	/**
	 * Source checkout root.
	 *
	 * @var string
	 */
	private $source_root;
	/**
	 * Plugin version from the fixture.
	 *
	 * @var string
	 */
	private $version;

	/** Creates an isolated source fixture for package-builder subprocesses. */
	protected function setUp(): void {
		$this->root        = sys_get_temp_dir() . '/icon-library-package-' . wp_generate_password( 12, false, false );
		$this->source_root = ICON_LIBRARY_DIR;
		mkdir( $this->root, 0700, true );
		$this->copy_fixture();
		$source = file_get_contents( $this->root . '/aculect-icon-library.php' );
		$this->assertMatchesRegularExpression( '/^[ \t*#@]*Version:\s*(\d+\.\d+\.\d+)/mi', $source );
		preg_match( '/^[ \t*#@]*Version:\s*(\d+\.\d+\.\d+)/mi', $source, $matches );
		$this->version = $matches[1];
	}

	/** Removes only the temporary fixture created by this test. */
	protected function tearDown(): void {
		$this->remove_tree( $this->root );
	}

	/** Checks bundled assets, the deferred runtime boundary and determinism. */
	public function test_bundled_artifact_is_complete_deterministic_and_under_size_limit() {
		$this->assertSame( 0, $this->run_packager( array() ) );
		$archive = $this->root . '/build/aculect-icon-library.' . $this->version . '.zip';
		$this->assertFileExists( $archive );
		$this->assertLessThan( 5000000, filesize( $archive ) );
		$hash = hash_file( 'sha256', $archive );
		$this->assertSame( 0, $this->run_packager( array() ) );
		$this->assertSame( $hash, hash_file( 'sha256', $archive ) );
		$this->assertSame( 1, $this->run_packager( array( '--bridge' ), 1 ) );
		$this->assertFileDoesNotExist( $this->root . '/build/aculect-icon-library.' . $this->version . '-bridge.zip' );

		$zip = new ZipArchive();
		$this->assertTrue( true === $zip->open( $archive ) );
		$names = $this->zip_names( $zip );
		// Keep the existing ten-library budget independent of new, separately capped families.
		$limits   = array(
			'fluent-ui' => array( 1800000, 8500000 ),
			'hugeicons' => array( 115000, 850000 ),
			'keyline'   => array( 170000, 850000 ),
			'lucide'    => array( 270000, 1400000 ),
		);
		$base_zip = filesize( $archive );
		$base_raw = 0;
		$usage    = array_fill_keys( array_keys( $limits ), array( 0, 0 ) );
		foreach ( $names as $name ) {
			$stat = $zip->statName( $name );
			if ( preg_match( '~^aculect-icon-library/assets/icons/([^/]+)/~', $name, $match ) && isset( $limits[ $match[1] ] ) ) {
				$base_zip              -= $stat['comp_size'];
				$usage[ $match[1] ][0] += $stat['comp_size'];
				$usage[ $match[1] ][1] += $stat['size'];
			} else {
				$base_raw += $stat['size'];
			}
		}
		$this->assertLessThan( 3000000, $base_zip );
		$this->assertLessThan( 13000000, $base_raw );
		$this->assertLessThan( 22000000, $base_raw + array_sum( array_column( $usage, 1 ) ) );
		foreach ( $limits as $slug => $limit ) {
			$this->assertGreaterThan( 0, $usage[ $slug ][0], $slug );
			$this->assertLessThan( $limit[0], $usage[ $slug ][0], $slug );
			$this->assertLessThan( $limit[1], $usage[ $slug ][1], $slug );
		}
		$this->assertLessThan( 250, count( $names ) );
		$this->assertSame( file_get_contents( $this->root . '/assets/icons/fluent-ui/NOTICE' ), $zip->getFromName( 'aculect-icon-library/assets/icons/fluent-ui/NOTICE' ) );
		foreach ( array( 'custom-icons-dataviews.asset.php', 'custom-icons-dataviews.js', 'uploaded-icons-table.js' ) as $asset ) {
			$path = 'assets/build/' . $asset;
			$this->assertSame( file_get_contents( $this->source_root . '/' . $path ), $zip->getFromName( 'aculect-icon-library/' . $path ) );
		}
		$this->assertTrue( $zip->extractTo( $this->root . '/extracted' ) );
		$families = array();
		$loader   = new \IconLibrary\ManifestLoader( $this->root . '/extracted/aculect-icon-library/assets/icons/' );
		require_once $this->source_root . '/scripts/lib/CollectionBuild.php';
		foreach ( glob( $this->root . '/assets/icons/*/manifest.json' ) as $manifest_path ) {
			$family     = basename( dirname( $manifest_path ) );
			$families[] = $family;
			$manifest   = json_decode( file_get_contents( $manifest_path ), true );
			$this->assertContains( 'aculect-icon-library/assets/icons/' . $family . '/LICENSE', $names );
			$this->assertContains( 'aculect-icon-library/assets/icons/' . $family . '/manifest.json', $names );
			$this->assertContains( 'aculect-icon-library/assets/icons/' . $family . '/metadata.json', $names );
			$this->assertContains( 'aculect-icon-library/assets/icons/' . $family . '/catalog-index.json', $names );
			$this->assertNotContains( 'aculect-icon-library/assets/icons/' . $family . '/picker-index.json', $names );
			$this->assertNotContains( 'aculect-icon-library/assets/icons/' . $family . '/saved-index.json', $names );
			$this->assertContains( 'aculect-icon-library/assets/icons/' . $family . '/artwork.json', $names );
			$this->assertSame( file_get_contents( dirname( $manifest_path ) . '/LICENSE' ), $zip->getFromName( 'aculect-icon-library/assets/icons/' . $family . '/LICENSE' ) );
			$this->assertSame( $manifest, $loader->get_manifest( $family ) );
			$metadata = json_decode( file_get_contents( dirname( $manifest_path ) . '/metadata.json' ), true );
			$this->assertSame( $metadata, json_decode( $zip->getFromName( 'aculect-icon-library/assets/icons/' . $family . '/metadata.json' ), true ) );
			$this->assertSame( $metadata, $loader->get_metadata( $family ) );
			$this->assertSame( json_decode( file_get_contents( dirname( $manifest_path ) . '/picker-index.json' ), true ), $loader->get_picker_rows( $family ) );
			$source = new \IconLibrary\ManifestLoader( $this->root . '/assets/icons/' );
			$saved  = json_decode( file_get_contents( dirname( $manifest_path ) . '/saved-index.json' ), true );
			foreach ( array_keys( $saved['names'] ) as $name ) {
				$expected = $source->get_saved_icon( $family, $name );
				$this->assertNotNull( $expected, $name );
				$this->assertSame( $expected, $loader->get_saved_icon( $family, $name ), $name );
			}
			if ( is_file( dirname( $manifest_path ) . '/exclusions.json' ) ) {
				$this->assertContains( 'aculect-icon-library/assets/icons/' . $family . '/exclusions.json', $names );
				$this->assertEquals( json_decode( file_get_contents( dirname( $manifest_path ) . '/exclusions.json' ) ), json_decode( $zip->getFromName( 'aculect-icon-library/assets/icons/' . $family . '/exclusions.json' ) ) );
			}
			$records = array();
			foreach ( $manifest['icons'] as $icon ) {
				$records[ $icon['path'] ] = file_get_contents( dirname( $manifest_path ) . '/' . $icon['path'] );
			}
			if ( 'heroicons' === $family ) {
				foreach ( array( '16-solid', '20-solid', '24-solid' ) as $legacy_variant ) {
					foreach ( glob( $this->root . '/assets/icons/heroicons/' . $legacy_variant . '/*.svg' ) as $legacy_file ) {
						$records[ $legacy_variant . '/' . basename( $legacy_file ) ] = \IconLibrary\Build\CollectionBuild::normalize_svg( file_get_contents( $legacy_file ), true ) . "\n";
					}
				}
			}
			$pack = json_decode( $zip->getFromName( 'aculect-icon-library/assets/icons/' . $family . '/artwork.json' ), true );
			$this->assertIsArray( $pack );
			$this->assertCount( 2, $pack );
			$this->assertCount( 3, $pack[0] );
			$this->assertSame( \IconLibrary\ArtworkPack::VERSION, $pack[0][0] );
			$json = $zip->getFromName( 'aculect-icon-library/assets/icons/' . $family . '/catalog-index.json' );
			$this->assertSame( hash( 'crc32b', $json ), $pack[0][1] );
			$index   = new \IconLibrary\BundledIconIndex( $family, $json );
			$catalog = json_decode( $json, true );
			$mapped  = array();
			foreach ( $catalog['legacy'] as $path => $record ) {
				$this->assertSame( \IconLibrary\ArtworkPack::LOCATION_BYTES, strlen( $record ) );
				$mapped[ $path ] = $index->location( $path );
			}
			foreach ( $catalog['items'] as $variant => $group ) {
				foreach ( $group as $stem => $record ) {
					$path = $variant . '/' . $stem . '.svg';
					$this->assertArrayNotHasKey( $path, $mapped );
					$this->assertNotNull( $index->location( $path ) );
					$mapped[ $path ] = $index->location( $path );
				}
			}
			ksort( $records );
			ksort( $mapped );
			$this->assertSame( array_keys( $records ), array_keys( $mapped ) );
			$this->assertCount(
				count(
					array_unique(
						array_map(
							static function ( $content ) {
								return hash( 'sha256', $content );
							},
							$records
						)
					)
				),
				end( $pack )
			);
			$references = array();
			foreach ( $records as $path => $content ) {
				$this->assertSame( $content, $loader->get_svg_content( $family, $path ), $family . '/' . $path );
				$digest = hash( 'sha256', $content );
				if ( isset( $references[ $digest ] ) ) {
					$this->assertSame( $references[ $digest ], $mapped[ $path ] );
				}
				$references[ $digest ] = $mapped[ $path ];
			}
		}
		sort( $families );
		$this->assertCount( 14, $families );
		$actual_icons = array_values(
			array_filter(
				$names,
				static function ( $name ) {
					return 0 === strpos( $name, 'aculect-icon-library/assets/icons/' ) && 'svg' === strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
				}
			)
		);
		$this->assertSame( array(), $actual_icons );
		$this->assertContains( 'aculect-icon-library/src/InstalledLibraryRepository.php', $names );
		$this->assertContains( 'aculect-icon-library/src/LibraryJobStore.php', $names );
		$this->assertContains( 'aculect-icon-library/src/CoreIconMetadataReader.php', $names );
		$profile = json_decode( $zip->getFromName( 'aculect-icon-library/data/package-profile.json' ), true );
		$this->assertSame( 'bundled', $profile['profile'] ?? null );
		$this->assertSame( $families, $profile['icon_families'] ?? null );
		foreach ( array(
			'aculect-icon-library/assets/library-installer.js',
			'aculect-icon-library/data/library-catalog.json',
			'aculect-icon-library/src/LibraryInstaller.php',
			'aculect-icon-library/src/LibraryAdminController.php',
			'aculect-icon-library/src/LibraryPackageValidator.php',
			'aculect-icon-library/src/TrustedLibraryCatalog.php',
			'aculect-icon-library/src/LibraryDiscoveryCatalog.php',
			'aculect-icon-library/src/LibraryDiscoveryController.php',
			'aculect-icon-library/src/LegacyAssetStore.php',
			'aculect-icon-library/src/LegacyMigration.php',
		) as $excluded ) {
			$this->assertNotContains( $excluded, $names );
		}
		$zip->close();
	}

	/**
	 * Runs the packager in the isolated fixture.
	 *
	 * @param string[] $arguments Command-line arguments.
	 * @param int      $expected_status Expected process exit status.
	 * @return int Exit status.
	 */
	private function run_packager( $arguments, $expected_status = 0 ) {
		$build_php = getenv( 'ICON_LIBRARY_BUILD_PHP' );
		if ( false === $build_php || '' === $build_php ) {
			$build_php = PHP_BINARY;
		} else {
			$this->assertTrue( is_file( $build_php ) && is_executable( $build_php ), 'ICON_LIBRARY_BUILD_PHP must name an executable PHP binary.' );
		}
		$command = array_merge( array( $build_php, $this->root . '/scripts/package-release.php' ), $arguments );
		$pipes   = array();
		$process = proc_open(
			$command,
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		$this->assertIsResource( $process );
		fclose( $pipes[0] );
		$output = stream_get_contents( $pipes[1] ) . stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$status = proc_close( $process );
		$this->assertSame( $expected_status, $status, $output );
		return $status;
	}

	/**
	 * Reads archive member names.
	 *
	 * @param ZipArchive $zip Open archive.
	 * @return string[]
	 */
	private function zip_names( ZipArchive $zip ) {
		$names = array();
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive exposes this standard property name.
		for ( $index = 0; $index < $zip->numFiles; ++$index ) {
			$names[] = $zip->getNameIndex( $index );
		}
		return $names;
	}

	/** Copies only package inputs into the temporary fixture. */
	private function copy_fixture() {
		foreach ( array( 'aculect-icon-library.php', 'uninstall.php', 'readme.txt', 'LICENSE.md' ) as $file ) {
			copy( $this->source_root . '/' . $file, $this->root . '/' . $file );
		}
		foreach ( array( 'src', 'assets/icons', 'scripts/lib', 'data' ) as $directory ) {
			$this->copy_tree( $this->source_root . '/' . $directory, $this->root . '/' . $directory );
		}
		copy( $this->source_root . '/scripts/package-release.php', $this->root . '/scripts/package-release.php' );
		foreach ( array( 'assets/admin.css', 'assets/aculect-icon.svg', 'assets/admin.js', 'assets/library-installer.js', 'assets/build/custom-icons-dataviews.asset.php', 'assets/build/custom-icons-dataviews.js', 'assets/build/uploaded-icons-table.js', 'assets/src/custom-icons-dataviews.js', 'assets/icons.css', 'assets/picker-compat.css', 'assets/bounded-picker.js', 'assets/bounded-picker.css' ) as $file ) {
			$destination = $this->root . '/' . $file;
			if ( ! is_dir( dirname( $destination ) ) ) {
				mkdir( dirname( $destination ), 0700, true );
			}
			copy( $this->source_root . '/' . $file, $destination );
		}
	}

	/**
	 * Recursively copies a source directory for isolated build testing.
	 *
	 * @param string $source      Source path.
	 * @param string $destination Destination path.
	 */
	private function copy_tree( $source, $destination ) {
		if ( is_dir( $source ) ) {
			mkdir( $destination, 0700, true );
			foreach ( scandir( $source ) as $item ) {
				if ( '.' !== $item && '..' !== $item ) {
					$this->copy_tree( $source . '/' . $item, $destination . '/' . $item );
				}
			}
			return;
		}
		copy( $source, $destination );
	}

	/**
	 * Removes a path from the test-owned temporary fixture.
	 *
	 * @param string $path Path to remove.
	 */
	private function remove_tree( $path ) {
		if ( ! is_dir( $path ) || is_link( $path ) ) {
			if ( file_exists( $path ) || is_link( $path ) ) {
				unlink( $path );
			}
			return;
		}
		foreach ( scandir( $path ) as $item ) {
			if ( '.' !== $item && '..' !== $item ) {
				$this->remove_tree( $path . '/' . $item );
			}
		}
		rmdir( $path );
	}
}
