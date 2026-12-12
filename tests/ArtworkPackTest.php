<?php
/**
 * Tests for seekable artwork storage.
 *
 * @package IconLibrary
 */

use IconLibrary\ArtworkPack;
use IconLibrary\Build\ArtworkPackBuilder;
use IconLibrary\ManifestLoader;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/scripts/lib/ArtworkPackBuilder.php';

/** Exercises the actual package reader, including malformed data and links. */
class ArtworkPackTest extends TestCase {
	/** Temporary collection directory.
	 *
	 * @var string
	 */
	private $root;

	/** Path to the test pack.
	 *
	 * @var string
	 */
	private $file;

	/** Creates an isolated family directory for each test. */
	protected function setUp(): void {
		$this->root = sys_get_temp_dir() . '/ail-pack-' . bin2hex( random_bytes( 8 ) );
		mkdir( $this->root . '/example', 0700, true );
		$this->file = $this->root . '/example/artwork.json';
	}

	/** Removes just the fixture and any symlinks created by the test. */
	protected function tearDown(): void {
		foreach ( array( $this->file, $this->root . '/example/catalog-index.json', $this->root . '/example/icon.svg', $this->root . '/other.json', $this->root . '/linked' ) as $path ) {
			if ( is_link( $path ) || is_file( $path ) ) {
				unlink( $path );
			}
		}
		rmdir( $this->root . '/example' );
		rmdir( $this->root );
	}

	/**
	 * Open a fresh loader with a specific on-disk pack.
	 *
	 * @param string $bytes Pack contents.
	 * @return ManifestLoader
	 */
	private function load( $bytes ) {
		file_put_contents( $this->file, $bytes );
		clearstatcache();
		return new ManifestLoader( $this->root );
	}

	/**
	 * Bind synthetic legacy paths to an artwork payload.
	 *
	 * @param array  $records Test SVGs.
	 * @param string $location Optional invalid first offset for boundary tests.
	 * @return string
	 */
	private function pack( $records, $location = null ) {
		list( $locations, $body ) = ArtworkPackBuilder::build( $records );
		if ( null !== $location ) {
			$locations['icon.svg'] = $location;
		}
		$catalog = json_encode(
			array(
				'version' => \IconLibrary\BundledIconIndex::VERSION,
				'slug'    => 'example',
				'items'   => array(),
				'aliases' => array(),
				'legacy'  => $locations,
			)
		);
		file_put_contents( $this->root . '/example/catalog-index.json', $catalog );
		return '[' . json_encode( array( ArtworkPack::VERSION, hash( 'crc32b', $catalog ), strlen( $body ) ) ) . ",\n" . $body . "]\n";
	}

	/** Loose source files must not override the shipped artwork. */
	public function test_packed_paths_are_exact_local_keys_and_loose_source_still_works() {
		$svg = "<svg><title>\u{2605}</title></svg>\n";
		file_put_contents( $this->root . '/example/icon.svg', 'old' );
		$this->assertSame( 'old', ( new ManifestLoader( $this->root ) )->get_svg_content( 'example', 'icon.svg' ) );
		$loader = $this->load(
			$this->pack(
				array(
					'first.svg'      => $svg,
					'icon.svg'       => '<svg/>',
					'style/icon.svg' => $svg,
				)
			)
		);
		$this->assertNull( $loader->get_svg_path( 'example', 'icon.svg' ) );
		$this->assertSame( '<svg/>', $loader->get_svg_content( 'example', 'icon.svg' ) );
		$this->assertSame( $svg, $loader->get_svg_content( 'example', 'style/icon.svg' ) );
		$this->assertSame( $svg, $loader->get_svg_content( 'example', 'first.svg' ) );
		$this->assertNull( $loader->get_svg_content( '../example', 'icon.svg' ) );
		foreach ( array( '../icon.svg', '/icon.svg', './icon.svg', 'style\icon.svg', 'icon.svg.php', "icon.svg\0", 'missing.svg', 'php://input', array() ) as $path ) {
			$this->assertNull( $loader->get_svg_content( 'example', $path ) );
		}
	}

	/** Malformed packs must fail closed even alongside old SVG files. */
	public function test_invalid_directory_or_record_never_uses_stale_files() {
		file_put_contents( $this->root . '/example/icon.svg', 'old' );
		$pack = $this->pack( array( 'icon.svg' => '<svg/>' ) );
		$this->assertSame( '<svg/>', $this->load( $pack )->get_svg_content( 'example', 'icon.svg' ) );
		foreach ( array(
			'',
			'[]',
			str_repeat( '0', 1200 ) . $pack,
			substr( $pack, 0, -1 ),
			$pack . 'junk',
			str_replace( '[[2,', '[[3,', $pack ),
			str_replace( '[[2,"', '[[2,"bad', $pack ),
			str_replace( ',10]', ',9]', $pack ),
			str_replace( '"<svg/>"', 'null    ', $pack ),
		) as $invalid ) {
			$this->assertNotSame( $pack, $invalid );
			$this->assertNull( $this->load( $invalid )->get_svg_content( 'example', 'icon.svg' ) );
		}
		foreach ( array( '000000000008', '000000100009', '000000100000', '000000100007', '0000001fffff', '0000001xyz00', false ) as $invalid ) {
			$bytes = $this->pack( array( 'icon.svg' => '<svg/>' ), $invalid );
			$this->assertNull( $this->load( $bytes )->get_svg_content( 'example', 'icon.svg' ) );
		}
		unlink( $this->file );
		$this->assertNull( ( new ManifestLoader( $this->root ) )->get_svg_content( 'example', 'icon.svg' ) );
	}

	/** Links cannot redirect a lookup to another family. */
	public function test_links_to_other_packs_or_family_directories_are_rejected() {
		$content = $this->pack( array( 'icon.svg' => '<svg/>' ) );
		$loader  = $this->load( $content );
		symlink( $this->root . '/example', $this->root . '/linked' );
		$this->assertNull( $loader->get_svg_content( 'linked', 'icon.svg' ) );
		rename( $this->file, $this->root . '/other.json' );
		symlink( $this->root . '/other.json', $this->file );
		$this->assertNull( $loader->get_svg_content( 'example', 'icon.svg' ) );
	}

	/** A lookup does not depend on unrelated SVG records. */
	public function test_only_the_requested_record_is_decoded() {
		$pack = $this->pack(
			array(
				'one.svg' => '<svg/>',
				'two.svg' => '<svg></svg>',
			)
		);
		// Damage an unrelated SVG without changing its size.
		$loader = $this->load( str_replace( '"<svg></svg>"', 'x<svg></svg>x', $pack ) );
		$this->assertSame( '<svg/>', $loader->get_svg_content( 'example', 'one.svg' ) );
		$this->assertNull( $loader->get_svg_content( 'example', 'two.svg' ) );
	}

	/** Identical artwork must not depend on input order. */
	public function test_reordered_and_duplicate_artwork_produces_identical_bytes() {
		$records = array(
			'z.svg' => '<svg/>',
			'a.svg' => '<svg></svg>',
		);
		for ( $i = 0; $i <= 64; $i++ ) {
			$records[ $i . '.svg' ] = '<svg/>';
		}
		$records['outline/a.svg'] = '<svg>outline</svg>';
		$records['solid/a.svg']   = '<svg>solid</svg>';
		foreach ( array( 'heroicons', 'font-awesome', 'rune', 'tabler-icons' ) as $family ) {
			$pack = ArtworkPackBuilder::build( $records, $family );
			$this->assertSame( $pack, ArtworkPackBuilder::build( array_reverse( $records, true ), $family ) );
			$this->assertSame( 1, substr_count( $pack[1], '"<svg/>"' ) );
		}
		$this->expectException( RuntimeException::class );
		$this->pack( array( 'invalid.svg' => array() ) + $records );
	}

	/** Encoded records must fit the reader's byte limit. */
	public function test_builder_rejects_oversize_records() {
		$this->expectException( RuntimeException::class );
		$this->pack( array( 'icon.svg' => str_repeat( 'x', ArtworkPack::MAX_RECORD_BYTES ) ) );
	}
}
