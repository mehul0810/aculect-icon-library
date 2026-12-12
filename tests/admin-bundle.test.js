const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const { mkdtempSync, rmSync, writeFileSync } = require( 'node:fs' );
const { tmpdir } = require( 'node:os' );
const { join } = require( 'node:path' );
const { checkBundle } = require( '../scripts/check-admin-bundle.mjs' );

test( 'Upload budgets reject missing, empty and unshipped chunks', ( t ) => {
	const dir = mkdtempSync( join( tmpdir(), 'ail-bundle-' ) );
	t.after( () => rmSync( dir, { recursive: true } ) );
	writeFileSync( join( dir, 'custom-icons-dataviews.js' ), 'entry' );
	assert.throws( () => checkBundle( dir ), /file set/ );
	writeFileSync( join( dir, 'uploaded-icons-table.js' ), '' );
	assert.throws( () => checkBundle( dir ), /Empty/ );
	writeFileSync( join( dir, 'uploaded-icons-table.js' ), 'table' );
	assert.equal( checkBundle( dir ).total.raw, 10 );
	writeFileSync( join( dir, 'extra.js' ), 'extra' );
	assert.throws( () => checkBundle( dir ), /file set/ );
} );

test( 'Upload budgets enforce initial and combined raw and gzip limits independently', ( t ) => {
	const dir = mkdtempSync( join( tmpdir(), 'ail-budget-' ) );
	t.after( () => rmSync( dir, { recursive: true } ) );
	const entry = join( dir, 'custom-icons-dataviews.js' );
	const table = join( dir, 'uploaded-icons-table.js' );
	const noise = require( 'node:crypto' ).randomBytes( 400_000 );
	writeFileSync( table, 'table' );
	writeFileSync( entry, Buffer.alloc( 17_000 ) );
	assert.throws( () => checkBundle( dir ), /entry exceeds/ );
	writeFileSync( entry, noise.subarray( 0, 9_000 ) );
	assert.throws( () => checkBundle( dir ), /entry exceeds/ );
	writeFileSync( entry, 'entry' );
	writeFileSync( table, Buffer.alloc( 1_721_000 ) );
	assert.throws( () => checkBundle( dir ), /total exceeds/ );
	writeFileSync( table, noise );
	assert.throws( () => checkBundle( dir ), /total exceeds/ );
} );
