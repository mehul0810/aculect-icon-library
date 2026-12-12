"use strict";

// Usage: node scripts/import-hugeicons.cjs /path/to/pinned.tgz [--check]
const fs = require("node:fs");
const os = require("node:os");
const path = require("node:path");
const crypto = require("node:crypto");
const { execFileSync } = require("node:child_process");
const { parseIcon, convert } = require("./hugeicons-build/convert.cjs");
const curated = require("./hugeicons-build/curated-sources.json");

const integrity = "Sv+NjHRPnQk+yZsGCMcGznCHdTfJR9PMMOEKcJYAQU4gy90dmlc9PwdtvYOImBZIjiheMsTLL5eMn2DmHxUiUg==";
const revision = "bf880d758a69ab69edb278f8b529579fac54e5df";
const version = "4.3.5";
const destination = path.resolve(__dirname, "../assets/icons/hugeicons");
const check = process.argv[3] === "--check";
if (!process.argv[2] || (process.argv[3] && !check) || process.argv.length > 4) throw new Error("Provide the pinned package tarball and optional --check.");
const archive = fs.realpathSync(process.argv[2]);
if (crypto.createHash("sha512").update(fs.readFileSync(archive)).digest("base64") !== integrity) throw new Error("Pinned package integrity mismatch.");
if (!Array.isArray(curated) || curated.length !== 272 || new Set(curated).size !== curated.length || curated.some((name) => !/^[A-Za-z0-9]+Icon\.js$/.test(name))) throw new Error("Invalid curated source list.");

const scratch = fs.mkdtempSync(path.join(os.tmpdir(), "ail-hugeicons-curated-"));
const source = path.join(scratch, "source");
const build = path.join(scratch, "hugeicons");
fs.mkdirSync(source);
fs.mkdirSync(path.join(build, "stroke-rounded"), { recursive: true });
// No upstream JavaScript runs; the exact archive is verified before extraction.
execFileSync("tar", ["-xzf", archive, "-C", source]);
const packageRoot = fs.realpathSync(path.join(source, "package"));
function read(relative) {
	const file = path.join(packageRoot, relative);
	const resolved = fs.realpathSync(file);
	if (fs.lstatSync(file).isSymbolicLink() || !resolved.startsWith(packageRoot + path.sep) || !fs.statSync(file).isFile()) throw new Error("Unsafe package source.");
	return fs.readFileSync(resolved, "utf8");
}
const pkg = JSON.parse(read("package.json"));
const license = read("LICENSE.md");
if (pkg.name !== "@hugeicons/core-free-icons" || pkg.version !== version || pkg.license !== "MIT" || !license.includes("Copyright (c) 2025 Hugeicons")) throw new Error("Unexpected package identity or license.");
fs.writeFileSync(path.join(build, "LICENSE"), license);
const files = fs.readdirSync(path.join(packageRoot, "dist/cjs")).filter((name) => name.endsWith("Icon.js")).sort();
if (files.length !== 6067 || curated.some((name) => !files.includes(name))) throw new Error("Unexpected source inventory.");
const included = new Set(curated);
const ids = new Set();
const icons = [];
const json = (value) => JSON.stringify(value, null, 4) + "\n";
for (const file of files) {
	if (!included.has(file)) continue;
	const name = file.slice(0, -7);
	const slug = name.replace(/([A-Z]+)([A-Z][a-z])/g, "$1-$2").replace(/([a-z0-9])([A-Z])/g, "$1-$2").toLowerCase();
	if (!/^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(slug) || ids.has(slug)) throw new Error("Invalid or colliding identifier: " + file);
	ids.add(slug);
	const svg = convert(parseIcon(read("dist/cjs/" + file)));
	const relative = "stroke-rounded/" + slug + ".svg";
	fs.writeFileSync(path.join(build, relative), svg);
	icons.push({ id: "hugeicons/" + relative.slice(0, -4), coreIconName: "hugeicons/" + slug + "-stroke-rounded", label: name.replace(/([a-z0-9])([A-Z])/g, "$1 $2").replace(/([A-Z]+)([A-Z][a-z])/g, "$1 $2"), variant: "stroke-rounded", categories: ["general"], keywords: slug.split("-"), path: relative, sha256: crypto.createHash("sha256").update(svg).digest("hex") });
}
const manifest = { schemaVersion: 2, slug: "hugeicons", name: "Hugeicons", description: "A curated selection of MIT-licensed Hugeicons Free Stroke Rounded icons.", version, license: { name: "MIT", url: "https://github.com/hugeicons/hugeicons/blob/" + revision + "/LICENSE.md" }, source: { name: "@hugeicons/core-free-icons", url: "https://github.com/hugeicons/hugeicons", revision }, variants: [{ slug: "stroke-rounded", label: "Stroke Rounded", coreCompatible: false, defaultEnabled: true, iconCount: icons.length }], categories: [{ slug: "general", label: "General", iconCount: icons.length }], icons };
fs.writeFileSync(path.join(build, "manifest.json"), json(manifest));
fs.writeFileSync(path.join(build, "exclusions.json"), json({ schemaVersion: 1, slug: "hugeicons", version, sourceRevision: revision, includedIconCount: icons.length, excludedIconCount: files.length - icons.length, exclusionRule: "Include only the explicitly reviewed generic, path-only source inventory with supported presentation. All other files, including third-party logos, are excluded.", exclusions: files.filter((name) => !included.has(name)).map((name) => ({ source: name, reason: "Not in the curated generic selection." })) }));

if (check) {
	for (const file of ["LICENSE", "manifest.json", "exclusions.json", ...icons.map((icon) => icon.path)]) {
		const actual = path.join(destination, file);
		if (!fs.existsSync(actual) || fs.lstatSync(actual).isSymbolicLink() || !fs.readFileSync(actual).equals(fs.readFileSync(path.join(build, file)))) throw new Error("Generated file differs: " + file);
	}
	const actual = fs.readdirSync(path.join(destination, "stroke-rounded")).sort();
	const expected = icons.map((icon) => path.basename(icon.path)).sort();
	if (JSON.stringify(actual) !== JSON.stringify(expected)) throw new Error("Unexpected generated icon files.");
} else {
	if (fs.existsSync(destination)) throw new Error("Destination already exists; use --check, do not overwrite it.");
	fs.renameSync(build, destination);
}
console.log(`${check ? "Verified" : "Generated"} ${icons.length} icons; excluded ${files.length - icons.length}.`);
