<?php
/**
 * Translate Lucide primitives to equivalent paths without expanding strokes.
 *
 * @package IconLibrary
 */

/** Safe primitive conversion for the pinned Lucide source. */
final class LucideGeometry {
	/**
	 * Convert one trusted pinned SVG with strict structural checks.
	 *
	 * @param string $svg Upstream SVG.
	 * @return string Normalized stroked paths.
	 * @throws RuntimeException For unsupported input.
	 */
	public static function convert( $svg ) {
		if ( ! is_string( $svg ) || preg_match( '/<!|<\?/', $svg ) ) {
			throw new RuntimeException( 'Invalid SVG declarations.' );
		}
		$dom = new DOMDocument();
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM exposes these property names.
		if ( ! $dom->loadXML( $svg, LIBXML_NONET | LIBXML_NOBLANKS ) || 'svg' !== $dom->documentElement->tagName ) {
			throw new RuntimeException( 'Invalid SVG.' );
		}
		$root     = $dom->documentElement;
		$expected = array(
			'xmlns'           => 'http://www.w3.org/2000/svg',
			'width'           => '24',
			'height'          => '24',
			'viewBox'         => '0 0 24 24',
			'fill'            => 'none',
			'stroke'          => 'currentColor',
			'stroke-width'    => '2',
			'stroke-linecap'  => 'round',
			'stroke-linejoin' => 'round',
		);
		foreach ( $root->attributes as $attr ) {
			if ( ! isset( $expected[ $attr->name ] ) || $expected[ $attr->name ] !== $attr->value ) {
				throw new RuntimeException( 'Unexpected root presentation: ' . $attr->name );
			}
		}
		foreach ( $expected as $key => $value ) {
			if ( $root->getAttribute( $key ) !== $value ) {
				throw new RuntimeException( 'Missing root presentation: ' . $key );
			}
		}
		foreach ( iterator_to_array( $root->childNodes ) as $element ) {
			if ( ! $element instanceof DOMElement || $element->childNodes->length ) {
				throw new RuntimeException( 'Unsupported nested or non-element SVG content.' );
			}
			$tag     = $element->tagName;
			$allowed = array(
				'path'     => array( 'd', 'fill' ),
				'circle'   => array( 'cx', 'cy', 'r', 'fill' ),
				'ellipse'  => array( 'cx', 'cy', 'rx', 'ry', 'fill' ),
				'rect'     => array( 'x', 'y', 'width', 'height', 'rx', 'ry', 'fill' ),
				'line'     => array( 'x1', 'y1', 'x2', 'y2' ),
				'polygon'  => array( 'points' ),
				'polyline' => array( 'points' ),
			);
			if ( ! isset( $allowed[ $tag ] ) ) {
				throw new RuntimeException( 'Unsupported element: ' . $tag );
			}
			foreach ( $element->attributes as $attr ) {
				if ( ! in_array( $attr->name, $allowed[ $tag ], true ) || ( 'fill' === $attr->name && 'currentColor' !== $attr->value ) ) {
					throw new RuntimeException( 'Unsupported ' . $tag . ' attribute: ' . $attr->name );
				}
			}
			if ( 'path' === $tag ) {
				continue;
			}
			$n = static function ( $name, $fallback = 0 ) use ( $element ) {
				$value = $element->hasAttribute( $name ) ? $element->getAttribute( $name ) : (string) $fallback;
				if ( ! preg_match( '/^-?(?:\d+(?:\.\d*)?|\.\d+)$/', $value ) ) {
					throw new RuntimeException( 'Invalid numeric SVG attribute: ' . $name );
				}
				return (float) $value;
			};
			$f = static function ( $number ) {
				$formatted = rtrim( rtrim( sprintf( '%.6F', $number ), '0' ), '.' );
				return '' === $formatted ? '0' : $formatted;
			};
			if ( 'circle' === $tag || 'ellipse' === $tag ) {
				$cx = $n( 'cx' );
				$cy = $n( 'cy' );
				$rx = $n( 'circle' === $tag ? 'r' : 'rx' );
				$ry = 'circle' === $tag ? $rx : $n( 'ry' );
				if ( $rx <= 0 || $ry <= 0 ) {
					throw new RuntimeException( 'Invalid ellipse radius.' ); }
				$d = 'M' . $f( $cx - $rx ) . ' ' . $f( $cy ) . 'a' . $f( $rx ) . ' ' . $f( $ry ) . ' 0 1 0 ' . $f( 2 * $rx ) . ' 0a' . $f( $rx ) . ' ' . $f( $ry ) . ' 0 1 0 ' . $f( -2 * $rx ) . ' 0z';
			} elseif ( 'line' === $tag ) {
				$d = 'M' . $f( $n( 'x1' ) ) . ' ' . $f( $n( 'y1' ) ) . 'L' . $f( $n( 'x2' ) ) . ' ' . $f( $n( 'y2' ) );
			} elseif ( 'rect' === $tag ) {
				$x = $n( 'x' );
				$y = $n( 'y' );
				$w = $n( 'width' );
				$h = $n( 'height' );
				if ( $w <= 0 || $h <= 0 ) {
					throw new RuntimeException( 'Invalid rectangle dimensions.' ); }
				$rx = $n( 'rx', $element->hasAttribute( 'ry' ) ? $n( 'ry' ) : 0 );
				$ry = $n( 'ry', $rx );
				$rx = min( $rx, $w / 2 );
				$ry = min( $ry, $h / 2 );
				if ( $rx < 0 || $ry < 0 ) {
					throw new RuntimeException( 'Invalid rectangle radius.' ); }
				if ( 0.0 === $rx || 0.0 === $ry ) {
					$d = 'M' . $f( $x ) . ' ' . $f( $y ) . 'h' . $f( $w ) . 'v' . $f( $h ) . 'h' . $f( -$w ) . 'z';
				} else {
					$d = 'M' . $f( $x + $rx ) . ' ' . $f( $y ) . 'h' . $f( $w - 2 * $rx ) . 'a' . $f( $rx ) . ' ' . $f( $ry ) . ' 0 0 1 ' . $f( $rx ) . ' ' . $f( $ry ) . 'v' . $f( $h - 2 * $ry ) . 'a' . $f( $rx ) . ' ' . $f( $ry ) . ' 0 0 1 ' . $f( -$rx ) . ' ' . $f( $ry ) . 'h' . $f( 2 * $rx - $w ) . 'a' . $f( $rx ) . ' ' . $f( $ry ) . ' 0 0 1 ' . $f( -$rx ) . ' ' . $f( -$ry ) . 'v' . $f( 2 * $ry - $h ) . 'a' . $f( $rx ) . ' ' . $f( $ry ) . ' 0 0 1 ' . $f( $rx ) . ' ' . $f( -$ry ) . 'z';
				}
			} else {
				$points = trim( $element->getAttribute( 'points' ) );
				if ( ! preg_match( '/^-?[0-9.,\s]+$/', $points ) ) {
					throw new RuntimeException( 'Invalid points.' ); }
				$values = preg_split( '/[\s,]+/', $points, -1, PREG_SPLIT_NO_EMPTY );
				if ( count( $values ) < 4 || count( $values ) % 2 ) {
					throw new RuntimeException( 'Invalid point pairs.' ); }
				$d = 'M' . array_shift( $values ) . ' ' . array_shift( $values );
				while ( $values ) {
					$d .= 'L' . array_shift( $values ) . ' ' . array_shift( $values ); }
				$d .= 'polygon' === $tag ? 'z' : '';
			}
			$path = $dom->createElementNS( 'http://www.w3.org/2000/svg', 'path' );
			$path->setAttribute( 'd', $d );
			if ( $element->hasAttribute( 'fill' ) ) {
				$path->setAttribute( 'fill', $element->getAttribute( 'fill' ) ); }
			$root->replaceChild( $path, $element );
		}
		return IconLibrary\Build\CollectionBuild::normalize_svg( $dom->saveXML( $root ), true );
	}
}
