<?php

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/scripts/lib/CollectionBuild.php';
require_once dirname( __DIR__ ) . '/scripts/lib/KeylineGeometry.php';

class KeylineGeometryTest extends TestCase {
	private function wrap( $body, $stroke = true ) {
		return '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none"' . ( $stroke ? ' stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"' : '' ) . '>' . $body . '</svg>';
	}

	public function test_keeps_native_stroked_paths_and_filled_dots() {
		$out = KeylineGeometry::normalize( $this->wrap( '<path d="M1 2L3 4"/><path d="M2 2h1v1z" fill="currentColor" stroke="none"/>' ) );
		$this->assertStringContainsString( 'stroke-width="2"', $out );
		$this->assertStringContainsString( 'd="M1 2L3 4"', $out );
		$this->assertStringContainsString( 'fill="currentColor" stroke="none"', $out );
	}

	public function test_accepts_filled_only_root() {
		$out = KeylineGeometry::normalize( $this->wrap( '<path d="M1 2h1v1z" fill="currentColor"/>', false ) );
		$this->assertStringContainsString( 'fill="currentColor"', $out );
	}

	public function test_rejects_opacity() {
		$this->expectException( RuntimeException::class );
		KeylineGeometry::normalize( $this->wrap( '<path d="M1 2" fill-opacity=".4"/>' ) );
	}

	public function test_rejects_inconsistent_filled_stroke() {
		$this->expectException( RuntimeException::class );
		KeylineGeometry::normalize( $this->wrap( '<path d="M1 2" fill="currentColor"/>' ) );
	}

	public function test_rejects_unknown_geometry() {
		$this->expectException( RuntimeException::class );
		KeylineGeometry::normalize( $this->wrap( '<circle cx="1" cy="1" r="1"/>' ) );
	}

	public function test_rejects_external_reference() {
		$this->expectException( RuntimeException::class );
		KeylineGeometry::normalize( $this->wrap( '<path d="M1 2" fill="url(https://example.invalid/a)"/>' ) );
	}
}
