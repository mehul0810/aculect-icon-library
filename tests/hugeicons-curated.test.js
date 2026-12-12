"use strict";

const { test } = require("node:test");
const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const crypto = require("node:crypto");
const { parseIcon, convert } = require("../scripts/hugeicons-build/convert.cjs");
const curated = require("../scripts/hugeicons-build/curated-sources.json");
const root = path.join(__dirname, "../assets/icons/hugeicons");

test("strictly parses data without evaluating source code", () => {
	const rows = parseIcon('const ExampleIcon = [["path", { d: "M0 0L1 1", stroke: "currentColor", strokeWidth: "1.5", strokeLinecap: "round", strokeLinejoin: "round", key: "0" }]]; module.exports = ExampleIcon;');
	const svg = convert(rows);
	assert.match(svg, /class="icon-library-hugeicons"/);
	assert.match(svg, /fill="none" stroke="currentColor" stroke-width="1\.5" stroke-linecap="round" stroke-linejoin="round"/);
	assert.throws(() => parseIcon('const Icon = [["path", {d: process.exit()}]];'));
	assert.throws(() => parseIcon('const Icon = [["path", {d: "M0 0", __proto__: "x"}]];'));
	assert.throws(() => parseIcon('const Icon = [["path", {d: "M0 0", d: "M1 1"}]];'));
});

test("preserves separate currentColor fill and rejects unsupported drawing", () => {
	const stroke = { d: "M0 0L1 1", stroke: "currentColor", strokeWidth: "1.5", strokeLinecap: "round", strokeLinejoin: "round" };
	const svg = convert([["path", stroke], ["path", { d: "M0 0Z", fill: "currentColor", fillRule: "evenodd" }]]);
	assert.match(svg, /fill="currentColor" fill-rule="evenodd"/);
	assert.throws(() => convert([["path", { ...stroke, strokeWidth: "2" }]]));
	assert.throws(() => convert([["path", { ...stroke, strokeLinecap: undefined }]]));
	assert.throws(() => convert([["path", { ...stroke, opacity: "0.4" }]]));
	assert.throws(() => convert([["circle", { cx: 1, cy: 1, r: 1 }]]));
	assert.throws(() => convert([["path", { ...stroke, d: 'M0 0" onload="x' }]]));
});

test("frozen generic selection partitions the entire pinned source inventory", () => {
	const manifest = JSON.parse(fs.readFileSync(path.join(root, "manifest.json")));
	const exclusions = JSON.parse(fs.readFileSync(path.join(root, "exclusions.json")));
	assert.equal(curated.length, 272);
	assert.equal(manifest.icons.length, 272);
	assert.equal(exclusions.excludedIconCount, 5795);
	assert.equal(exclusions.includedIconCount, curated.length);
	assert.equal(exclusions.exclusions.length + curated.length, 6067);
	assert.equal(manifest.variants[0].coreCompatible, false);
	assert.equal(manifest.variants[0].defaultEnabled, true);
	assert.equal(new Set([...curated, ...exclusions.exclusions.map((entry) => entry.source)]).size, 6067);
	for (const icon of manifest.icons) {
		const data = fs.readFileSync(path.join(root, icon.path));
		assert.equal(crypto.createHash("sha256").update(data).digest("hex"), icon.sha256);
	}
});
