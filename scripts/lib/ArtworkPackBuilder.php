<?php
/**
 * Builds deterministic per-family packed SVG artwork.
 *
 * @package IconLibrary
 */

namespace IconLibrary\Build;

use IconLibrary\ArtworkPack;
use RuntimeException;

/** Build-only encoder shared with the bundled package command. */
final class ArtworkPackBuilder {
	/**
	 * Encodes relative paths mapped to exact SVG byte strings.
	 *
	 * @param array  $records Artwork indexed by relative path.
	 * @param string $family Family slug for the measured compression order.
	 * @return string Packed, seekable JSON.
	 * @throws RuntimeException When artwork cannot be represented safely.
	 */
	public static function build( $records, $family = '' ) {
		foreach ( $records as $path => $content ) {
			if ( ! ArtworkPack::is_valid_path( $path ) || ! is_string( $content ) || '' === $content ) {
				throw new RuntimeException( 'Invalid artwork record.' );
			}
		}
		// Keep styles of the same icon in the ZIP compressor's sliding window.
		// Measured exceptions compress better by style directory or SVG prefix.
		if ( 'font-awesome' === $family ) {
			ksort( $records, SORT_STRING );
		} elseif ( 'rune' === $family || 'tabler-icons' === $family ) {
			asort( $records, SORT_STRING );
		} else {
			uksort(
				$records,
				static function ( $left, $right ) {
					$order = strcmp( basename( $left ), basename( $right ) );
					return 0 === $order ? strcmp( $left, $right ) : $order;
				}
			);
		}
		$buckets = array_fill( 0, ArtworkPack::BUCKETS, array() );
		$unique  = array();
		$art     = '[';
		foreach ( $records as $path => $content ) {
			$digest = hash( 'sha256', $content );
			if ( isset( $unique[ $digest ] ) && $unique[ $digest ]['content'] !== $content ) {
				throw new RuntimeException( 'Artwork hash collision.' );
			}
			if ( ! isset( $unique[ $digest ] ) ) {
				$encoded = json_encode( $content, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
				if ( ! is_string( $encoded ) || strlen( $encoded ) > ArtworkPack::MAX_RECORD_BYTES ) {
					throw new RuntimeException( 'Artwork record exceeds format limits.' );
				}
				if ( '[' !== $art ) {
					$art .= ',';
				}
				$unique[ $digest ] = array(
					'content' => $content,
					'offset'  => strlen( $art ),
					'length'  => strlen( $encoded ),
				);
				$art              .= $encoded;
			}
			$buckets[ ArtworkPack::bucket( $path ) ][ $path ] = array( $unique[ $digest ]['offset'], $unique[ $digest ]['length'] );
		}
		$art   .= ']';
		$lines  = '';
		$starts = array( 0 );
		foreach ( $buckets as $bucket ) {
			ksort( $bucket, SORT_STRING );
			$line = json_encode( (object) $bucket, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			if ( ! is_string( $line ) || strlen( $line ) + 2 > ArtworkPack::MAX_BUCKET_BYTES ) {
				throw new RuntimeException( 'Artwork index bucket exceeds format limits.' );
			}
			$lines   .= $line . ",\n";
			$starts[] = strlen( $lines );
		}
		$header = json_encode( array( ArtworkPack::VERSION, $starts, strlen( $art ) ), JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $header ) ) {
			throw new RuntimeException( 'Artwork header could not be encoded.' );
		}
		return '[' . $header . ",\n" . $lines . $art . "]\n";
	}
}
