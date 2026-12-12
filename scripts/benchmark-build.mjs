import { execFileSync } from 'node:child_process';
import { checkBundle } from './check-admin-bundle.mjs';

function build() {
	const start = performance.now();
	execFileSync( process.execPath, [ process.env.npm_execpath, 'run', 'build' ], { stdio: 'inherit' } );
	return Math.round( performance.now() - start );
}

// Keep timings diagnostic: the host and filesystem cache affect them.
build();
const samples = [ build(), build(), build() ];
console.log( {
	node: process.version,
	samplesMs: samples,
	medianMs: samples.toSorted( ( a, b ) => a - b )[ 1 ],
	bytes: checkBundle( 'assets/build' ),
} );
