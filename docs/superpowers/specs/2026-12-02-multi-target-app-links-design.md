# Multi-target app links: design

Date: 2026-12-02. Builds on the uncommitted 0.9.0 work (fixed-host https templates and the overview/edit admin screen).

## Intent and why

The owner wants to stick barcodes/QR codes (generated with their own label software) on things bought on AliExpress: parts, boxes, storage bins. Scanning one with a phone opens a readable URL such as `https://example.com/ali/8123456789/1005006`. That URL should show a page with several destinations filled in from the same values: for example "View order" (`https://www.aliexpress.com/p/order/detail.html?orderId={orderId}`) and "View product" (`https://www.aliexpress.com/item/{productId}.html`), and possibly destinations in other apps (e.g. an Obsidian note about that part).

Success: one short, stable URL per label, and from it a single tap reaches each relevant destination.

## Goals

- An app can have **several targets**. Each target has a label and a URI template that uses (a subset of) the app's path placeholders.
- One readable URL shows a page with a button per target that can be filled.
- Optional trailing path parts are supported, so the same app serves `/ali/{orderId}` (box with a whole order) and `/ali/{orderId}/{productId}` (single part). Path template: `{orderId}[/{productId}]`. A target is shown only when all its placeholders have values. A target may use only the optional placeholder (e.g. "View product" uses only `{productId}`).
- Targets may use different schemes/hosts: any allowed app scheme or an https template with a fixed host (0.9.0 rules).
- Existing apps and links keep working unchanged.

## Non-goals

- Generating QR codes, barcodes or printable labels (the owner uses their own software).
- User-written HTML page templates.
- Per-target click statistics (a page visit counts once, as today; clicking a button is not counted).
- Device detection or automatically choosing the "best" target.

## Anti-goals

- No open redirects: a readable URL can never lead to an arbitrary host. Every target is a template with a fixed scheme, and https targets have a fixed host.
- No breakage of existing readable URLs, YOURLS short links, counters or `hmm_open_owners` associations.
- No arbitrary HTML/JS from configuration; the public page keeps its strict CSP and escapes all values.

## Approaches considered

- **A. Extend apps with multiple targets (chosen).** One concept, and existing apps become single-target apps that behave exactly as today. Costs a more complex template model and edit form.
- **B. Separate "link page" type next to apps.** Leaves apps untouched, but duplicates routes, validation and admin UI, and gives the user two near-identical concepts. Rejected.
- **C. User-written HTML template with placeholders.** Maximally flexible, but an XSS/CSP risk and awkward to edit. Rejected.

The owner chose A.

## Decided behaviour

### Data model and compatibility

- Stored definition per app: `label`, `path`, `constraints`, and `targets`: an ordered list of `{label, uri}`.
- Legacy definitions with a single `uri` (all existing installs and presets) are read as one target. The label is the app label. Saving from the new admin writes the `targets` form. Presets are unchanged in behaviour.
- Constraints remain per path placeholder and apply to all targets.

### Validation (per app)

- Path template rules are unchanged.
- Each target's URI template follows the existing URI rules, including the 0.9.0 https/fixed-host rule, the forbidden schemes, and the rule that an https host cannot be the YOURLS host.
- Every placeholder in a target must exist in the path template. Within a target it is still used at most once.
- **Single-target apps** keep today's rule: the target must contain exactly the path placeholders, with optional/required status matching. This keeps native creation and round-tripping unchanged for them.
- **Multi-target apps** may have targets with a subset of placeholders. At least one target is required, and at most 10. Target labels are required for multi-target apps, unique within the app, and at most 100 bytes.

### Resolving a readable URL

- The path is decoded into values exactly as today (constraints checked).
- Visible targets are those whose placeholders all have values, in configured order.
- Zero visible targets results in the normal "unavailable" 404.

### Public page

- **One visible target:** behaves exactly as today. It shows the "Open in app" button and auto-opens (`location.replace`).
- **Two or more:** no auto-open. The page shows the app label and the values (e.g. `orderId 8123456789 · productId 1005006`) and one button per target, with its label. Each button shows its destination underneath, as today's page shows the URI. The "short link / Copy" section is unchanged.

### Identity, ownership and counting

- Single-target apps: identity is unchanged (hash of the resolved URI), so existing `hmm_open_owners` entries stay valid.
- Multi-target apps: identity is based on the **canonical readable route**, meaning the app key plus the canonically re-encoded path values. `/ali/1` and `/ali/1/2` are therefore different links, and alternative encodings or gateways of the same route are the same link.
- Visit counting, HEAD exclusion, owner selection and auto-creation keep their current semantics, keyed on that identity.

### Native YOURLS creation

- Pasting the readable URL itself works as today for all apps.
- Pasting a target URI (e.g. the AliExpress order URL) into YOURLS turns it into the readable URL only when the matched target supplies every *required* path placeholder. Otherwise it stays an ordinary short link: for example, a product URL alone cannot build `{orderId}[/{productId}]`. If several targets of several apps match, the first app/target in configured order wins, as today.
- Ordinary https URLs that match no target remain native short links (0.9.0 rule).

### Raw gateway

`/_/<uri>` stays single-URI: it opens a URI only if it is a valid single destination under the existing rules (https only when matching some target template exactly). It never shows a multi-target page.

### API

- `open-resolve`: keeps `uri`. This is the first visible target, for backward compatibility. It adds `targets: [{label, uri}]`.
- `open-convert`: unchanged semantics (URI to readable URL, using the native creation rule above).
- `open-apps`: adds `targets` per app. `uri_template` stays, set to the first target.

### Admin

- Apps table: the "Opens" column lists each target as label and template.
- Edit/add form: the path template, then a "Targets" list. Each row has a label, a URI template and a remove checkbox, with one empty row at the end for adding a target (saving with a filled empty row adds it; a further empty row appears after save). No JavaScript is required.
- The help box gets the AliExpress example: path `{orderId}[/{productId}]`, targets "Order" → `https://www.aliexpress.com/p/order/detail.html?orderId={orderId}` and "Product" → `https://www.aliexpress.com/item/{productId}.html`.
- Validation errors keep the submitted values, as in 0.9.0.

## Constraints

- PHP 8.1+ / YOURLS 1.10.6, no build step or dependencies, CSP on the public page unchanged.
- The test suites (`scripts/check.py`) must keep passing. New behaviour gets tests in the same style (unit tests in `tests/templates.php`, HTTP checks in `tests/check_http.py`).
- Version 0.10.0, with the README updated.

## Calls made after the builder check (author's calls, not discussed with the owner)

1. **Identity changes when an app's target count changes.** Adding a second target to an app (or going back to one) switches its links between URI-based and route-based identity. To keep the "never break owners" anti-goal, every successful app save **re-keys `hmm_open_owners`**: for each owner entry, look up its keyword's stored URL, compute the identity under the new definitions and move the entry. Drop entries whose keyword is gone or no longer resolves, which matches the current "select again" behaviour. This happens in the same save, after validation and before writing. It needs a test that adds a second target to an app with a selected owner and checks that the owner survives.
2. **Partial target matches when creating links.** "Readable link possible" and "accepted by the raw gateway" are two separate checks:
   - **Native creation and `open-convert`:** an **https** URI that matches a target but cannot fill all required path placeholders is *not* an app link. It stays an ordinary YOURLS short link, and `open-convert` returns its normal "not an app link" error.
   - **Custom schemes:** non-https URIs keep today's behaviour. An enabled scheme that cannot be simplified uses the raw `/_/…` fallback.
   - **Raw gateway:** it keeps accepting an https URI that exactly matches any target (fixed host, so it is safe).
3. **Rollback to 0.9.0.** Single-target apps are saved in the legacy format (`uri` field, no `targets`). `targets` is written only for apps with two or more targets. A rollback then only breaks multi-target apps, and the README says so. Add a test that saving a single-target app stores `uri`.

## Left to the builder

- Internal structure (e.g. `Router::resolveTargets()` next to a canonical `resolve()`), how legacy definitions are normalised, and exact error wording.
- Exact page and admin markup/CSS, within the existing 0.9.0 style.
