<?php
/** @package IconLibrary */

use IconLibrary\ArtworkPack;
use IconLibrary\Build\ArtworkPackBuilder;
use IconLibrary\ManifestLoader;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/scripts/lib/ArtworkPackBuilder.php';

/** Exercises the actual package reader, including malformed data and links. */
class ArtworkPackTest extends TestCase {
	private $root;
	private $file;

	protected function setUp(): void {
		$this->root = sys_get_temp_dir() . '/ail-pack-' . bin2hex( random_bytes( 8 ) );
		mkdir( $this->root . '/example', 0700, true );
		$this->file = $this->root . '/example/artwork.json';
	}

	protected function tearDown(): void {
		foreach ( array( $this->file, $this->root . '/example/icon.svg', $this->root . '/other.json', $this->root . '/linked' ) as $path ) {
			if ( is_link( $path ) || is_file( $path ) ) {
				unlink( $path );
			}
		}
		rmdir( $this->root . '/example' );
		rmdir( $this->root );
	}

	private function load( $bytes ) {
		file_put_contents( $this->file, $bytes );
		clearstatcache();
		return new ManifestLoader( $this->root );
	}

	public function test_packed_paths_are_exact_local_keys_and_loose_source_still_works() {
		$svg = "<svg><title>\u{2605}</title></svg>\n";
		file_put_contents( $this->root . '/example/icon.svg', 'old' );
		$this->assertSame( 'old', ( new ManifestLoader( $this->root ) )->get_svg_content( 'example', 'icon.svg' ) );
		$loader = $this->load( ArtworkPackBuilder::build( array( 'first.svg' => $svg, 'icon.svg' => '<svg/>', 'style/icon.svg' => $svg ) ) );
		$this->assertNull( $loader->get_svg_path( 'example', 'icon.svg' ) );
		$this->assertSame( '<svg/>', $loader->get_svg_content( 'example', 'icon.svg' ) );
		$this->assertSame( $svg, $loader->get_svg_content( 'example', 'style/icon.svg' ) );
		$this->assertSame( $svg, $loader->get_svg_content( 'example', 'first.svg' ) );
		$this->assertNull( $loader->get_svg_content( '../example', 'icon.svg' ) );
		foreach ( array( '../icon.svg', '/icon.svg', './icon.svg', 'style\icon.svg', 'icon.svg.php', "icon.svg\0", 'missing.svg', 'php://input', array() ) as $path ) {
			$this->assertNull( $loader->get_svg_content( 'example', $path ) );
		}
	}

	public function test_invalid_directory_or_record_never_uses_stale_files() {
		file_put_contents( $this->root . '/example/icon.svg', 'old' );
		$pack = ArtworkPackBuilder::build( array( 'icon.svg' => '<svg/>' ) );
		$this->assertStringContainsString( '"icon.svg":[1,8]', $pack );
		foreach ( array(
			'',
			'[]',
			str_repeat( '0', 1200 ) . $pack,
			substr( $pack, 0, -1 ),
			$pack . 'junk',
			str_replace( '[[1,[0,', '[[2,[0,', $pack ),
			str_replace( '[[1,[0,', '[[1,[9,', $pack ),
			str_replace( '[1,8]', '[0,8]', $pack ),
			str_replace( '[1,8]', '[1,9]', $pack ),
			str_replace( '[1,8]', '[1,0]', $pack ),
			str_replace( '[1,8]', '[1,7]', $pack ),
			str_replace( '[1,8]', 'false', $pack ),
			str_replace( '"<svg/>"', 'null    ', $pack ),
		) as $invalid ) {
			$this->assertNotSame( $pack, $invalid );
			$this->assertNull( $this->load( $invalid )->get_svg_content( 'example', 'icon.svg' ) );
		}
	}

	public function test_links_to_other_packs_or_family_directories_are_rejected() {
		$content = ArtworkPackBuilder::build( array( 'icon.svg' => '<svg/>' ) );
		$loader  = $this->load( $content );
		symlink( $this->root . '/example', $this->root . '/linked' );
		$this->assertNull( $loader->get_svg_content( 'linked', 'icon.svg' ) );
		rename( $this->file, $this->root . '/other.json' );
		symlink( $this->root . '/other.json', $this->file );
		$this->assertNull( $loader->get_svg_content( 'example', 'icon.svg' ) );
	}

	public function test_only_the_requested_bucket_is_decoded() {
		$this->assertNotSame( ArtworkPack::bucket( 'one.svg' ), ArtworkPack::bucket( 'two.svg' ) );
		$pack = ArtworkPackBuilder::build( array( 'one.svg' => '<svg/>', 'two.svg' => '<svg></svg>' ) );
		// Damage an unrelated bucket without changing its size.
		$loader = $this->load( str_replace( '"two.svg":', '"two.svg"!', $pack ) );
		$this->assertSame( '<svg/>', $loader->get_svg_content( 'example', 'one.svg' ) );
		$this->assertNull( $loader->get_svg_content( 'example', 'two.svg' ) );
	}

	public function test_builder_rejects_oversize_records() {
		$this->expectException( RuntimeException::class );
		ArtworkPackBuilder::build( array( 'icon.svg' => str_repeat( 'x', ArtworkPack::MAX_RECORD_BYTES ) ) );
	}
}
