<?php
/**
 * Strictly validate the pinned Keyline Stroke presentation.
 *
 * @package IconLibrary
 */

/** Build-only validation; does not expand or change source geometry. */
final class KeylineGeometry {
	/**
	 * Preserve Core-compatible paths and reject unhandled presentation.
	 *
	 * @param string $svg Source SVG.
	 * @return string Normalized SVG.
	 * @throws RuntimeException For unhandled presentation or geometry.
	 */
	public static function normalize( $svg ) {
		if ( ! is_string( $svg ) || preg_match( '/<!|<\?/', $svg ) ) {
			throw new RuntimeException( 'Invalid SVG declarations.' );
		}
		$dom = new DOMDocument();
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM properties.
		if ( ! $dom->loadXML( $svg, LIBXML_NONET | LIBXML_NOBLANKS ) || 'svg' !== $dom->documentElement->tagName ) {
			throw new RuntimeException( 'Invalid SVG.' );
		}
		$root        = $dom->documentElement;
		$base        = array(
			'xmlns'   => 'http://www.w3.org/2000/svg',
			'width'   => '24',
			'height'  => '24',
			'viewBox' => '0 0 24 24',
			'fill'    => 'none',
		);
		$stroke      = array(
			'stroke'          => 'currentColor',
			'stroke-width'    => '2',
			'stroke-linecap'  => 'round',
			'stroke-linejoin' => 'round',
		);
		$stroke_root = $root->hasAttribute( 'stroke' );
		$expected    = $stroke_root ? array_merge( $base, $stroke ) : $base;
		foreach ( $root->attributes as $attr ) {
			if ( ! isset( $expected[ $attr->name ] ) || $attr->value !== $expected[ $attr->name ] ) {
				throw new RuntimeException( 'Unsupported root attribute: ' . $attr->name );
			}
		}
		foreach ( $expected as $name => $value ) {
			if ( $root->getAttribute( $name ) !== $value ) {
				throw new RuntimeException( 'Missing root attribute: ' . $name );
			}
		}
		foreach ( $root->childNodes as $path ) {
			if ( ! $path instanceof DOMElement || 'path' !== $path->tagName || $path->childNodes->length || ! $path->hasAttribute( 'd' ) || '' === trim( $path->getAttribute( 'd' ) ) ) {
				throw new RuntimeException( 'Unsupported geometry.' );
			}
			foreach ( $path->attributes as $attr ) {
				if ( 'd' === $attr->name || ( 'fill' === $attr->name && in_array( $attr->value, array( 'none', 'currentColor' ), true ) ) || ( 'stroke' === $attr->name && 'none' === $attr->value ) ) {
					continue;
				}
				throw new RuntimeException( 'Unsupported path attribute: ' . $attr->name );
			}
			$fill = $path->getAttribute( 'fill' );
			$none = 'none' === $path->getAttribute( 'stroke' );
			if ( ( $none && 'currentColor' !== $fill ) || ( ! $stroke_root && 'currentColor' !== $fill ) || ( $stroke_root && 'currentColor' === $fill && ! $none ) ) {
				throw new RuntimeException( 'Unhandled filled-path presentation.' );
			}
		}
		return IconLibrary\Build\CollectionBuild::normalize_svg( $dom->saveXML( $root ), true );
	}
}
