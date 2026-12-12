<?php
/**
 * Seekable, read-only bundled artwork shared with the CLI packager.
 *
 * @package IconLibrary
 */

namespace IconLibrary;

if ( ! defined( 'ABSPATH' ) && 'cli' !== PHP_SAPI ) {
	exit;
}

/**
 * A JSON array containing a directory, path buckets and an array of SVG strings.
 * Only the directory and requested buckets live for the lifetime of this reader.
 */
final class ArtworkPack {
	public const VERSION          = 1;
	public const BUCKETS          = 64;
	public const MAX_BUCKET_BYTES = 16384;
	public const MAX_RECORD_BYTES = 131072;

	/**
	 * Local stream, or null for an invalid pack.
	 *
	 * @var \SplFileObject|null
	 */
	private $file;

	/**
	 * Absolute starts of each bucket and the final artwork array.
	 *
	 * @var int[]
	 */
	private $starts = array();

	/**
	 * Encoded byte length of the artwork array.
	 *
	 * @var int
	 */
	private $size;

	/**
	 * Buckets already requested.
	 *
	 * @var array<int,array>
	 */
	private $index = array();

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
	 * Chooses a small path index. The full path, not the hash, identifies an icon.
	 *
	 * @param string $path Manifest-relative path.
	 * @return int
	 */
	public static function bucket( $path ) {
		return ord( hash( 'sha256', $path, true )[0] ) % self::BUCKETS;
	}

	/**
	 * Validates the directory against the actual file before permitting seeks.
	 *
	 * @param string $directory Absolute local family directory.
	 */
	public function __construct( $directory ) {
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
		$starts = $header[1] ?? null;
		$size   = $header[2] ?? null;
		if ( self::VERSION !== ( $header[0] ?? null ) || ! is_array( $starts ) || self::BUCKETS + 1 !== count( $starts ) || 0 !== ( $starts[0] ?? null ) || ! is_int( $size ) || $size < 2 ) {
			return;
		}

		$this->starts[] = strlen( $line );
		for ( $i = 1; $i <= self::BUCKETS; ++$i ) {
			if ( ! is_int( $starts[ $i ] ?? null ) || $starts[ $i ] <= $starts[ $i - 1 ] || $starts[ $i ] - $starts[ $i - 1 ] > self::MAX_BUCKET_BYTES ) {
				return;
			}
			$this->starts[] = strlen( $line ) + $starts[ $i ];
		}
		// The artwork array is followed by the outer closing bracket and LF.
		if ( $file->getSize() !== $this->starts[ self::BUCKETS ] + $size + 2 || 0 !== $file->fseek( -3, SEEK_END ) || "]]\n" !== $file->fread( 3 ) ) {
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
		$id = self::bucket( $path );
		if ( ! isset( $this->index[ $id ] ) ) {
			$bytes              = $this->slice( $this->starts[ $id ], $this->starts[ $id + 1 ] - $this->starts[ $id ] );
			$rows               = is_string( $bytes ) && ",\n" === substr( $bytes, -2 ) ? json_decode( substr( $bytes, 0, -2 ), true, 4 ) : null;
			$this->index[ $id ] = is_array( $rows ) ? $rows : array();
		}
		$row    = $this->index[ $id ][ $path ] ?? null;
		$offset = $row[0] ?? null;
		$length = $row[1] ?? null;
		if ( ! is_int( $offset ) || ! is_int( $length ) || $offset < 1 || $length < 3 || $length > self::MAX_RECORD_BYTES || $offset >= $this->size - $length ) {
			return null;
		}
		$data = $this->slice( $this->starts[ self::BUCKETS ] + $offset, $length );
		$svg  = null !== $data ? json_decode( $data, true, 2 ) : null;
		return is_string( $svg ) && '' !== trim( $svg ) ? $svg : null;
	}
}
