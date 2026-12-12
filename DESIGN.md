# Aculect Icon Library Design Guidance

## Direction

Build a quiet, task-focused WordPress admin tool for choosing and maintaining
icons. Prioritize recognizable controls, scannable library rows, accurate state,
and inspectable artwork. Keep the product's identity visible without turning
administration into a marketing page.

This is implementation guidance, not a claim that every accessibility or
responsive check has passed. The product behavior lives in [PRODUCT.md](PRODUCT.md).

## Navigation And Actions

Keep the existing **Appearance > Icons** destination and three named tabs:

| Tab | Primary task | Main actions |
| --- | --- | --- |
| Library | Manage selected families and styles | Open family, enable or disable |
| Install Library | Inspect bundled artwork and choose a family | Preview, Install Library, Remove from Library |
| Upload | Manage custom SVGs | Choose file, name and label, upload, relabel, delete |

The library browser and previews must remain useful before selection. Installing
adds a bundled family in the disabled state; enabling is a separate action in
Library. Explain this once at the decision point. Do not introduce download,
remote-catalog, migration, or progress-job UI for the bundled workflow.

Use **Remove from Library** for a non-destructive bundled selection change.
Use **Delete** for permanent custom-icon removal, with the saved-content
consequence stated before confirmation. Keep these labels and behaviors distinct.

## Layout And Visual Language

- Extend `assets/admin.css` and the existing WordPress admin controls. Use the
  admin theme color variables for accents and visible focus states.
- Prefer aligned rows for library/status comparisons and an unframed grid for
  artwork previews. Use compact headings and restrained borders; avoid nested
  cards, oversized introductions, decorative backgrounds, and extra sections
  that do not support an admin task.
- Keep icon previews large and clear enough to inspect their actual geometry.
  Preserve multicolor or fixed-color artwork where required; do not assume
  every icon follows `currentColor` or supports outline rendering.
- Use existing Dashicons in plugin admin controls and WordPress components in
  DataViews. Do not add an icon dependency for controls already covered.
- Preserve readable labels and stable control dimensions when loading text,
  error messages, long names, or counts change. Wrap content rather than clip
  action text or overlap adjacent controls.
- Keep library detail filters and return navigation in predictable positions.
  Mobile layouts must keep search, tabs, and consequential actions reachable.

## Interaction States

- Empty Library leads to **Install Library**; an empty search is distinct from
  a failed request. Do not present an unavailable response as an empty catalog.
- Confirm success from the completed request. Show actionable errors and offer
  Retry where supported; keep existing same-query results if a refresh fails.
- Show one success notice per completed action. Enhanced library controls use
  the confirmed REST state without rebuilding the icon preview. Keep one toggle
  in flight at a time and refresh the correct destination if navigation has
  already started. Consume transient URL flags on the fallback path so history
  does not replay notices; keep server-rendered feedback without JavaScript.
- Reuse recently visited views and uploaded-icon results only in this open
  screen, for at most 30 seconds. Bound cached entries and their size, discard
  them when a mutation starts and finishes or the window loses focus, and never
  cache failed responses. Cold visits and expired entries still require a request.
  The first visit to Upload uses normal page navigation so WordPress can load its
  DataViews dependencies there only. Defer the local table script until the
  first nonempty list response. Show an empty status before the first upload;
  after the table loads, keep search available even for zero matches. A failed
  table download must be retryable. Already loaded Upload views can be remounted.
- Navigation must ignore stale responses and tear down abandoned requests,
  dialogs, and document listeners. Do not leave an upload dialog on another tab.
- Preserve keyboard focus through pagination and retry recovery. Dialogs need
  an accessible name, contained focus, Escape handling, and a sensible return
  destination. Provide visible labels and names for icon-only controls.
- Retain ordinary URLs and server-rendered forms where available. When
  enhancement scripts fail, keep notices and the upload form available and
  identify which enhanced listing controls cannot operate.
- On Upload, keep the local file preview, display label, stable icon name,
  and submit button together above the saved-icon list. Stack them on narrow
  screens. Choosing a file must not send it to the site or add it to the list.
  Preview pixels only; server validation still decides what can be stored.
  File changes may refresh suggestions but must preserve manually edited values.
- Group the saved thumbnail and display label. Keep the registered name and
  the Rename and Delete menu accessible at narrow widths.
- If the stored artwork cannot be verified, keep the row and show an unavailable
  preview in the same space. Sorting by Icon name orders by identifier, not label.
- Keep previews and discovery paginated. Avoid loading every custom SVG or
  inserting an entire catalog into the DOM to support one page of results.

## Copy And Accessibility

Use short, destination-accurate labels. Explain material consequences and
recovery steps; omit implementation jargon and feature-tour text from routine
admin screens. Do not imply that disabling or removing a bundled selection
deletes saved artwork.

Use semantic links for navigation, buttons for commands, and labeled state
controls for enable/disable. Maintain active-tab semantics, useful status
announcements, visible focus, sufficient contrast, and non-color state cues.
Test keyboard interaction, long content, narrow viewports, and error states
when their behavior changes. Screen-reader checks are excluded by owner
direction; do not substitute another screen reader or claim those checks passed.

## WordPress.org Banner

The directory banner is separate from the admin UI. On ivory drafting paper,
use the original Aculect logo tile without a wordmark above the semibold
**Icon Library** heading. Use near-black for the finished icon outlines and
Aculect blue (`#2563FF`) for construction lines. Center the four hollow blue
sparkles on intersections of the faint paper grid, not on the ruler ends.
Keep the grid visible through each sparkle.

Use regular-weight type for the approved description, without a library count:

> Pick the icon that fits your design.\
> Use your own SVGs alongside library icons\
> in the WordPress Icon block.

Inspect both banner sizes at their intended display size. The
[branding guide](docs/branding/README.md) identifies the approved source PNGs.

## Implementation And Review

Admin markup and actions are owned by `src/AdminPage.php` and
`src/AdminActions.php`; navigation/styles by `assets/admin.js` and
`assets/admin.css`. Uploaded-icon DataViews are authored in
`assets/src/custom-icons-dataviews.js`, then rebuilt into `assets/build/`.
Bounded native picker behavior uses `assets/bounded-picker.js` and its stylesheet.
The collection tabs run horizontally at viewport widths up to 781px and
vertically above that. Match the announced orientation and arrow-key navigation
to the layout; leave perpendicular arrows to the browser. Resizing must not
reset the active collection or move focus away from its tab.
Only the tile matching the saved icon identifier has `aria-current="true"`.
When the current page or filter hides it, no other tile inherits that state.
The initial request returns Core collection tabs and the first bounded icon
page together. Subsequent requests return just the selected page.
If initial artwork cannot load, retain the authorized collection tabs alongside
the visible error so editors can switch to a healthy collection or retry. Do not
turn permission, collection-discovery, or unsupported-registry errors into success.
Generated bundled indexes retain manifest order; dynamic providers and filtered
manifests keep using their live rows. Only the returned page loads SVG artwork.
The release ZIP resolves bundled paths from local family packs. The picker
still works with registered icon names and does not download an artwork pack.

Within `admin.js`, cache helpers own retention, the API middleware owns mutation
invalidation, and navigation coordinates request ordering separately from fetch,
render, module mounting, and notice cleanup. Both caches share one invalidation
epoch: late responses cannot repopulate a cache across a mutation. Each cache
retains at most six entries, each no larger than 262,144 serialized characters,
with a 30-second lifetime. Store HTML strings and list data, never mounted DOM
nodes or React roots. Suppress retention while mutations are pending and clear
both caches on errors, blur, page hide, or hidden visibility. Load the Upload
module only when its view mounts; do not prefetch private lists. Server checks
still authorize every request, and cached reads never authorize a mutation.

For UI changes, review the actual desktop and mobile render, keyboard/focus,
loading, empty, error, and success states. Capture evidence against the tested
revision and package. Directory image locations and caption numbering are
documented in [branding guidance](docs/branding/README.md); existing cleaned
screenshots do not replace validation of a changed UI.
