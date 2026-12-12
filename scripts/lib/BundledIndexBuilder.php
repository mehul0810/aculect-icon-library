<?php
/**
 * Generates the production index from the validated source manifest.
 *
 * @package IconLibrary
 */

namespace IconLibrary\Build;

use IconLibrary\ArtworkPack;
use IconLibrary\BundledIconIndex;
use IconLibrary\IconNameIndex;
use RuntimeException;

/** Stores shared fields once while retaining the independent source checksums. */
final class BundledIndexBuilder {
	/**
	 * Compile the index and verify all original fields in their original order.
	 *
	 * @param array $manifest Validated family manifest.
	 * @param array $artwork Exact SVG bytes keyed by path.
	 * @return array Index JSON, compact manifest and seekable artwork.
	 * @throws RuntimeException If the production format cannot reproduce the source.
	 */
	public static function build( $manifest, $artwork ) {
		$slug                     = $manifest['slug'];
		$icons                    = $manifest['icons'];
		list( $locations, $body ) = ArtworkPackBuilder::build( $artwork, $slug );
		$items                    = array();
		$aliases                  = array();
		$keywords                 = array();
		$sets                     = array();
		$categories               = array();
		foreach ( $icons as $icon ) {
			$name   = $icon['coreIconName'];
			$suffix = substr( $name, strlen( $slug ) + 1 );
			$stem   = basename( $icon['path'], '.svg' );
			if ( ! isset( $locations[ $icon['path'] ] ) ) {
				throw new RuntimeException( 'Missing or repeated artwork path: ' . $name );
			}
			$items[ $icon['variant'] ][ $stem ] = $locations[ $icon['path'] ] . $icon['label'];
			unset( $locations[ $icon['path'] ] );
			$category = array_search( $icon['categories'], $sets, true );
			if ( false === $category ) {
				$category = count( $sets );
				$sets[]   = $icon['categories'];
			}
			$categories[] = $category;
			// A null slot means the exact keyword list is already in the stem.
			$words      = explode( '-', $stem );
			$keywords[] = $icon['keywords'] === $words ? null : $icon['keywords'];
			// Current and styled names share a suffix; only exceptions need keys.
			foreach ( array_keys( IconNameIndex::names( $slug, $name, $icon['variant'], $icon['path'] ) ) as $alias ) {
				if ( substr( $alias, strpos( $alias, '/' ) + 1 ) !== $suffix ) {
					$aliases[ $alias ] = $suffix;
				}
			}
		}
		$data = array(
			'version' => BundledIconIndex::VERSION,
			'slug'    => $slug,
			'items'   => $items,
			'aliases' => $aliases,
			'legacy'  => $locations,
		);
		$json = json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $json ) ) {
			throw new RuntimeException( 'Cannot encode bundled catalog: ' . $slug );
		}
		$json             .= "\n";
		$manifest['icons'] = array(
			'index'      => hash( 'crc32b', $json ),
			'sets'       => $sets,
			'categories' => $categories,
			'keywords'   => $keywords,
			'sha256'     => base64_encode( hex2bin( implode( '', array_column( $icons, 'sha256' ) ) ) ),
		);
		$index             = new BundledIconIndex( $slug, $json );
		if ( $index->manifest_icons( $manifest['icons'] ) !== $icons ) {
			throw new RuntimeException( 'Bundled catalog cannot reproduce source icons: ' . $slug );
		}
		foreach ( $icons as $icon ) {
			$row = array( $icon['coreIconName'], $icon['label'], $icon['variant'], $icon['path'] );
			foreach ( array_keys( IconNameIndex::names( $slug, $row[0], $row[2], $row[3] ) ) as $name ) {
				if ( $index->saved_row( $name ) !== $row ) {
					throw new RuntimeException( 'Bundled catalog cannot reproduce saved name: ' . $name );
				}
			}
		}
		$header = json_encode( array( ArtworkPack::VERSION, $manifest['icons']['index'], strlen( $body ) ) );
		return array( $json, $manifest, '[' . $header . ",\n" . $body . "]\n" );
	}
}
