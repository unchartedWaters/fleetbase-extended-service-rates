# Design rules

Extended Service Rates lives inside the Fleetbase console and follows the same design rules as the other unchartedWaters extensions (first written down for the QuickBooks extension). It builds from the console's parts (`@fleetbase/ember-ui` 0.4.7: Button, InputGroup, form inputs) and its Tailwind palette (Tailwind 3.4, defaults except the console's `sky` override). The tokens are in [design-tokens.json](design-tokens.json): each token's `usage` names the Tailwind classes it stands for, with their `dark:` variants.

The last section, [Where the UI differs](#where-the-ui-differs), lists what in the current templates does not follow these rules yet.

## Content fundamentals

Copy lives in `translations/en-us.yaml`.

- **Say what is true and what to do.** "The order could not be priced because of an error. It was not changed." A state, then what happened to the person's data or what to do next.
- **Explain why something is unavailable, next to it.** "You don't have permission to do this. Ask an administrator for the Extended Service Rates permissions." Never a silent disabled control, never a tooltip.
- **Name where things are.** Point to the setup guide section by name ("see Loading customers in the setup guide").
- **Consequences in full** before a change that cannot be taken back, and a confirmation step for it (the large-change and save-anyway prompts).
- Sentence case for buttons and labels; status lines are full sentences with a period; no exclamation marks, no emoji.
- Write product names as they are: Fleetbase, Fleet-Ops, Extended Service Rates.

## Visual foundations

**Neutral first.** Text and surfaces are gray; colour carries meaning. `link` (blue) opens a record, `danger` marks errors, the yellow `alert-warning-*` and red `alert-danger-*` boxes hold warnings and errors, and badges (`badge-*`) label a row's state.

**Every colour has a dark value.** Write the light class and its `dark:` pair together, as the token gives them (`text-gray-500 dark:text-gray-400`). A light class alone shows its light value on the dark theme.

**Text.** Most text is `text-sm`; help, badges and grid cells are `text-xs`; labels and table heads are `font-semibold`. Strong text is `ink`, body and labels `ink-body`, secondary `ink-secondary`, help and empty states `ink-muted`. The family is the console's `"Inter UI", Arial, Helvetica, sans-serif`; identifiers and JSON are `font-mono`.

**Structure.** Sections are cards: `rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800`. Inside, blocks are spaced with `space-y-*` or `mb-*` from the spacing tokens; sections on a page with `space-y-6`.

**Depth.** Flat: `shadow-sm` on cards, the console's shadows on buttons and inputs. No gradients.

**Contrast.** Text is at least 4.5:1 on its ground in both themes (3:1 for icons and for a border that shows where a control is, such as an input's edge; a card's border is decoration and exempt). The console's own button fills are the exceptions: white on `primary` is 3.75:1 and on `button-warning` 1.92:1, so do not use `@type="warning"` for a button (see below).

**Focus and names.** Every control has an accessible name. The console's `<Button>` does not pass `@title` to its `<button>`; give an icon-only button an `aria-label`, which reaches it through `...attributes`.

## Iconography

Font Awesome icons by name through `<Button @icon>` and `<FaIcon @icon>` (`trash` for remove). An icon beside a label needs no name of its own; an icon-only button needs an `aria-label`.

## Components

### Button

The console's `<Button>`. `@type="primary"` for the action that moves the task forward (save, price), `"danger"` for remove and destructive confirmations (white on `button-danger`, 4.83:1), `"default"` for everything else, `"link"` for a text action inside a sentence. Not `"warning"`: its white label is 1.92:1. Sizes `xs` in grids and lists, `sm` (the default) elsewhere.

### Card

A `<section>` with the card classes above. Heading `<h3 class="text-base font-semibold text-gray-900 dark:text-white">` (`ink`); body `text-sm`.

### Alert box

A warning or error that stays on the page.

- Warning: `rounded-lg border border-yellow-300 bg-yellow-50 p-4 text-sm text-yellow-900 dark:border-yellow-700 dark:bg-yellow-950 dark:text-yellow-100`.
- Error: `rounded-lg border border-red-300 bg-red-50 p-4 text-sm text-red-800 dark:border-red-700 dark:bg-red-950 dark:text-red-200`, with `role="alert"` when it appears after an action.
- Info (the setup checklist): `rounded-lg border border-blue-200 bg-blue-50 p-4 dark:border-blue-800 dark:bg-blue-900/30` (`info-box-*`), text `ink` / `ink-body`.
- Always set the text colour on the box itself; first line `font-semibold` as its title.

### Badge

`rounded px-1.5 text-xs` with one `badge-*` pair: info (`bg-blue-100 text-blue-900 dark:bg-blue-900 dark:text-blue-100`) for Default, danger for a problem count, warning for Stale, success for Current.

### Link button

A `<button type="button">` or `<LinkTo>` that opens a record: `font-semibold text-blue-600 hover:underline dark:text-blue-400` (`link`).

### Tabs

`<LinkTo>` in a row, `py-3 text-sm`, active `font-semibold border-b-2 border-blue-500` (`tab-active`).

### Form fields

Console inputs: `form-input` (`form-input-sm` in grids), `form-select`, `form-checkbox`. Help under the field `text-xs` `ink-muted`; errors `text-xs` `danger`. An invalid input gets `aria-invalid="true"` and a visible error text, not only a red border.

### Tables

`table-wrapper` / `table-fluid` from the console; cells and heads `px-3 py-2`, `text-left`, numbers `text-right`. Heads take the console table's own styles.

## Using it

- Use a class pair from a token's `usage`. `.github/workflows/check_design_tokens.py` fails CI when a template or component uses a Tailwind colour class no token documents; to add one, add it to a token's `usage` (or a new token) in `design-tokens.json` and to this page.
- Hexes in `design-tokens.json` are Tailwind 3.4.19's (the version the lockfile resolves; the console's own build was not checked). The `*-950` shades need Tailwind 3.3 or later. The console also adds its own palettes (`nightsky`, `night`, `midnight`, `moregray`) and overrides `sky` with a scale that has no 50 or 950; the tokens use none of them.
- The check reads classes, not their pairing: it cannot see a light class written without its `dark:` partner. Reviewers check that.

## Where the UI differs

From the templates at `03e684e`, most important first. These are not fixed yet.

1. **Icon-only buttons have no accessible name.** `<Button @type="danger" @icon="trash">` with no label: `quote-preview.hbs` lines 105 and 127, `item-list.hbs:11`, and `rate-list-grid.hbs:48`, whose `@title` the console's Button ignores; and the move up/down arrows, `item-list.hbs` lines 9, 10, 31 and 32. `customers-list.hbs` lines 58 and 59 show the right pattern. Add `aria-label={{t "…"}}`.
2. **Warning buttons are unreadable.** `@type="warning"` gives white on yellow, 1.92:1: `subtotal-fee.hbs:60`, `settings-panel.hbs:29`, `profile-editor.hbs:44`. Use `danger` for a destructive confirmation, else `primary` or `default`.
3. **Six warning boxes, and three lines inside a seventh, set no text colour**, so their text inherits the page's: `quote-preview.hbs` lines 158 and 164, `customer-details.hbs:16`, `subtotal-fee.hbs` lines 33 and 56, `fields.hbs:31` (which also uses `dark:bg-yellow-900`, not the token's `yellow-950`), and in the stale box `profile-editor.hbs` lines 35, 54 and 58. The console sets `html, body` to `text-gray-900` (`legacy.css`) and its dark theme changes only the background, so the dark-theme text is likely near-black on dark yellow. Not checked in the running console; if the dark page text is the console's `text-gray-900`, it is 1.22:1 on `bg-yellow-950`. Add `text-yellow-900 dark:text-yellow-100`.
4. **An invalid rate-grid cell may not show red.** `rate-list-grid.hbs:29` adds `border-red-500` to a `form-input`; the console's `.fleetbase-console .form-input` border rule is more specific, which is why the QuickBooks extension sets the red border inline. Not checked in the running console. The cell does set `aria-invalid`.
5. **Three gray texts have no dark value:** `rate-list-grid.hbs` lines 13 and 23, `holiday-fill.hbs:58` (`text-gray-500`, 3.04:1 on the dark card). Add `dark:text-gray-400`.
6. **Home-made alert boxes instead of the console's `<InfoBlock>`** (8 files). The QuickBooks extension uses InfoBlock (dark blue and yellow blocks); the two extensions' warnings look different. Moving to InfoBlock would change this extension's look, so it is a decision, not a fix.
7. **Cards are hand-built, not the console's `<ContentPanel>`,** and three radii are in use (`rounded`, `rounded-lg`, the console's `rounded-md`) where the QuickBooks extension uses one. Same kind of decision as 6.
8. **Two reds for errors:** `danger` (`text-red-600 dark:text-red-400`) for field errors and `danger-strong` (`text-red-700 dark:text-red-300`) for problem lists. One would do.
9. **The sticky save bar is darker than the cards in dark** (`dark:bg-gray-900`, `profile-editor.hbs:110`) while it matches them in light.
10. **`rating-tab` has no styles** (`templates/profiles/details.hbs`): the class does nothing.
11. **Copy uses contractions** ("don't", "won't": 74 lines) where the QuickBooks extension writes "do not". Either is fine; the extensions should pick one.
12. **Profile fields have no accessible name.** The console's `<InputLabel>` renders a `<label>` with no `for`, so `field.hbs:4` and `fields.hbs:5` name nothing: the inputs at `input.hbs` lines 4, 14, 16, 21, 23, 25, 27 and 56, `field.hbs:31` and `fields.hbs:7` are unnamed to a screen reader. Their help text shows only in a hover tooltip. Give each control an `id` and pass `for` to InputLabel (it takes `...attributes`), or an `aria-label`.
13. **The integer input shows its error only as text:** `input.hbs:16` has no `aria-invalid` when the error under it (line 18) shows.
14. **Two link buttons are not semibold:** `holiday-fill.hbs:2` and `templates/profiles/details/index.hbs:4`.
