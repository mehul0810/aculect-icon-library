const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const { createGate, pagePath } = require('../assets/bounded-picker.js');
const tick = () => new Promise(resolve => setImmediate(resolve));

function openPicker(value = '') {
	const requests = [];
	const listeners = {};
	const focused = [];
	let wrapped;
	let current;
	let orientationListener;
	const media = { matches: false, addEventListener(type, listener) { assert.equal(type, 'change'); orientationListener = listener; }, removeEventListener(type, listener) { assert.equal(type, 'change'); assert.equal(listener, orientationListener); orientationListener = undefined; } };
	const wp = {
		apiFetch: options => new Promise((resolve, reject) => requests.push({ options, resolve, reject })),
		element: {
			createElement: (type, props, ...children) => ({ type, props: props || {}, children }),
			useState: initial => current.useState(initial),
			useRef: initial => current.useRef(initial),
			useEffect: (effect, deps) => current.useEffect(effect, deps),
			Fragment: 'fragment', RawHTML: 'raw-html'
		},
		components: { Modal: 'modal', Button: 'button', SearchControl: 'search', Spinner: 'spinner' },
		i18n: { __: text => text, sprintf: (text, ...values) => text.replace(/%\d+\$d/g, () => values.shift()) },
		hooks: { addFilter: (name, namespace, component) => { wrapped = component; } },
		compose: { createHigherOrderComponent: component => component },
		data: { dispatch: () => ({ receiveEntityRecords() {} }) }
	};
	const root = { wp, matchMedia(query) { assert.equal(query, '(max-width: 781px)'); return media; }, iconLibraryPicker: { path: '/picker', perPage: 48 }, AbortController, setTimeout, clearTimeout,
		document: { addEventListener: (name, callback) => { listeners[name] = callback; }, removeEventListener() {} } };
	vm.runInNewContext(fs.readFileSync(require.resolve('../assets/bounded-picker.js'), 'utf8'), { window: root, URLSearchParams, Promise });
	function runner(component) {
		const slots = [], effects = [];
		let cursor = 0;
		return {
			render(props) {
				cursor = 0; current = this;
				const tree = component(props);
				(function attachRefs(node) {
					if (!node || typeof node !== 'object') return;
					if (Array.isArray(node)) { node.forEach(attachRefs); return; }
					if (node.props && node.props.ref) {
						node.props.ref.current = { disabled: !!node.props.disabled, focus() { focused.push(node.children[0]); }, scrollIntoView() {} };
					}
					(node.children || []).forEach(attachRefs);
				})(tree);
				for (const pending of effects.splice(0)) { if (pending.previous) pending.previous(); slots[pending.index].cleanup = pending.effect(); }
				return tree;
			},
			useState(initial) {
				const index = cursor++;
				if (!slots[index]) slots[index] = { value: initial };
				return [slots[index].value, update => { slots[index].value = typeof update === 'function' ? update(slots[index].value) : update; }];
			},
			useRef(initial) {
				const index = cursor++;
				if (!slots[index]) slots[index] = { value: { current: initial } };
				return slots[index].value;
			},
			useEffect(effect, deps) {
				const index = cursor++;
				const previous = slots[index];
				if (!previous || deps.some((value, i) => value !== previous.deps[i])) {
					effects.push({ index, effect, previous: previous && previous.cleanup });
					slots[index] = { deps };
				}
			},
			unmount() { for (const slot of slots) { if (slot && slot.cleanup) slot.cleanup(); } }
		};
	}
	function find(node, predicate) {
		if (!node || typeof node !== 'object') return null;
		if (Array.isArray(node)) { for (const child of node) { const found = find(child, predicate); if (found) return found; } return null; }
		if (predicate(node)) return node;
		for (const child of node.children || []) { const found = find(child, predicate); if (found) return found; }
		return null;
	}
	const IconEdit = wrapped(() => null)({ name: 'core/icon' }).type;
	const edit = runner(IconEdit);
	const props = { isSelected: true, attributes: { icon: value }, Original: () => null, setAttributes() {} };
	edit.render(props);
	listeners.click({ target: { closest: () => ({ getAttribute: () => value ? 'Replace' : 'Choose icon', closest: () => ({}) }) }, preventDefault() {}, stopPropagation() {} });
	const modal = find(edit.render(props), node => node.type && node.type.name === 'Picker');
	return { picker: runner(modal.type), pickerProps: modal.props, edit, requests, find, focused, media, get orientationListener() { return orientationListener; } };
}

test('Replace only marks the saved icon current, even on later pages and filtered results', async t => {
	t.mock.timers.enable({ apis: ['setTimeout'] });
	const { picker, pickerProps, edit, requests, find } = openPicker('external/two');
	const render = () => picker.render(pickerProps);
	const other = { name: 'another/two', label: 'Two', content: '<svg />' };
	const saved = { name: 'external/two', label: 'Two', content: '<svg />' };
	render();
	await tick();
	assert.equal(new URL(requests[0].options.path, 'https://example.test').searchParams.get('selected'), saved.name);
	requests[0].resolve({ collections: [], collection: '', items: [other, saved], total: 50, page: 2, per_page: 48, total_pages: 2 });
	await tick();
	const tree = render();
	const tile = find(tree, node => node.props.key === saved.name);
	assert.equal(tile.props['aria-current'], 'true');
	assert.equal(tile.children[1].children[0], 'Two');
	assert.equal(tile.props.variant, 'primary');
	assert.equal(find(tree, node => node.props.key === other.name).props['aria-current'], undefined);
	find(tree, node => node.type === 'search').props.onChange('another');
	render();
	t.mock.timers.tick(250);
	render();
	await tick();
	requests[1].resolve({ items: [other], total: 1, page: 1, per_page: 48, total_pages: 1 });
	await tick();
	const filtered = render();
	assert.ok(find(filtered, node => node.props.key === other.name));
	assert.equal(find(filtered, node => node.props['aria-current']), null);
	assert.equal(find(filtered, node => node.props.role === 'tab' && node.props['aria-selected']).props.id, 'ail-tab-all');
	picker.unmount(); edit.unmount();
});

for (const recovery of ['offline-retry', 'asset-retry', 'asset-switch']) {
test('bootstrap recovery keeps the appropriate collection controls: ' + recovery, async () => {
	const harness = openPicker();
	const { picker, pickerProps, edit, requests, find, focused, media } = harness;
	let tree = picker.render(pickerProps);
	await tick();
	assert.equal(requests.length, 1);
	assert.match(requests[0].options.path, /^\/picker\?.*&bootstrap=true$/);
	assert.equal(find(tree, node => node.props.role === 'tab' && node.children[0] === 'All').props.disabled, true);
	const missing = recovery !== 'offline-retry';
	requests[0].reject(missing ? { code: 'icon_library_picker_asset_missing', message: 'Artwork unavailable.', data: { status: 503, collection: 'broken', collections: [{ slug: 'broken', label: 'Broken' }, { slug: 'external', label: 'External' }] } } : Error('offline'));
	await tick();
	// Render the failed state and activate the actual Retry button.
	tree = picker.render(pickerProps);
	const retry = find(tree, node => node.type === 'button' && node.children[0] === 'Retry');
	assert.ok(retry);
	assert.ok(find(tree, node => node.props.role === 'alert'));
	assert.equal(find(tree, node => node.props.role === 'tab' && node.children[0] === 'All').props.disabled, !missing);
	const targetCollection = recovery === 'asset-retry' ? 'broken' : 'external';
	if (recovery === 'asset-switch') {
		find(tree, node => node.props.role === 'tab' && node.children[0] === 'External').props.onClick();
	} else { retry.props.onClick(); }
	tree = picker.render(pickerProps);
	tree = picker.render(pickerProps);
	await tick();
	assert.equal(requests.length, 2);
	if (missing) {
		assert.doesNotMatch(requests[1].options.path, /bootstrap/);
		assert.equal(new URL(requests[1].options.path, 'https://example.test').searchParams.get('collection'), targetCollection);
	} else { assert.match(requests[1].options.path, /^\/picker\?.*&bootstrap=true$/); }
	assert.equal(find(tree, node => node.props.role === 'alert'), null);
	requests[1].resolve({ collections: [{ slug: 'external', label: 'External' }], collection: 'external', items: [{ name: 'external/one', label: 'One', content: '<svg />' }], total: 3, page: 1, per_page: 1, total_pages: 3 });
	await tick();
	tree = picker.render(pickerProps);
	await tick();
	assert.equal(requests.length, 2, 'the successful open needs one request; the failed attempt adds one retry');
	assert.equal(find(tree, node => node.props.role === 'tab' && node.props.id === 'ail-tab-' + targetCollection).props['aria-selected'], true);
	assert.ok(find(tree, node => node.type === 'button' && node.children[1] && node.children[1].children[0] === 'One'));
	assert.equal(find(tree, node => node.props['aria-current']), null);
	find(tree, node => node.type === 'button' && node.children[0] === 'Next').props.onClick();
	picker.render(pickerProps);
	await tick();
	assert.equal(requests.length, 3);
	assert.equal(new URL(requests[2].options.path, 'https://example.test').searchParams.get('collection'), targetCollection);
	assert.doesNotMatch(requests[2].options.path, /bootstrap/);
	requests[2].resolve({ items: [{ name: 'external/two', label: 'Two', content: '<svg />' }], total: 3, page: 2, per_page: 1, total_pages: 3 });
	await tick();
	picker.render(pickerProps);
	assert.equal(focused.at(-1), 'Next');
	const tablist = () => find(tree, node => node.props.role === 'tablist');
	assert.equal(tablist().props['aria-orientation'], 'vertical');
	const activeTab = () => find(tree, node => node.props.role === 'tab' && node.props['aria-selected']);
	let consumed = false;
	const key = direction => ({
		key: direction,
		preventDefault() { consumed = true; },
		currentTarget: { parentElement: { querySelectorAll: () => [{ focus() {} }, { focus() {} }] } }
	});
	activeTab().props.onKeyDown(key('ArrowRight'));
	assert.equal(consumed, false, 'vertical tabs do not consume horizontal arrows');
	media.matches = true; harness.orientationListener();
	tree = picker.render(pickerProps);
	assert.equal(tablist().props['aria-orientation'], 'horizontal');
	assert.equal(activeTab().props.id, 'ail-tab-' + targetCollection, 'resize preserves the selection');
	activeTab().props.onKeyDown(key('ArrowDown'));
	assert.equal(consumed, false, 'horizontal tabs do not intercept vertical scrolling');
	activeTab().props.onKeyDown(key('ArrowRight'));
	assert.equal(consumed, true, 'horizontal arrow navigates horizontal tabs');
	picker.unmount(); edit.unmount();
	assert.equal(harness.orientationListener, undefined);
});
}

for (const withAbort of [true, false]) {
	test('latest search wins even when old transport completes late: ' + withAbort, async () => {
		const pending = [];
		const gate = createGate(options => new Promise((resolve, reject) => pending.push({ options, resolve, reject })), withAbort ? AbortController : null);
		const old = gate.run({ path: 'old' }); await tick();
		const current = gate.run({ path: 'new' }); await tick();
		if (withAbort) assert.equal(pending[0].options.signal.aborted, true);
		pending[1].resolve({ name: 'new' });
		assert.deepEqual(await current, { stale: false, data: { name: 'new' } });
		pending[0].resolve({ name: 'old' }); assert.deepEqual(await old, { stale: true });
	});
}
test('closing cancels errors and a superseded scheduled request does not start', async () => {
	const pending = [];
	const gate = createGate(options => new Promise((resolve, reject) => pending.push({ options, resolve, reject })), null);
	const first = gate.run({ path: 'first' }); gate.cancel(); assert.deepEqual(await first, { stale: true }); assert.equal(pending.length, 0);
	const running = gate.run({ path: 'active' }); await tick(); gate.cancel(); pending[0].reject(Error('offline')); assert.deepEqual(await running, { stale: true });
});
test('search and selected identities remain encoded query values', () => {
	const path = pagePath('/icon-library/v1/picker', 'hugeicons-stroke-rounded', 'a&search=other', 0, 48, 'rune-pixelated/arrows-arrow-down-pixelated');
	const url = new URL(path, 'https://example.test'); assert.equal(url.searchParams.get('search'), 'a&search=other'); assert.equal(url.searchParams.get('selected'), 'rune-pixelated/arrows-arrow-down-pixelated'); assert.equal(url.pathname, '/icon-library/v1/picker');
});
