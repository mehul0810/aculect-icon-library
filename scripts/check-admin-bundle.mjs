import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { gzipSync } from 'node:zlib';

const entry = 'custom-icons-dataviews.js';
const table = 'uploaded-icons-table.js';

function measure( bytes ) {
	if ( ! bytes.length ) {
		throw new Error( 'Empty Upload JavaScript file.' );
	}
	return { raw: bytes.length, gzip: gzipSync( bytes, { level: 9 } ).length };
}

function check( name, size, rawLimit, gzipLimit ) {
	if ( size.raw > rawLimit || size.gzip > gzipLimit ) {
		throw new Error( `${ name } exceeds budget: ${ size.raw }/${ rawLimit } raw, ${ size.gzip }/${ gzipLimit } gzip bytes.` );
	}
}

export function checkBundle( directory ) {
	// A new chunk also needs an explicit entry in the release ZIP allowlist.
	const files = readdirSync( directory, { recursive: true } ).filter( ( file ) => file.endsWith( '.js' ) );
	if ( files.length !== 2 || ! files.includes( entry ) || ! files.includes( table ) ) {
		throw new Error( 'Unexpected Upload JavaScript file set: ' + files.join( ', ' ) );
	}
	const initial = measure( readFileSync( join( directory, entry ) ) );
	const deferred = measure( readFileSync( join( directory, table ) ) );
	// These are separate HTTP responses, so compress them independently.
	const total = { raw: initial.raw + deferred.raw, gzip: initial.gzip + deferred.gzip };
	check( 'Upload entry', initial, 16_384, 6_144 );
	check( 'Upload total', total, 1_720_320, 370_000 );
	return { initial, total };
}

if ( import.meta.main ) {
	console.log( 'Upload JavaScript (bytes):', checkBundle( 'assets/build' ) );
}
