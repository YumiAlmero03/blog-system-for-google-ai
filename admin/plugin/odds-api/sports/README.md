# Sport / Competition API layouts

Open **Odds API → Sport / Competition** (`/admin/plugin/odds-api/sports/`). Admin and super-user accounts can manage layouts; editors cannot. The old Odds API and sports-livescore admin pages redirect here. The editor lists enabled categories with active, enabled tournaments from Sports Registry.

## Build a layout

1. Choose a sports category and layout type. Active registered feeds are created automatically with blank visual designs. Enter its name, a complete public HTTP(S) JSON API URL, enabled status and 1–4 columns.
2. Set the root path to `$` for a top-level record/list, or e.g. `$.data` for a wrapped list. Click **Test / Load API**. This previews disabled layouts too, without publishing them.
3. Add discovered fields or arrays. Adding a nested field automatically creates its enclosing loops. Discovery samples up to 100 items at each array level and merges available keys, including optional keys appearing in later records. Add custom paths for absent optional fields.
4. Select a block to edit its label, path, visibility, field/loop type, Title/Data/Description role, or text/decimal/date/datetime format. Blank fallback skips missing values; a configured fallback displays instead. Zero and false are retained.
5. Loops repeat their child blocks for each array item. Nested loops have their own 1–4 column setting. Fields can reference the current item or an enclosing record. Move blocks within their group with the drag handle or arrows. Remove and re-add fields as needed; undo/redo is available until reload.
6. Click **Test / Load API** again to preview changes, then **Save layout** to publish. Copy the embed code, adding the full HTTPS site address for other websites.

Paths start with `$` and are relative to each selected root record: `$.home_team`, `$.bookmakers[]`, `$.bookmakers[].markets[].outcomes[].price`. Property names containing punctuation use quoted notation, e.g. `$["competition.name"]`. Root paths cannot cross nested arrays; represent those arrays with loops. Changing a field to a loop requires an array path ending `[]` and child blocks. Invalid paths/scopes are rejected on preview/save.

Column counts apply to root records and to repeated items within each loop. Narrow screens/containers reduce the number automatically. Dates use the viewer's timezone; decimal formatting uses their locale. Values and labels render as text, never HTML. There is no template/expression execution.

## Active sports layouts

Provider credentials, regions and the master on/off switch remain in Settings. Markets and bookmakers stay configured per iframe feed while the visual layout is shared by category. Migrated layouts retain their sport selector and server-expanded `{sport}`, `{apiKey}`, `{regions}`, `{markets}`, `{bookmakers}` URL placeholders. The key placeholder is restricted to `api.the-odds-api.com`. The saved catalogue provides sport titles/groups. Both the provider master switch and the layout switch must be on.

### Shared category layouts

The editor groups active registered tournament feeds by sports category, so a visual layout can be edited once for the category instead of separately for every tournament. Saving a category layout copies only `layout_config` to other feeds in that category and layout type; each feed keeps its sport key, API URL, markets, bookmakers, status, and other settings. The lowest active feed ID is used to open each group. Outrights are grouped separately from tournament feeds. Football and soccer category slugs share a group.

The editor automatically creates a blank feed for a newly active registry tournament. A separate outrights feed is created when the tournament advertises outrights. Blank layouts are not published by the public API; saving a design makes enabled feeds available.

### Deleting old layouts

**Delete old layouts and rebuild active sports** permanently removes every saved row from the sports `iframes` table, then creates new blank feeds for enabled categories and enabled, active tournaments. Outrights receive a separate feed when supported. Blank designs are kept out of the public layout list until you save a design. If no eligible tournaments exist, the reset is rejected without changing saved data.

Existing custom iframe IDs and embeds stop working after the reset. ID `1` is recreated as the first fresh feed so the legacy default iframe route remains available, but its old design is removed. Back up the database first if any old configuration may be needed.

For a new generic layout, enter the complete URL including its desired sport key and query parameters. Any credentials in that URL are private configuration visible only to administrators and stored in the protected SQLite database. Public output includes only selected values, not the saved URL or unselected response fields. Do not select secret response fields for public display.

## Storage, limits and deployment

The existing `sports-livescore.sqlite` `iframes` table stores per-feed settings and visual designs, with additive columns `api_url`, `enabled`, `root_path`, `columns_per_row`, `layout_config`, `catalog_url`, `item_limit` and `bookmakers`. First use migrates old block selections, roles, labels and ordering into nested layout JSON. `matches` and the legacy source remain intact. New edits use `layout_config`; old `blocks` remain a compatibility snapshot, not a second editor.

`sport_api_cache` stores expiring JSON responses for 300 seconds and failure cooldowns for 60 seconds. URL hashes are cache keys; layout changes reuse the same response. Expired rows are purged on subsequent fetches. No sample-response table is created. Provider credentials remain in `odds-api.sqlite`; generic URL credentials are in `sports-livescore.sqlite`. Protect both databases and backups. Storage follows `APP_STORAGE_DIR`, falling back to `admin/storage`.

The server accepts public HTTP(S) URLs on ports 80/443, verifies TLS, blocks private/reserved literal and DNS addresses, pins validated DNS answers, disables redirects/proxies, limits bodies to 2 MB and uses 5-second connection/15-second transfer timeouts. Failures log a source hash, not credentials, URLs or response bodies. Discovery is bounded to 500 paths/depth 12; layouts to 120 blocks/depth 8; output to 200 root records and 100 items per nested loop with a global block budget. Truncation is reported publicly.

Keep `admin/storage`, `admin/includes`, module `includes` and admin scripts inaccessible over HTTP. Apache rules cover private directories; configure equivalent nginx denies when nginx does not process `.htaccess`. PHP needs PDO SQLite and cURL, and PHP 8.2+ for public-address validation.

Public `GET /api/sports-layout.php?id=N&sport=KEY` returns the saved projected layout. `sport` is optional for migrated catalogues. `/api/odds-api.php` remains the legacy raw Odds API endpoint; it does not expose the new generic layout contract. See [API documentation](/admin/API.md).

## Verification

Run `php admin/test/test-sports-api.php` and `php admin/test/test-odds-api.php` from the site root. Tests use isolated temporary storage and injected fixture transports; no real provider key or network is required. Browser integration additionally verifies authenticated Settings, discovery, nested insertion, native drag/drop, save/reload, escaped public output and mobile layout.

### Iframe and preview styling

The iframe uses the local `../public/index-Iycxdcl7.css` theme and Tailwind utilities. The live preview loads these same styles inside a shadow root so public resets cannot override admin navigation or form controls. No localhost asset server is required. Saved column counts remain responsive, fractional row widths account for gaps, and every nested loop has a border. Styling changes do not modify saved layouts.

Date display is limited to game/cutoff fields (`commence_time`, `game_time`, `cutoff_time`, `cutoff`, or Game Date/Cutoff Date labels) and keys containing `date` (case-insensitive). These render with the match time (for example `December 13, 2026, 7:00 PM`), or date-only (`December 13, 2026`) when the input is a calendar date string or configured as Date Only. Other numeric fields, including points, h2h, spreads and odds, remain numeric even when an older saved layout specifies a date/time format. The preview and iframe share this formatter; saved records are unchanged.

### Public sports-list visibility

`/odds-api/sports.php` includes tournaments with **Active in API** checked (`active=1`) when both the category and tournament are enabled in the Sports Registry. Eligible tournaments appear even without a saved layout. The flat and nested layout lists include enabled, designed layouts for eligible tournaments. Turning off any of those registry switches removes the affected tournaments and layouts on the next request. A successful Admin **Sync Sports** disables enabled tournaments missing from the `/v4/sports/` catalogue and retains their registry and participant records. Invalid or empty catalogues leave tournament statuses unchanged. The `category`, `sport` and output view filters work together. Public `all` and `include_disabled` cannot override registry visibility.

Tournament and category totals reflect all eligible registry records, including tournaments without a layout. Categories with no eligible tournaments are hidden by default (`include_empty=1` may still return an empty category). No response fields or database changes.

Layout status controls whether the iframe appears in the flat and nested layout lists. The tournament remains eligible based on its registry status. Saved records remain intact and toggles take effect on the next request.

The editor no longer displays the old per-feed saved-layout list. To reuse an earlier **Download layouts** export, upload its version 1 `sports-layouts` JSON under **Import saved designs**, select one layout from the file, and select an active destination category/type. Its visual layout blocks are applied to every feed in that group; the source sport does not need to be active. Feed URLs, IDs, bookmaker settings, and other source settings are ignored, and destination feed settings are preserved. Regression: `php admin/test/test-sports-api.php`.

At iframe/preview widths of 640px or less, cards, nested loops and row fields stack vertically at full width. Desktop widths retain saved column/row settings. Mobile iframe headers also stack. Saved layout data is unchanged.
