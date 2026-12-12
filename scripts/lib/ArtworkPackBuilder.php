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
	 * @return array Fixed-width locations by path, and a JSON array of SVG strings.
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
		$locations = array();
		$unique    = array();
		$art       = '[';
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
			$record = $unique[ $digest ];
			// One fixed prefix per label keeps PHP from allocating a nested array per icon.
			$location = sprintf( '%07x%05x', $record['offset'], $record['length'] );
			if ( strlen( $location ) !== ArtworkPack::LOCATION_BYTES ) {
				throw new RuntimeException( 'Artwork location exceeds format limits.' );
			}
			$locations[ $path ] = $location;
		}
		ksort( $locations, SORT_STRING );
		return array( $locations, $art . ']' );
	}
}
