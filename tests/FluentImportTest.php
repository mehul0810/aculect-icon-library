<?php
/**
 * Verify Fluent UI source provenance, styles and installed representation.
 *
 * @package IconLibrary
 */

use IconLibrary\Build\BundledIndexBuilder;
use IconLibrary\Build\CollectionBuild;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/scripts/lib/CollectionBuild.php';
require_once dirname( __DIR__ ) . '/scripts/lib/ArtworkPackBuilder.php';
require_once dirname( __DIR__ ) . '/scripts/lib/BundledIndexBuilder.php';

/** Tests the pinned generated subset without executing upstream code. */
class FluentImportTest extends TestCase {
	/** Confirm that compatible pairs, notices and paths all round-trip. */
	public function test_pinned_subset_is_complete_paired_and_packageable() {
		$dir      = dirname( __DIR__ ) . '/assets/icons/fluent-ui';
		$manifest = json_decode( file_get_contents( $dir . '/manifest.json' ), true );
		$report   = json_decode( file_get_contents( $dir . '/exclusions.json' ), true );
		$this->assertSame( '9cf8af0f95a555918a60b8147a2f33a6a1248442', $manifest['source']['revision'] );
		$this->assertSame( '69bc45dc42b9acb96a69823adbc6ae538374e3c0bde169b855b32c48eaaef52f', hash_file( 'sha256', $dir . '/LICENSE' ) );
		$this->assertSame( '2fb367a84df52c8b6f8401119708014b327f595554d41712d7407151c9ce73ef', hash_file( 'sha256', $dir . '/NOTICE' ) );
		$this->assertCount( 4856, $manifest['icons'] );
		$this->assertCount( 124, $report['excluded_24px'] );
		$this->assertSame( 4980, count( $manifest['icons'] ) + count( $report['excluded_24px'] ) );
		foreach ( array( 'regular', 'filled' ) as $style ) {
			$this->assertSame( 'Multiple source colors cannot be preserved.', $report['excluded_24px'][ 'ic_fluent_archive_clock_24_' . $style . '.svg' ] );
			$this->assertFileDoesNotExist( $dir . '/' . $style . '/archive-clock-24.svg' );
		}
		$this->assertSame( 14653, $report['out_of_scope_other_sizes'] );
		$this->assertSame( array(), CollectionBuild::validate_manifest( $manifest, $dir ) );
		$paths   = array_column( $manifest['icons'], 'path' );
		$artwork = array();
		foreach ( $paths as $path ) {
			$this->assertMatchesRegularExpression( '#^(filled|regular)/[a-z0-9_-]+-24\.svg$#', $path );
			$this->assertNotContains( preg_replace( '#^(filled|regular)/#', '', $path ), array( 'share-android-24.svg', 'store-microsoft-24.svg', 'surface-earbuds-24.svg', 'surface-hub-24.svg', 'xbox-console-24.svg', 'xbox-controller-24.svg', 'xbox-controller-error-24.svg' ) );
			$svg              = file_get_contents( $dir . '/' . $path );
			$artwork[ $path ] = $svg;
			$this->assertStringContainsString( 'fill="currentColor"', $svg );
			$this->assertDoesNotMatchRegularExpression( '/fill="#[0-9a-f]/i', $svg );
		}
		$filled  = array_map( 'basename', glob( $dir . '/filled/*.svg' ) );
		$regular = array_map( 'basename', glob( $dir . '/regular/*.svg' ) );
		sort( $filled );
		sort( $regular );
		$this->assertSame( $filled, $regular );
		$this->assertCount( 2428, $filled );
		list( $index, $compact ) = BundledIndexBuilder::build( $manifest, $artwork );
		$this->assertSame( $manifest['icons'], ( new \IconLibrary\BundledIconIndex( 'fluent-ui', $index ) )->manifest_icons( $compact['icons'] ) );
	}
}
