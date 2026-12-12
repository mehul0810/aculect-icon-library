# Bundled additions for 1.3.0

This is the development inventory, not publication or legal clearance. Each
collection is pinned. Keep the original notices even when only a subset is
included. The selection does not convey ownership of any third-party name,
trademark or product identity. No remote installation is involved.

| Family and grant | Selection and conversion |
| --- | --- |
| [Lucide 1.47.0](https://github.com/lucide-icons/lucide/blob/3b9ea6d08707edc439f25a4c354cb0d6b8bee973/LICENSE) (ISC and Feather MIT) | 1,837 outlines. Convert supported primitives to equivalent stroked paths. Exclude eleven product or mark candidates. |
| [Keyline Icons](https://github.com/keyline-icons/keyline-icons/blob/0a4385b467690653498a67917e554d1de6a6bfd1/LICENSE) (MIT) | 992 rounded Stroke drawings. No sharp, fill fallback, two-tone or duotone variants. Eight product or mark candidates omitted. |
| [Hugeicons Free 4.3.5](https://github.com/hugeicons/hugeicons) (MIT) | 272 generic Stroke Rounded icons selected by source filename. Only the free package, no Pro content or separate website/static asset downloads. |
| [Fluent UI System Icons 1.1.341](https://github.com/microsoft/fluentui-system-icons/blob/9cf8af0f95a555918a60b8147a2f33a6a1248442/LICENSE) (MIT, retain [NOTICE](https://github.com/microsoft/fluentui-system-icons/blob/9cf8af0f95a555918a60b8147a2f33a6a1248442/NOTICE)) | 2,428 pairs (4,856 SVGs) of Regular and Filled 24px icons. Use currentColor only for single-color drawings. Skip incomplete pairs, unsupported drawings, other sizes and flagged product names. |

For the exact inventory consult each `assets/icons/<slug>/manifest.json`
and `exclusions.json`. The 1.2.0 feasibility reports are historical.
Simple Icons is not included; see [the separate rights review](simple-icons-review.md).
Scope exclusions and the upstream notices are not a trademark audit.

## Reproduction

Use an isolated scratch copy of the plugin's build scripts and source helpers
with empty destination directories (the family directories must not exist).
Do not overwrite existing imports. Use clean upstream checkouts at the
revisions linked above. For Hugeicons use the unmodified
`@hugeicons/core-free-icons@4.3.5` npm tarball. The importer verifies the
SHA-512 before extracting and parses the data without executing upstream JS.

```sh
php scripts/import-lucide.php /path/to/lucide
php scripts/import-keyline.php /path/to/keyline-icons
php scripts/import-fluent-ui.php /path/to/fluentui-system-icons
npm ci --ignore-scripts --prefix scripts/hugeicons-build
node scripts/import-hugeicons.cjs /path/to/hugeicons-core-free-icons-4.3.5.tgz
php scripts/build-catalog-metadata.php
php scripts/validate-manifests.php
```

Compare every generated file against the reviewed import before changing
a source revision. Recheck the grants, logo exclusions, geometry, preserved
styles in both supported Core versions and compressed and uncompressed size.
Never change existing IDs or allow missing notices to pass packaging.
WordPress 7.1 strips stroke attributes, so the marker selectors in
`assets/icons.css` preserve the approved widths, caps, joins and dot fills.
WordPress 7.2 also receives the native attributes.
