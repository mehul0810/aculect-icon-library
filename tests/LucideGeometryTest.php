<?php

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/scripts/lib/CollectionBuild.php';
require_once dirname( __DIR__ ) . '/scripts/lib/LucideGeometry.php';

class LucideGeometryTest extends TestCase {
	private function wrap( $inner ) {
		return '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . $inner . '</svg>';
	}

	public function test_shapes_keep_native_strokes_and_fill() {
		$result = LucideGeometry::convert( $this->wrap( '<line x1="1" y1="2" x2="3" y2="4"/><circle cx="5" cy="6" r="2" fill="currentColor"/><ellipse cx="9" cy="8" rx="2" ry="1"/><rect x="2" y="3" width="8" height="6" rx="2"/><polyline points="0 1 2 3 4 5"/><polygon points="1,2 3,4 5,6"/>' ) );
		$this->assertStringContainsString( 'stroke-width="2"', $result );
		$this->assertStringContainsString( 'fill="currentColor"', $result );
		$this->assertStringContainsString( 'd="M1 2L3 4"', $result );
		$this->assertStringContainsString( 'd="M3 6a2 2 0 1 0 4 0a2 2 0 1 0 -4 0z"', $result );
		$this->assertStringContainsString( 'd="M0 1L2 3L4 5"', $result );
		$this->assertStringContainsString( 'd="M1 2L3 4L5 6z"', $result );
		$this->assertSame( 6, substr_count( $result, '<path' ) );
	}

	public function test_rejects_unknown_elements() {
		$this->expectException( RuntimeException::class );
		LucideGeometry::convert( $this->wrap( '<script/>' ) );
	}

	public function test_rejects_unsafe_attributes() {
		$this->expectException( RuntimeException::class );
		LucideGeometry::convert( $this->wrap( '<path d="M0 0" onclick="alert(1)"/>' ) );
	}

	public function test_rejects_unexpected_presentation() {
		$this->expectException( RuntimeException::class );
		LucideGeometry::convert( str_replace( 'stroke-width="2"', 'stroke-width="3"', $this->wrap( '<path d="M0 0L1 1"/>' ) ) );
	}

	public function test_rejects_bad_numeric_geometry() {
		$this->expectException( RuntimeException::class );
		LucideGeometry::convert( $this->wrap( '<circle cx="0" cy="0" r="1e999"/>' ) );
	}

	public function test_rejects_external_references() {
		$this->expectException( RuntimeException::class );
		LucideGeometry::convert( $this->wrap( '<path d="M0 0" fill="url(https://example.com/a)"/>' ) );
	}
}
