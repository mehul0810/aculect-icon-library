<?php
/** @package IconLibrary */

use IconLibrary\CollectionRegistry;
use IconLibrary\CoreIconRegistrar;
use PHPUnit\Framework\TestCase;

class BoundedPickerTest extends TestCase {
	private $before;
	private $collections;
	private $version;

	protected function setUp(): void {
		$this->before = WP_Icons_Registry::get_instance()->get_registered_icons();
		$this->collections = $GLOBALS['icon_library_test_registered']['collections'];
		$this->version = $GLOBALS['icon_library_test_wp_version'];
		foreach ( $this->before as $icon ) { wp_unregister_icon( $icon['name'] ); }
	}

	protected function tearDown(): void {
		foreach ( WP_Icons_Registry::get_instance()->get_registered_icons() as $icon ) { wp_unregister_icon( $icon['name'] ); }
		foreach ( $this->before as $icon ) { WP_Icons_Registry::get_instance()->set_registered_icon( $icon['name'], $icon ); }
		$GLOBALS['icon_library_test_registered']['collections'] = $this->collections;
		$GLOBALS['icon_library_test_wp_version'] = $this->version;
	}

	private function fixture( $reads, $enabled = true, $icons = null ) {
		if ( null === $icons ) {
			$icons = array();
			for ( $i = 0; $i < 121; $i++ ) {
				$icons[] = array( 'coreIconName' => 'bounded/item-' . sprintf( '%03d', $i ), 'label' => 'Icon ' . $i, 'path' => $i . '.svg', 'variant' => 'solid' );
			}
		}
		$manifest = array( 'name' => 'Bounded', 'variants' => array( array( 'slug' => 'solid', 'label' => 'Solid' ), array( 'slug' => 'outline', 'label' => 'Outline' ) ), 'icons' => $icons );
		$registry = $this->getMockBuilder( CollectionRegistry::class )->disableOriginalConstructor()->getMock();
		$registry->method( 'get_enabled_collection_slugs' )->willReturn( $enabled ? array( 'bounded' ) : array() );
		$registry->method( 'get_available_collection_slugs' )->willReturn( array( 'bounded' ) );
		$registry->method( 'get_enabled_variants' )->willReturn( array( 'solid' ) );
		$registry->method( 'get_manifest' )->willReturn( $manifest );
		$registry->expects( $this->exactly( $reads ) )->method( 'get_svg_path' )->willReturn( null );
		$registry->expects( $this->exactly( $reads ) )->method( 'get_svg_content' )->willReturn( '<svg><path d="M0 0"/></svg>' );
		return new CoreIconRegistrar( $registry );
	}

	public function test_counts_entire_catalog_but_reads_only_requested_page_artwork() {
		$data = $this->fixture( 48 )->get_picker_page( '', '', 2, 48 );
		$this->assertSame( 121, $data['total'] );
		$this->assertCount( 48, $data['items'] );
		$this->assertSame( 'bounded-solid/item-048', $data['items'][0]['name'] );
		$this->assertSame( 'bounded-solid/item-095', $data['items'][47]['name'] );
		$this->assertArrayNotHasKey( 'file_path', $data['items'][0] );
	}

	public function test_selected_late_icon_and_search_never_load_unrelated_artwork() {
		// The selected icon is already registered. Only a different search
		// result should add one read to the final page's 25.
		$core = $this->fixture( 26 );
		$data = $core->get_picker_page( 'bounded-solid', '', 0, 48, 'bounded-solid/item-120' );
		$this->assertSame( 3, $data['page'] );
		$this->assertCount( 25, $data['items'] );
		$selected = $data['items'][24];
		$data = $core->get_picker_page( '', 'ITEM-120', 0, 48 );
		$this->assertSame( 1, $data['total'] );
		$this->assertSame( 'bounded-solid/item-120', $data['items'][0]['name'] );
		$this->assertSame( $selected, $data['items'][0] );
		$data = $core->get_picker_page( '', 'ITEM-001', 0, 48 );
		$this->assertSame( array( 'bounded-solid/item-001' ), array_column( $data['items'], 'name' ) );
	}

	public function test_disabled_collection_stays_absent_and_external_provider_is_preserved() {
		wp_register_icon_collection( 'external-picker', array( 'label' => 'External' ) );
		wp_register_icon( 'external-picker/one', array( 'label' => 'External one', 'content' => '<svg><path d="M0 0"/></svg>' ) );
		$data = $this->fixture( 0, false )->get_picker_page();
		$this->assertSame( 1, $data['total'] );
		$this->assertSame( 'external-picker/one', $data['items'][0]['name'] );
	}

	/** @dataProvider core_rest_searches */
	public function test_core_rest_search_loads_only_matching_artwork( $route, $search, $expected ) {
		$before = $GLOBALS['icon_library_test_capabilities'];
		$GLOBALS['icon_library_test_capabilities']['edit_posts'] = true;
		try {
			$core = $this->fixture( count( $expected ) );
			$core->prepare_core_icon_request( null, null, new WP_REST_Request( 'GET', $route, array( 'search' => $search ) ) );
			$icons = WP_Icons_Registry::get_instance()->get_registered_icons();
			$this->assertSame( $expected, array_column( $icons, 'name' ) );
		} finally {
			$GLOBALS['icon_library_test_capabilities'] = $before;
		}
	}

	public function core_rest_searches() {
		return array(
			array( '/wp/v2/icons', ' ITEM-120 ', array( 'bounded-solid/item-120' ) ),
			array( '/wp/v2/icons/bounded-solid', 'Icon 98', array( 'bounded-solid/item-098' ) ),
			array( '/wp/v2/icons', 'solid/item-021', array( 'bounded-solid/item-021' ) ),
			array( '/wp/v2/icons/bounded-solid', 'not-found', array() ),
		);
	}

	public function test_registered_keywords_match_before_paging_without_changing_returned_artwork() {
		wp_register_icon_collection( 'mail', array( 'label' => 'Mail' ) );
		wp_register_icon( 'mail/one', array( 'label' => 'Envelope', 'keywords' => array( 'letter', "\u{03A9}mega" ) ) );
		wp_register_icon( 'mail/two', array( 'label' => 'Stamp', 'keywords' => array( 'letter' ) ) );
		wp_register_icon( 'mail/three', array( 'label' => 'Other' ) );
		$core = $this->fixture( 0, false );

		$data = $core->get_picker_page( 'mail', 'LETTER', 2, 1 );
		$this->assertSame( 2, $data['total'] );
		$this->assertSame( 2, $data['total_pages'] );
		$this->assertSame( array( 'mail/two' ), array_column( $data['items'], 'name' ) );
		$this->assertArrayNotHasKey( 'keywords', $data['items'][0] );

		$data = $core->get_picker_page( '', "\u{03C9}mega", 1, 48 );
		$this->assertSame( array( 'mail/one' ), array_column( $data['items'], 'name' ) );
	}

	public function test_wordpress_72_picker_only_includes_public_registered_collections() {
		$GLOBALS['icon_library_test_wp_version'] = '7.2-RC3';
		wp_register_icon_collection( 'public-picker', array( 'label' => 'Public' ) );
		wp_register_icon_collection( 'private-picker', array( 'label' => 'Private', 'public' => false ) );
		foreach ( array( 'public-picker/one', 'public-picker/two', 'private-picker/one', 'missing-picker/one' ) as $name ) {
			wp_register_icon( $name, array( 'label' => $name, 'content' => '<svg><path d="M0 0"/></svg>' ) );
		}

		$core = $this->fixture( 0, false );
		$all = $core->get_picker_page( '', '', 1, 1 );
		$this->assertSame( 2, $all['total'] );
		$this->assertSame( 2, $all['total_pages'] );
		$this->assertSame( 'public-picker/one', $all['items'][0]['name'] );
		$selected = $core->get_picker_page( '', '', 0, 1, 'public-picker/two' );
		$this->assertSame( 2, $selected['page'] );
		$this->assertSame( 'public-picker/two', $selected['items'][0]['name'] );
		$this->assertSame( 0, $core->get_picker_page( 'private-picker', '', 1, 48 )['total'] );
		$this->assertSame( 0, $core->get_picker_page( '', 'private-picker', 1, 48 )['total'] );
	}

	public function test_private_collection_collision_hides_bundled_picker_rows_without_loading_artwork() {
		$GLOBALS['icon_library_test_wp_version'] = '7.2-RC3';
		wp_register_icon_collection( 'bounded-solid', array( 'label' => 'Private collision', 'public' => false ) );
		$core = $this->fixture( 0 );
		$this->assertSame( 0, $core->get_picker_page( '', '', 1, 48 )['total'] );
		$this->assertSame( 0, $core->get_picker_page( 'bounded-solid', '', 1, 48 )['total'] );
	}

	public function test_wordpress_71_preserves_existing_unregistered_collection_discovery() {
		$GLOBALS['icon_library_test_wp_version'] = '7.1.2';
		wp_register_icon( 'missing-picker/one', array( 'label' => 'One', 'content' => '<svg><path d="M0 0"/></svg>' ) );
		$data = $this->fixture( 0, false )->get_picker_page();
		$this->assertSame( 1, $data['total'] );
		$this->assertSame( 'missing-picker/one', $data['items'][0]['name'] );
	}

	public function test_retained_and_disabled_style_metadata_cannot_be_selected() {
		$icons = array(
			array( 'coreIconName' => 'bounded/active', 'label' => 'Active', 'path' => 'active.svg', 'variant' => 'solid' ),
			array( 'coreIconName' => 'bounded/archived', 'label' => 'Archived', 'path' => 'archived.svg', 'variant' => 'solid', 'archived' => true ),
			array( 'coreIconName' => 'bounded/disabled', 'label' => 'Disabled', 'path' => 'disabled.svg', 'variant' => 'outline' ),
		);
		$data = $this->fixture( 1, true, $icons )->get_picker_page( '', '', 1, 500 );
		$this->assertSame( 48, $data['per_page'] );
		$this->assertSame( 1, $data['total'] );
		$this->assertSame( 'bounded-solid/active', $data['items'][0]['name'] );
	}

	public function test_unsupported_registry_shape_fails_closed() {
		wp_register_icon( 'external-invalid/one', array( 'label' => array(), 'content' => '<svg/>' ) );
		$data = $this->fixture( 0, false )->get_picker_page();
		$this->assertInstanceOf( WP_Error::class, $data );
		$this->assertSame( 'icon_library_picker_registry_unsupported', $data->get_error_code() );
	}

	public function test_real_core_registry_keeps_external_artwork_lazy() {
		$script = __DIR__ . '/fixtures/real-core-picker.php';
		$process = proc_open( array( PHP_BINARY, $script ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		$this->assertIsResource( $process );
		$output = stream_get_contents( $pipes[1] );
		$error = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$this->assertSame( 0, proc_close( $process ), $error . $output );
		$this->assertStringContainsString( 'lazy and bounded', $output );
	}

	public function test_final_core_registry_fails_before_adapter_autoload() {
		$process = proc_open( array( PHP_BINARY, __DIR__ . '/fixtures/final-core-picker.php' ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		$this->assertIsResource( $process );
		$output = stream_get_contents( $pipes[1] );
		$error = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$this->assertSame( 0, proc_close( $process ), $error . $output );
		$this->assertStringContainsString( 'before adapter autoload', $output );
	}
}
