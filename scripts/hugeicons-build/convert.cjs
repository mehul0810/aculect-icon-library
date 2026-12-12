"use strict";

const acorn = require("acorn");

function literal(node) {
	if (node && node.type === "Literal" && ["string", "number"].includes(typeof node.value)) return node.value;
	if (node && node.type === "ArrayExpression") return node.elements.map(literal);
	if (node && node.type === "ObjectExpression") {
		const result = Object.create(null);
		for (const prop of node.properties) {
			if (prop.type !== "Property" || prop.computed || prop.method || prop.kind !== "init") throw new Error("Non-data property.");
			const key = prop.key.type === "Identifier" ? prop.key.name : literal(prop.key);
			if (typeof key !== "string" || ["__proto__", "constructor", "prototype"].includes(key) || Object.hasOwn(result, key)) throw new Error("Invalid or duplicate property.");
			result[key] = literal(prop.value);
		}
		return result;
	}
	throw new Error("Non-data JavaScript node.");
}

function parseIcon(source) {
	const ast = acorn.parse(source, { ecmaVersion: 2022 });
	const declarations = ast.body.filter((node) => node.type === "VariableDeclaration");
	if (declarations.length !== 1 || declarations[0].declarations.length !== 1) throw new Error("Unexpected icon declaration.");
	return literal(declarations[0].declarations[0].init);
}

function escape(value) {
	return String(value).replaceAll("&", "&amp;").replaceAll('"', "&quot;").replaceAll("<", "&lt;").replaceAll(">", "&gt;");
}

function convert(nodes) {
	if (!Array.isArray(nodes) || nodes.length === 0) throw new Error("Empty icon.");
	const paths = [];
	for (const row of nodes) {
		if (!Array.isArray(row) || row.length !== 2 || row[0] !== "path" || !row[1] || typeof row[1] !== "object") throw new Error("Unsupported geometry.");
		const a = row[1];
		if (Object.keys(a).some((key) => !["d", "stroke", "strokeWidth", "strokeLinecap", "strokeLinejoin", "fill", "fillRule", "clipRule", "transform", "key"].includes(key))) throw new Error("Unsupported presentation.");
		if (typeof a.d !== "string" || !/^[a-zA-Z0-9.,+\-\s]+$/.test(a.d)) throw new Error("Invalid path.");
		if (a.fillRule !== undefined && !["evenodd", "nonzero"].includes(a.fillRule)) throw new Error("Invalid fill rule.");
		if (a.clipRule !== undefined && !["evenodd", "nonzero"].includes(a.clipRule)) throw new Error("Invalid clip rule.");
		if (a.transform !== undefined && (typeof a.transform !== "string" || !/^[a-zA-Z0-9.,+\-\s()]+$/.test(a.transform))) throw new Error("Invalid transform.");
		const stroked = a.stroke === "currentColor" && String(a.strokeWidth) === "1.5" && a.strokeLinecap === "round" && a.strokeLinejoin === "round" && (a.fill === undefined || a.fill === "none");
		const filled = a.stroke === undefined && a.fill === "currentColor";
		if (!stroked && !filled) throw new Error("Unsupported stroke or fill.");
		let attrs = `d="${escape(a.d)}" fill="${stroked ? "none" : "currentColor"}"`;
		if (stroked) attrs += ' stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"';
		if (a.fillRule !== undefined) attrs += ` fill-rule="${escape(a.fillRule)}"`;
		if (a.transform !== undefined) attrs += ` transform="${escape(a.transform)}"`;
		paths.push(`<path ${attrs}/>`);
	}
	return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" class="icon-library-hugeicons">${paths.join("")}</svg>\n`;
}

module.exports = { parseIcon, convert };
