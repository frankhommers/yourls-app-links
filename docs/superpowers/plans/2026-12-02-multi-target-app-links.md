# Multi-target App Links Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let one readable app URL (e.g. `/ali/{orderId}[/{productId}]`) show a page with several labelled targets filled from the same path values, without changing existing single-target apps.

**Architecture:** Each compiled app gets a list of targets. Single-target apps behave exactly as today. Multi-target apps are represented internally by a marker URI, `app-links:<key>/<canonical path>`, so all existing identity, ownership, counting and link-building code (which passes one "URI" string around) works unchanged. Only the public page and the API ask the router for the list of visible targets.

**Tech Stack:** PHP 8.1+, YOURLS 1.10.6 plugin API, no dependencies. Tests are plain PHP scripts plus a Python HTTP harness (`python3 scripts/check.py`).

**Spec:** `docs/superpowers/specs/2026-12-02-multi-target-app-links-design.md`

## Global Constraints

- PHP 8.1+ / YOURLS 1.10.6; no build step, no dependencies; public page CSP unchanged.
- `python3 scripts/check.py` must pass after every task.
- Existing readable URLs, short links, counters and `hmm_open_owners` entries keep working.
- No open redirects: every target is a fixed-scheme template; https targets have a fixed host (0.9.0 rules) and may not point to the YOURLS host.
- Multi-target apps: 1–10 targets; target labels are required, unique within the app and at most 100 bytes.
- Single-target apps are stored in the legacy format (`uri`, no `targets`); `targets` is written only for apps with 2 or more targets.
- Version 0.10.0.
- Do not commit: the user commits on request only (the 0.9.0 work is still uncommitted too). Each task ends with green checks instead of a commit.

## Review Focus

1. **Value encoding.** Order/product IDs with characters such as `%`, `/` and spaces must be percent-encoded in every target and in the canonical route, and `/ali/1/2` and `/_/ali/1/2` must yield the same identity. *Test: Task 2, `same($r->resolve('ali/a%20b/2'), $r->resolve('ali/a%20b/2'))` plus the target URI assertion.*
2. **Raw gateway with the marker.** `/_/app-links:ali/1` and `/_/app-links%3Aali%2F1` must 404 and never show a target page. *Test: Task 3 HTTP check.*
3. **Optional value present but empty.** A trailing slash, as in `/ali/8123/`, must not show "View product" with an empty ID. It should 404, like today's path rules for empty segments. *Test: Task 3 HTTP check.*
4. **Owner survives switching an app from one target to two.** *Test: Task 4.*
5. **Escaping on the multi-target page.** A target label containing HTML (`<b>x</b>`) and a value containing `"` must be escaped on the page. *Test: Task 3 HTTP check.*

---

### Task 1: Multi-target templates (compile, normalise, store)

**Files:**
- Modify: `open-links/Templates.php`
- Test: `tests/templates.php`

**Interfaces:**
- Produces:
  - `Templates::normalize(array $d): array`: returns `['label'=>string,'path'=>string,'constraints'=>array,'targets'=>list<array{label:string,uri:string}>]`. A legacy `uri` becomes one target whose label is the app label.
  - `Templates::store(array $normalized): array`: returns `['label','path','uri','constraints']` for one target, or `['label','path','targets','constraints']` for two or more.
  - Each app returned by `Templates::compile()` keeps `label`, `scheme`, `origin`, `pattern`, `path_template`, `uri_template` and `constraints` (scheme, origin and template taken from the first target), plus:
    - `'targets' => list<array{label:string,uri_template:string,scheme:string,origin:?string}>`
    - `'schemes' => list<string>` (unique)
    - `'values' => Closure(string $path): array`: decoded values that satisfy the constraints; throws `InvalidArgumentException` when the path does not match.
    - `'render' => Closure(array $values): list<array{label:string,uri:string}>`: only the targets whose placeholders are all present, in configured order.
    - `'encode' => Closure(string $uri): ?string`: a canonical path when some target matches exactly, every required path value is present and the path round-trips; otherwise `null`.
    - `'decode' => Closure(string $path): string`: the first visible target's URI (backwards compatibility for hook consumers).
    - `'web_match' => Closure(string $uri): bool`: true when any https target matches the URI exactly, even if it is a partial match.

- [ ] **Step 1: Write failing tests in `tests/templates.php`** (before the final echo):

```php
$ali=['label'=>'AliExpress','path'=>'{orderId}[/{productId}]','constraints'=>[],'targets'=>[
  ['label'=>'Order','uri'=>'https://www.aliexpress.com/p/order/detail.html?orderId={orderId}'],
  ['label'=>'Product','uri'=>'https://www.aliexpress.com/item/{productId}.html']]];
$c=Templates::compile(['ali'=>$ali])['ali'];
same(count($c['targets']),2);
same(($c['render'])(($c['values'])('8123/1005')),[['label'=>'Order','uri'=>'https://www.aliexpress.com/p/order/detail.html?orderId=8123'],['label'=>'Product','uri'=>'https://www.aliexpress.com/item/1005.html']]);
same(($c['render'])(($c['values'])('8123')),[['label'=>'Order','uri'=>'https://www.aliexpress.com/p/order/detail.html?orderId=8123']]);
same(($c['encode'])('https://www.aliexpress.com/p/order/detail.html?orderId=8123'),'8123');
same(($c['encode'])('https://www.aliexpress.com/item/1005.html'),null);       // partial: orderId missing
same(($c['web_match'])('https://www.aliexpress.com/item/1005.html'),true);
same(Templates::normalize(['label'=>'X','path'=>'{id}','uri'=>'x:{id}'])['targets'],[['label'=>'X','uri'=>'x:{id}']]);
same(array_key_exists('uri',Templates::store(Templates::normalize(['label'=>'X','path'=>'{id}','uri'=>'x:{id}']))),true);
same(array_key_exists('targets',Templates::store(Templates::normalize($ali))),true);
foreach ([
  ['targets'=>[]],                                                                  // none
  ['targets'=>array_fill(0,11,['label'=>'T','uri'=>'x:{orderId}'])],                // >10
  ['targets'=>[['label'=>'A','uri'=>'x:{orderId}'],['label'=>'A','uri'=>'y:{orderId}']]], // duplicate label
  ['targets'=>[['label'=>'','uri'=>'x:{orderId}'],['label'=>'B','uri'=>'y:{orderId}']]],  // empty label
  ['targets'=>[['label'=>'A','uri'=>'x:{orderId}'],['label'=>'B','uri'=>'y:{missing}']]], // unknown placeholder
  ['targets'=>[['label'=>'A','uri'=>'x:{orderId}'],['label'=>'B','uri'=>'https://{orderId}.example/x']]], // host placeholder
] as $change) rejects(fn()=>Templates::compile(['ali'=>array_replace($ali,$change)]));
```

- [ ] **Step 2: Run** `php tests/templates.php`. Expected: FAIL (`normalize` undefined / unknown key `targets`).

- [ ] **Step 3: Implement in `open-links/Templates.php`.**
  - `compile()` calls `normalize()` on each definition.
  - The existing per-URI checks (scheme, https host, query rules, placeholders used once) move into a private `compileTarget(string $uri): array` that returns the tokens, fields, scheme and origin.
  - **One target:** keep today's rule that path and URI placeholders must be equal, with matching optional/required status.
  - **Multiple targets:** each target's fields must be a subset of the path fields; enforce the label rules from the Global Constraints.
  - `encode`: try targets in order. `match()` the URI, `check()` the constraints, then `render()` the path. A `Missing template value` exception means a partial match, so skip that target. Return the path only if `match($path, $result) == $values`.

- [ ] **Step 4: Run** `python3 scripts/check.py`. Expected: all suites pass, including the existing preset and 0.9.0 https tests.

### Task 2: Router: marker identity, visible targets, app-link detection

**Files:**
- Modify: `open-links/Router.php`
- Test: `tests/templates.php`

**Interfaces:**
- Consumes: the compiled-app keys from Task 1. Apps registered through the `hmm_open_apps` hook may only have `scheme`, `decode` and `encode`; treat them as single-target.
- Produces:
  - `Router::MARKER = 'app-links:'`
  - `Router::isMulti(string $key): bool`
  - `Router::resolve(string $route): string`: unchanged for single-target apps and raw routes. For a multi-target app it returns `MARKER . $key . '/' . <canonical path>`, re-rendered from the values, and throws when no target is visible. A raw `_/` route whose URI starts with the marker (plain or percent-encoded) throws `InvalidArgumentException`.
  - `Router::targets(string $route): list<array{label:string,uri:string}>`: visible targets for a multi-target app. For anything else it returns `[['label'=>'Open in app','uri'=>resolve($route)]]`.
  - `Router::validateUri(string $uri): string`: accepts a marker URI only when `resolve(substr($uri, strlen(MARKER))) === $uri`. https is checked with `web_match` across all targets. Enabled schemes are the union of every app's `schemes`, falling back to `scheme`.
  - `Router::simplify(string $uri): string`: a marker returns its route. Otherwise it behaves as today, using each app's `encode`.
  - `Router::appLink(string $uri): ?string`: returns the URI that native creation and identity should use. A URI that a multi-target app encodes returns the marker. An https URI returns itself only if a single-target app encodes it, otherwise `null`. Any other enabled scheme returns `validateUri($uri)`. Unknown schemes return `null`.
  - `Router::matchesWebApp(string $uri): bool`: now delegates to each app's `web_match`.

- [ ] **Step 1: Write failing tests** in `tests/templates.php`, reusing `$ali` from Task 1:

```php
$r=new Router(Templates::compile(['ali'=>$ali]+Templates::presets()));
same($r->resolve('ali/8123/1005'),'app-links:ali/8123/1005');
same($r->resolve('ali/a%20b'),'app-links:ali/a%20b');
same($r->targets('ali/a%20b')[0]['uri'],'https://www.aliexpress.com/p/order/detail.html?orderId=a%20b');
same(count($r->targets('ali/8123/1005')),2);
same($r->simplify('app-links:ali/8123'),'ali/8123');
same($r->simplify('https://www.aliexpress.com/p/order/detail.html?orderId=8123'),'ali/8123');
same($r->appLink('https://www.aliexpress.com/p/order/detail.html?orderId=8123'),'app-links:ali/8123');
same($r->appLink('https://www.aliexpress.com/item/1005.html'),null);
same($r->appLink('https://example.org/x'),null);
same($r->appLink('spotify:track:abc'),'spotify:track:abc');
same($r->targets('spotify/track/abc'),[['label'=>'Open in app','uri'=>'spotify:track:abc']]);
same($r->validateUri('https://www.aliexpress.com/item/1005.html'),'https://www.aliexpress.com/item/1005.html'); // raw gateway still allowed
foreach (['_/app-links:ali/8123','_/app-links%3Aali%2F8123','ali/8123/','ali/'] as $route) rejects(fn()=>$r->resolve($route));
rejects(fn()=>$r->validateUri('app-links:spotify/track/abc'));
```

- [ ] **Step 2: Run** `php tests/templates.php`. Expected: FAIL (`targets()` / `appLink()` undefined).

- [ ] **Step 3: Implement the interfaces above in `open-links/Router.php`.**

- [ ] **Step 4: Run** `python3 scripts/check.py`. Expected: all pass.

### Task 3: Plugin integration: target detection, page, short redirect, API

**Files:**
- Modify: `open-links/Native.php` (`hmm_open_target`), `open-links/plugin.php` (`hmm_open_short_redirect`, `hmm_open_render`), `open-links/page.php`, `open-links/Api.php`
- Test: `tests/check_http.py`, `tests/api.php`

**Interfaces:**
- Consumes: `Router::appLink`, `Router::targets`, `Router::simplify`, `Router::MARKER` from Task 2.
- Produces:
  - `hmm_open_target(string $url): ?string`: when the URL has a scheme and is not a URL on this YOURLS site, it returns `hmm_open_router()->appLink($url)`. The local-site branch is unchanged.
  - `hmm_open_render()`: once the route is resolved, it sets `$targets = hmm_open_router()->targets($route)`. With exactly one target, `$target = $targets[0]['uri']` and the page is unchanged. With two or more, `$target = ''` and `page.php` renders the list.
  - `hmm_open_short_redirect`: renders `hmm_open_router()->simplify($uri)` instead of `'_/'.rawurlencode($uri)`. A raw-fallback URI simplifies to the same `_/…` route as before.
  - `open-resolve` keeps returning `uri` (the first target) and adds `targets`. `open-apps` adds `targets` per app as `[{label, uri_template}]`, and `uri_template` stays the first target's.

- [ ] **Step 1: Write failing HTTP checks** in `tests/check_http.py`, after the 0.9.0 AliExpress block:
  - Save a multi-target app through `operation=app-save` using `app[targets][0][label]` and `app[targets][0][uri]`, and the same for index 1. Task 4 builds this form handling, so for now seed it with `hmm_open_save_templates` through a `/__test/seed-multi` endpoint added to `tests/server.php`. Seed: key `ali2`, path `{orderId}[/{productId}]`, targets `Order <b>x</b>` → `https://www.aliexpress.com/p/order/detail.html?orderId={orderId}` and `Product` → `https://www.aliexpress.com/item/{productId}.html`.
  - `request('ali2/8123/1005')`: status 200, body contains both target hrefs and `Order &lt;b&gt;x&lt;/b&gt;`, and does **not** contain `location.replace`.
  - `request('ali2/8123')`: 200, contains `id="launch"` and the order href (single visible target, so it auto-opens).
  - `request('ali2/8%228/1')`: 200, the body never contains a raw `"` inside an attribute from the value (it is escaped as `%22`).
  - `request('ali2/8123/')`, `request('_/app-links:ali2/8123')` and `request('_/app-links%3Aali2%2F8123')`: 404.
  - `api('shorturl', url='https://www.aliexpress.com/p/order/detail.html?orderId=777', keyword='ord')`: `appurl == BASE+'ali2/777'`, and `request('ali2/777')` raises `state()['rows']['ord']['clicks']` to 1.
  - `api('shorturl', url='https://www.aliexpress.com/item/55.html', keyword='prod')`: stored URL unchanged and no `appurl`. Note that the 0.9.0 single-target `aliexpress` app was removed earlier in the script, so no app covers this URL.
  - `api('open-resolve', url=BASE+'ali2/1/2')`: `uri` is the order URL and `len(targets) == 2`.
- [ ] **Step 2: Run** `python3 scripts/check.py`. Expected: FAIL on the new checks.
- [ ] **Step 3: Implement the interfaces above.** In `page.php`, when `count($targets) > 1`:
  - Show `<h2>` with the app label, then the values line (`name value · name value`, escaped). The values come from `$c['values']`, exposed via a `Router::values(string $route): array` that returns `[]` for non-multi apps.
  - Then one `<a class="button">` per target with its label, and its URI in a `<code>` underneath.
  - Leave out `id="launch"`, so the existing script does not redirect.
- [ ] **Step 4: Run** `python3 scripts/check.py`. Expected: all pass.

### Task 4: Saving and admin for targets; owner re-key

**Files:**
- Modify: `open-links/Apps.php`, `open-links/Admin.php`
- Test: `tests/templates.php`, `tests/check_http.py`

**Interfaces:**
- Consumes: `Templates::normalize`, `Templates::store` from Task 1; `hmm_open_target`, `hmm_open_identity` from Task 3.
- Produces:
  - Rows used by `hmm_open_save_templates()`, `hmm_open_app_row()` and `hmm_open_app_rows()` gain `'targets' => list<array{label:string,uri:string,remove?:string}>`. A row with a `uri` but no `targets` is still accepted (legacy and test callers). Target rows that are completely empty or marked `remove` are dropped. `hmm_open_save_templates` stores each definition through `Templates::store()`.
  - `hmm_open_rekey_owners(): void`: called at the end of every successful `hmm_open_save_templates()`. For each `hmm_open_owners` entry, it takes the keyword's stored URL and runs `hmm_open_target` and `hmm_open_identity` under the new config, then stores the entry under the new id. Entries whose keyword is missing or no longer resolves are **kept unchanged**. That keeps the "previously assigned, needs explicit choice" behaviour that `Auto.php` relies on, and is a deliberate refinement of the spec's "drop".
  - `hmm_open_app_form()` renders:
    - a "Targets" fieldset with one row per target: `app[targets][i][label]`, `app[targets][i][uri]`, plus `app[targets][i][remove]` for existing rows;
    - one extra empty row;
    - updated help-box text with the AliExpress example from the spec.
  - The overview table's "Opens" column lists `label: template` per target.

- [ ] **Step 1: Write failing tests.**
  - In `tests/templates.php`:
    - Saving a single-target app stores `uri`: `same(isset($state['options']['hmm_open_templates']['example']['uri']), true)`.
    - Owner re-key: seed a row `ownr` → `https://links.example/example/Team/Note` and set `hmm_open_owners[hmm_open_identity('example://open?space=Team&item=Note')] = 'ownr'`. Then save `example` with a second target, `['label'=>'Space only','uri'=>'example://space?id={workspace}']`, and the first target labelled `Open`. Assert `hmm_open_owner(hmm_open_target('https://links.example/example/Team/Note')) === 'ownr'`.
    - A missing-keyword owner entry stays in `hmm_open_owners` after the save.
  - In `tests/check_http.py`:
    - Replace the Task 3 seed endpoint with a real `app-save` POST using the `app[targets][…]` fields, and remove `/__test/seed-multi`.
    - Removing a target via `app[targets][1][remove]=1` leaves one target, and the stored definition has `uri`.
    - An error such as a duplicate target label shows `Not saved:` and keeps both submitted target values in the form.
- [ ] **Step 2: Run** `python3 scripts/check.py`. Expected: FAIL.
- [ ] **Step 3: Implement the interfaces above.**
- [ ] **Step 4: Run** `python3 scripts/check.py`. Expected: all pass.
- [ ] **Step 5: Visual check.** Start the local YOURLS 1.10.6 in Docker (as in the 0.9.0 work), add the AliExpress multi-target app through the admin, and screenshot:
  - the overview;
  - the edit form;
  - `/ali/8123/1005` on a 390px-wide viewport (phone, because this gets scanned).

  Fix layout issues, then shut the containers down.

### Task 5: Docs and version

**Files:**
- Modify: `README.md`, `open-links/plugin.php`

- [ ] **Step 1:** Bump to `Version: 0.10.0` in `plugin.php`, and update the README's version line and tag example.
- [ ] **Step 2:** Add a README section "Multiple targets", with:
  - the AliExpress barcode example (path and the two targets);
  - visibility rules (a target is shown only when all its values exist; one visible target auto-opens);
  - native-creation rule (partial https matches stay ordinary short links);
  - API additions (`targets`);
  - rollback note (0.9.0 cannot read multi-target apps).
- [ ] **Step 3: Run** `python3 scripts/check.py && python3 scripts/package.py`. Expected: all pass, and `dist/yourls-app-links-0.10.0.zip` is created.
