const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const vm = require( 'node:vm' );
const babel = require( '@babel/core' );

function createHarness( loadTable = () => ( { DataViews: 'dataviews' } ) ) {
	const requests = [];
	const heading = {
		attributes: {},
		focused: false,
		setAttribute( name, value ) { this.attributes[ name ] = value; },
		focus() { this.focused = true; },
	};
	const mount = { dataset: {} };
	const listeners = {};
	let component;
	let current;
	const element = {
		useState: ( initial ) => current.useState( initial ),
		useEffect: ( effect, deps ) => current.useEffect( effect, deps ),
		useMemo: ( factory ) => factory(),
		useCallback: ( callback ) => callback,
		useRef: ( initial ) => current.useRef( initial ),
		createPortal: ( child ) => child,
	};
	const apiFetch = ( options ) => new Promise( ( resolve, reject ) => requests.push( { options, resolve, reject } ) );
	const source = fs.readFileSync( path.join( __dirname, '../assets/src/custom-icons-dataviews.js' ), 'utf8' );
	const code = babel.transformSync( source, {
		babelrc: false,
		configFile: false,
		plugins: [
			[ require.resolve( '@babel/plugin-transform-react-jsx' ), { pragma: 'h', pragmaFrag: 'Fragment' } ],
			require.resolve( '@babel/plugin-transform-dynamic-import' ),
			require.resolve( '@babel/plugin-transform-modules-commonjs' ),
		],
	} ).code;
	const context = {
		AbortController,
		URLSearchParams,
		Fragment: 'fragment',
		h: ( type, props, ...children ) => ( { type, props: props || {}, children } ),
		window: { iconLibraryAdmin: { customPath: '/custom-icons', maxLabelLength: 200, i18n: { labelTooLong: 'Label too long' } } },
		document: {
			getElementById: () => mount,
			querySelector: ( selector ) => selector === '.icon-library-custom-heading' ? heading : null,
			addEventListener: ( name, handler ) => { listeners[ name ] = handler; },
			removeEventListener: ( name ) => { delete listeners[ name ]; },
		},
		wp: { element: { createRoot: () => ( { render: ( tree ) => { component = tree.type; }, unmount() {} } ) } },
		exports: {},
		require: ( name ) => name === '@wordpress/dataviews/wp' ? loadTable() : ( {
			'@wordpress/components': { Button: 'button', TextControl: 'text-control' },
			'@wordpress/element': element,
			'@wordpress/i18n': { __: ( text ) => text, _n: ( one, many, count ) => count === 1 ? one : many, sprintf: ( format, value ) => format.replace( '%s', value ) },
			'@wordpress/api-fetch': { __esModule: true, default: apiFetch },
		} )[ name ],
	};
	vm.runInNewContext( code, context );

	const slots = [];
	let cursor = 0;
	function render() {
		cursor = 0;
		current = { useState, useRef, useEffect };
		const effects = [];
		function useState( initial ) {
			const index = cursor++;
			if ( ! slots[ index ] ) slots[ index ] = { value: typeof initial === 'function' ? initial() : initial };
			return [ slots[ index ].value, ( next ) => { slots[ index ].value = typeof next === 'function' ? next( slots[ index ].value ) : next; } ];
		}
		function useRef( initial ) {
			const index = cursor++;
			if ( ! slots[ index ] ) slots[ index ] = { current: initial };
			return slots[ index ];
		}
		function useEffect( effect, deps ) {
			const index = cursor++;
			const previous = slots[ index ];
			if ( ! previous || deps.some( ( value, i ) => value !== previous.deps[ i ] ) ) {
				effects.push( { index, effect, previous: previous?.cleanup } );
				slots[ index ] = { deps };
			}
		}
		const tree = component();
		for ( const pending of effects ) {
			pending.previous?.();
			slots[ pending.index ].cleanup = pending.effect();
		}
		return tree;
	}
	function find( node, predicate ) {
		if ( ! node || typeof node !== 'object' ) return null;
		if ( Array.isArray( node ) ) {
			for ( const child of node ) { const found = find( child, predicate ); if ( found ) return found; }
			return null;
		}
		if ( predicate( node ) ) return node;
		return find( node.children, predicate );
	}
	const tick = () => new Promise( ( resolve ) => setImmediate( resolve ) );
	function mountComponent( node ) {
		slots.length = 0;
		component = () => node.type( node.props );
	}
	return { render, mountComponent, requests, find, heading, tick, listeners };
}

async function loadedHarness() {
	const harness = createHarness();
	harness.render();
	harness.requests[ 0 ].resolve( { items: [ { name: 'seed', label: 'Seed' } ], total: 1 } );
	await harness.tick();
	return harness;
}

test( 'an empty library skips the table until the first upload and keeps controls on empty search', async () => {
	let loads = 0;
	const { render, requests, listeners, find, tick } = createHarness( () => {
		loads++;
		return { DataViews: 'dataviews' };
	} );
	const table = () => find( render(), ( node ) => node.type === 'dataviews' );
	assert.ok( find( render(), ( node ) => node.props.role === 'status' && node.children[ 0 ].startsWith( 'Loading' ) ) );
	requests[ 0 ].resolve( { items: [], total: 0 } );
	await tick();
	assert.ok( find( render(), ( node ) => node.props.role === 'status' && node.children[ 0 ] === 'No icons uploaded yet.' ) );
	assert.equal( table(), null );
	assert.equal( loads, 0 );
	listeners[ 'icon-library:custom-icon-created' ]();
	render();
	requests[ 1 ].resolve( { items: [ { name: 'first' } ], total: 1 } );
	await tick();
	const loaded = table();
	assert.equal( loaded.props.data[ 0 ].name, 'first' );
	loaded.props.onChangeView( { ...loaded.props.view, search: 'missing' } );
	render();
	requests[ 2 ].resolve( { items: [], total: 0 } );
	await tick();
	assert.equal( table().props.data.length, 0 );
	assert.equal( table().props.view.search, 'missing' );
	assert.equal( loads, 1 );
} );

test( 'failed table download can be retried without showing the script URL', async () => {
	let attempts = 0;
	const { render, requests, find, heading, tick } = createHarness( () => {
		if ( ! attempts++ ) {
			throw Object.assign( Error( 'Failed: /plugins/chunk.js' ), { name: 'ChunkLoadError' } );
		}
		return { DataViews: 'dataviews' };
	} );
	const response = { items: [ { name: 'first' } ], total: 1 };
	render();
	requests[ 0 ].resolve( response );
	await tick();
	const error = find( render(), ( node ) => node.props.role === 'alert' );
	assert.equal( error.children[ 0 ].children[ 0 ], 'The uploaded icons table could not be loaded.' );
	find( error, ( node ) => node.type === 'button' ).props.onClick();
	render();
	requests[ 1 ].resolve( response );
	await tick();
	assert.ok( find( render(), ( node ) => node.type === 'dataviews' ) );
	assert.equal( attempts, 2 );
	assert.equal( heading.focused, true );
} );

test( 'a refresh while loading the table cannot restore stale rows', async () => {
	const { render, requests, listeners, find, tick } = createHarness( () => {
		listeners[ 'icon-library:custom-icon-created' ]();
		render();
		return { DataViews: 'dataviews' };
	} );
	render();
	requests[ 0 ].resolve( { items: [ { name: 'stale' } ], total: 1 } );
	await tick();
	assert.equal( requests[ 0 ].options.signal.aborted, true );
	requests[ 1 ].resolve( { items: [], total: 0 } );
	await tick();
	assert.equal( find( render(), ( node ) => node.type === 'dataviews' ), null );
} );

test( 'new icon notification refreshes the current query', () => {
	const { render, requests, listeners } = createHarness();
	render();
	assert.equal( requests.length, 1 );
	listeners[ 'icon-library:custom-icon-created' ]();
	render();
	assert.equal( requests.length, 2 );
} );

test( 'the icon column combines artwork and label and keeps actions in the menu', async () => {
	const { render, find } = await loadedHarness();
	const view = find( render(), ( node ) => node.type === 'dataviews' );
	assert.deepEqual( Array.from( view.props.view.fields ), [ 'label', 'iconName' ] );
	const field = view.props.fields.find( ( entry ) => entry.id === 'label' );
	const rendered = field.render( { item: { label: 'Example', svg: '<svg></svg>' } } );
	assert.equal( field.enableSorting, true );
	assert.equal( rendered.children[ 1 ].children[ 0 ].children[ 0 ], 'Example' );
	assert.equal( rendered.children[ 0 ].props.dangerouslySetInnerHTML.__html, '<svg></svg>' );
	assert.ok( view.props.actions.every( ( action ) => ! action.isPrimary ) );
} );

test( 'the inline identifier follows the same column visibility as View options', async () => {
	const { render, find } = await loadedHarness();
	const table = () => find( render(), ( node ) => node.type === 'dataviews' );
	const item = { label: 'Folder', iconName: 'custom-icons/folder', svg: '<svg/>' };
	for ( const fields of [ [ 'label', 'iconName' ], [ 'iconName', 'label' ], [ 'label' ] ] ) {
		table().props.onChangeView( { ...table().props.view, fields } );
		const current = table();
		assert.deepEqual( Array.from( current.props.view.fields ), fields );
		const icon = current.props.fields.find( ( field ) => field.id === 'label' ).render( { item } );
		assert.equal( !! find( icon, ( node ) => node.type === 'code' ), fields.includes( 'iconName' ) );
	}
} );

test( 'identifier sorting requests name order in both directions and displays the returned order', async () => {
	const { render, find, requests, tick } = await loadedHarness();
	const table = () => find( render(), ( node ) => node.type === 'dataviews' );
	const alpha = { name: 'alpha', label: 'Zebra' }, zulu = { name: 'zulu', label: 'Apple' };
	for ( const [ index, direction, sorted ] of [ [ 1, 'asc', [ alpha, zulu ] ], [ 2, 'desc', [ zulu, alpha ] ] ] ) {
		const current = table();
		current.props.onChangeView( { ...current.props.view, sort: { field: 'iconName', direction } } );
		table();
		assert.equal( requests.length, index + 1 );
		const query = new URLSearchParams( requests[ index ].options.path.split( '?' )[ 1 ] );
		assert.equal( query.get( 'orderby' ), 'name' );
		assert.equal( query.get( 'order' ), direction );
		requests[ index ].resolve( { items: sorted, total: 2 } );
		await tick();
		assert.deepEqual( table().props.data, sorted );
	}
} );

test( 'an unavailable preview keeps its row label without inserting markup', async () => {
	const { render, find } = await loadedHarness();
	const table = find( render(), ( node ) => node.type === 'dataviews' );
	const row = table.props.fields[ 0 ].render( { item: { label: 'Saved icon', svg: '' } } );
	assert.ok( find( row, ( node ) => node.props[ 'aria-label' ] === 'Preview unavailable' ) );
	assert.equal( find( row, ( node ) => node.props.dangerouslySetInnerHTML ), null );
	assert.equal( row.children[ 1 ].children[ 0 ].children[ 0 ], 'Saved icon' );
} );

test( 'rename validates the same untrimmed Unicode label that REST receives', async () => {
	const { render, mountComponent, find, requests } = await loadedHarness();
	const table = find( render(), ( node ) => node.type === 'dataviews' );
	const modal = table.props.actions.find( ( action ) => action.id === 'rename' ).RenderModal( { items: [ { name: 'a', label: 'A' } ] } );
	// The modal has its own React hook state, independent of the list.
	mountComponent( modal );
	const originalRequests = requests.length;
	const letter = String.fromCodePoint( 0x10400 );
	const change = ( value ) => find( render(), ( node ) => node.type === 'text-control' ).props.onChange( value );
	const save = () => find( render(), ( node ) => node.type === 'button' && node.children[ 0 ] === 'Save' ).props.onClick();
	change( ' ' + letter.repeat( 200 ) );
	await save();
	assert.ok( find( render(), ( node ) => node.props.role === 'alert' && node.children[ 0 ] === 'Label too long' ) );
	assert.equal( requests.length, originalRequests );
	change( letter.repeat( 200 ) );
	save();
	assert.equal( requests[ originalRequests ].options.data.label, letter.repeat( 200 ) );
} );

test( 'a successful Upload list Retry keeps keyboard focus on the stable heading', async () => {
	const { render, requests, find, heading, tick } = createHarness();
	render();
	requests[ 0 ].reject( Error( 'Service unavailable' ) );
	await tick();
	const failed = render();
	const retry = find( failed, ( node ) => node.type === 'button' && node.children[ 0 ] === 'Retry' );
	assert.ok( retry );
	assert.equal( heading.focused, false );
	retry.props.onClick();
	assert.equal( heading.focused, true );
	assert.equal( heading.attributes.tabindex, '-1' );
	render();
	assert.equal( requests.length, 2 );
	requests[ 1 ].resolve( { items: [ { name: 'custom/check', label: 'Check', iconName: 'custom/check', svg: '<svg></svg>' } ], total: 1 } );
	await tick();
	const loaded = render();
	assert.equal( find( loaded, ( node ) => node.type === 'button' && node.children[ 0 ] === 'Retry' ), null );
	assert.ok( find( loaded, ( node ) => node.type === 'dataviews' ) );
	assert.equal( heading.focused, true );
} );

test( 'deleting the final row on page two fetches page one and preserves the query', async () => {
	const { render, requests, find, tick } = await loadedHarness();
	const dataView = () => find( render(), ( node ) => node.type === 'dataviews' );
	const initial = dataView();
	initial.props.onChangeView( { ...initial.props.view, page: 2, search: 'badge', sort: { field: 'label', direction: 'desc' } } );
	dataView();
	requests[ 1 ].resolve( { items: [ { name: 'last', label: 'Last' } ], total: 21 } );
	await tick();
	const lastPage = dataView();
	// Invoke the same completion callback used by the successful delete modal.
	lastPage.props.actions.find( ( action ) => action.id === 'delete' ).RenderModal( {} ).props.onDone();
	dataView();
	requests[ 2 ].resolve( { items: [], total: 20 } );
	await tick();
	const recovering = dataView();
	assert.equal( recovering.props.view.page, 1 );
	assert.equal( recovering.props.view.search, 'badge' );
	assert.equal( recovering.props.view.sort.direction, 'desc' );
	assert.match( requests[ 3 ].options.path, /page=1&per_page=20&search=badge&orderby=label&order=desc/ );
	requests[ 3 ].resolve( { items: [ { name: 'retained', label: 'Retained' } ], total: 20 } );
	await tick();
	assert.equal( dataView().props.data[ 0 ].name, 'retained' );
} );

test( 'deleting the only icon keeps page one and renders a genuine empty result', async () => {
	const { render, requests, find, tick } = createHarness();
	const dataView = () => find( render(), ( node ) => node.type === 'dataviews' );
	dataView();
	requests[ 0 ].resolve( { items: [ { name: 'only', label: 'Only' } ], total: 1 } );
	await tick();
	dataView().props.actions.find( ( action ) => action.id === 'delete' ).RenderModal( {} ).props.onDone();
	dataView();
	requests[ 1 ].resolve( { items: [], total: 0 } );
	await tick();
	const empty = dataView();
	assert.equal( empty.props.view.page, 1 );
	assert.equal( empty.props.data.length, 0 );
	assert.equal( empty.props.paginationInfo.totalItems, 0 );
	assert.equal( requests.length, 2 );
} );

test( 'concurrent deletions recover to the last valid page using the selected page size', async () => {
	const { render, requests, find, tick } = await loadedHarness();
	const dataView = () => find( render(), ( node ) => node.type === 'dataviews' );
	const initial = dataView();
	initial.props.onChangeView( { ...initial.props.view, page: 5, perPage: 10 } );
	dataView();
	requests[ 1 ].resolve( { items: [], total: 11 } );
	await tick();
	assert.equal( dataView().props.view.page, 2 );
	assert.match( requests[ 2 ].options.path, /page=2&per_page=10/ );
	// More removals can invalidate the recovery request itself.
	requests[ 2 ].resolve( { items: [], total: 0 } );
	await tick();
	assert.equal( dataView().props.view.page, 1 );
	requests[ 3 ].resolve( { items: [], total: 0 } );
	await tick();
	assert.equal( dataView().props.data.length, 0 );
	assert.equal( requests.length, 4 );
} );

test( 'an obsolete empty response cannot reset a newer page selection', async () => {
	const { render, requests, find, tick } = await loadedHarness();
	const dataView = () => find( render(), ( node ) => node.type === 'dataviews' );
	const initial = dataView();
	initial.props.onChangeView( { ...initial.props.view, page: 3 } );
	const oldView = dataView();
	oldView.props.onChangeView( { ...oldView.props.view, page: 2, search: 'new' } );
	dataView();
	assert.equal( requests[ 1 ].options.signal.aborted, true );
	requests[ 2 ].resolve( { items: [ { name: 'new', label: 'New' } ], total: 40 } );
	await tick();
	requests[ 1 ].resolve( { items: [], total: 0 } );
	await tick();
	const loaded = dataView();
	assert.equal( loaded.props.view.page, 2 );
	assert.equal( loaded.props.view.search, 'new' );
	assert.equal( loaded.props.data[ 0 ].name, 'new' );
	assert.equal( requests.length, 3 );
} );
