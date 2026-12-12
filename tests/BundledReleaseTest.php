<?php
/**
 * Verifies the release bundle's built-in collection inventory.
 *
 * @package IconLibrary
 */

use IconLibrary\CollectionRegistry;
use IconLibrary\CustomIconRepository;
use IconLibrary\ManifestLoader;
use IconLibrary\SvgSanitizer;
use PHPUnit\Framework\TestCase;

/** Bundled release tests. */
class BundledReleaseTest extends TestCase {
	/** New imports must not reintroduce screened marks under another style. */
	public function test_curated_additions_omit_flagged_symbols() {
		$loader = new ManifestLoader( ICON_LIBRARY_DIR . 'assets/icons' );
		foreach ( array( 'fluent-ui', 'hugeicons', 'keyline', 'lucide' ) as $slug ) {
			$manifest = $loader->get_manifest( $slug );
			foreach ( $manifest['icons'] as $icon ) {
				$stem = basename( $icon['path'], '.svg' );
				$this->assertDoesNotMatchRegularExpression(
					'/(^|-)(airplay|airpods|app-store|approvals-app|bluetooth|cast|creative-commons|document-pdf|document-word|fluent|ios|javascript|mac|nfc|phone-link-setup|vision-pro)(-|$)/',
					$stem
				);
				$this->assertDoesNotMatchRegularExpression( '/^(?:(?:speaker|tv|video)-)?usb(?:-off|-stick|-plug)?(?:-24)?$/', $stem );
			}
		}
	}

	/** Provider discovery does not persist inferred compatibility ownership. */
	public function test_provider_discovery_does_not_write_legacy_ownership() {
		unset( $GLOBALS['icon_library_test_options'][ IconLibrary\Plugin::OPTION_LEGACY_COLLECTIONS ] );
		$GLOBALS['icon_library_test_options'][ IconLibrary\Plugin::OPTION_ENABLED_COLLECTIONS ] = array();
		$jobs = $this->getMockBuilder( IconLibrary\LibraryJobStore::class )->disableOriginalConstructor()->getMock();
		$jobs->expects( $this->once() )->method( 'all_library_ids' )->willReturn( array() );
		$repository = new IconLibrary\InstalledLibraryRepository( $jobs );

		$this->assertSame( array(), $repository->register_providers( array() ) );
		$this->assertFalse( array_key_exists( IconLibrary\Plugin::OPTION_LEGACY_COLLECTIONS, $GLOBALS['icon_library_test_options'] ) );
	}

	/** All bundled families are discoverable and disabled by default. */
	public function test_release_bundle_contains_all_discoverable_disabled_families() {
		$GLOBALS['icon_library_test_options'][ IconLibrary\Plugin::OPTION_ENABLED_COLLECTIONS ] = array();
		$loader   = new ManifestLoader( ICON_LIBRARY_DIR . 'assets/icons' );
		$registry = new CollectionRegistry( $loader, new CustomIconRepository( new SvgSanitizer() ) );
		$slugs    = $loader->get_collection_slugs();

		$this->assertSame(
			array( 'bootstrap-icons', 'fluent-ui', 'font-awesome', 'heroicons', 'hugeicons', 'iconoir', 'ionicons', 'keyline', 'lucide', 'material-icons', 'phosphor', 'radix', 'rune', 'tabler-icons' ),
			$slugs
		);
		$this->assertSame( $slugs, array_keys( $registry->get_collections() ) );
		$this->assertSame( array(), $registry->get_enabled_collection_slugs() );

		foreach ( $slugs as $slug ) {
			$this->assertNotNull( $registry->get_manifest( $slug ), $slug );
			$this->assertFalse( $registry->get_collection( $slug )['enabled'], $slug );
		}
	}
}
