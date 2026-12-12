<?php
/**
 * Seekable, read-only bundled artwork shared with the CLI packager.
 *
 * @package IconLibrary
 */

namespace IconLibrary;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Reads just the requested SVG slice, using the family's existing catalog. */
final class ArtworkPack {
	public const VERSION          = 2;
	public const LOCATION_BYTES   = 12;
	public const MAX_RECORD_BYTES = 131072;

	/** Open local stream, or null for an invalid pack.
	 *
	 * @var \SplFileObject|null
	 */
	private $file;

	/** Byte offset of the SVG array.
	 *
	 * @var int
	 */
	private $start;

	/** Encoded array length.
	 *
	 * @var int
	 */
	private $size;

	/** Index bound to this artwork file.
	 *
	 * @var BundledIconIndex
	 */
	private $index;

	/**
	 * Requires the same relative SVG keys at build time and at runtime.
	 *
	 * @param string $path Manifest-relative SVG path.
	 * @return bool
	 */
	public static function is_valid_path( $path ) {
		return is_string( $path ) && false === strpos( $path, '..' ) && 1 === preg_match( '~^(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_.-]+\.svg$~D', $path );
	}

	/**
	 * Check the catalog binding and file bounds before allowing any seeks.
	 *
	 * @param string           $directory Family directory.
	 * @param BundledIconIndex $index     Shared family index.
	 */
	public function __construct( $directory, BundledIconIndex $index ) {
		$path = $directory . '/artwork.json';
		if ( is_link( $directory ) || is_link( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
			return;
		}
		try {
			$file = new \SplFileObject( $path, 'rb' );
			$file->setMaxLineLen( 1024 );
			$line = $file->fgets();
		} catch ( \RuntimeException $error ) {
			return;
		}
		if ( ! is_string( $line ) || '[' !== ( $line[0] ?? '' ) || ",\n" !== substr( $line, -2 ) ) {
			return;
		}
		$header = json_decode( substr( $line, 1, -2 ), true, 4 );
		$size   = $header[2] ?? null;
		if ( self::VERSION !== ( $header[0] ?? null ) || ! $index->matches( $header[1] ?? null ) || ! is_int( $size ) || $size < 2 ) {
			return;
		}
		$this->start = strlen( $line );
		$this->index = $index;
		// The artwork array is followed by the outer closing bracket and LF.
		if ( $file->getSize() !== $this->start + $size + 2 || 0 !== $file->fseek( -3, SEEK_END ) || "]]\n" !== $file->fread( 3 ) ) {
			return;
		}
		$this->size = $size;
		$this->file = $file;
	}

	/**
	 * Reads a bounded slice. Never pass a manifest path to the filesystem.
	 *
	 * @param int $offset Absolute offset.
	 * @param int $length Byte count.
	 * @return string|null
	 */
	private function slice( $offset, $length ) {
		if ( 0 !== $this->file->fseek( $offset ) ) {
			return null;
		}
		$data = $this->file->fread( $length );
		return is_string( $data ) && strlen( $data ) === $length ? $data : null;
	}

	/**
	 * Retrieves a single exact SVG string, leaving sanitization to the consumer.
	 *
	 * @param string $path Manifest-relative SVG path.
	 * @return string|null
	 */
	public function read( $path ) {
		if ( ! $this->file || ! self::is_valid_path( $path ) ) {
			return null;
		}
		$row    = $this->index->location( $path );
		$offset = $row[0] ?? null;
		$length = $row[1] ?? null;
		if ( ! is_int( $offset ) || ! is_int( $length ) || $offset < 1 || $length < 3 || $length > self::MAX_RECORD_BYTES || $offset >= $this->size - $length ) {
			return null;
		}
		$data = $this->slice( $this->start + $offset, $length );
		$svg  = null !== $data ? json_decode( $data, true, 2 ) : null;
		return is_string( $svg ) && '' !== trim( $svg ) ? $svg : null;
	}
}
