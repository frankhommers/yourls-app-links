<?php
if (!defined('YOURLS_ABSPATH')) exit;

function hmm_open_admin_url(array $query = []): string {
    return yourls_admin_url('plugins.php?' . http_build_query(['page' => 'open-links'] + $query));
}

function hmm_open_admin() {
    $notice = null;
    $view = ['name' => 'overview'];
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        yourls_verify_nonce('hmm-open-settings');
        $operation = hmm_open_input($_POST, 'operation');
        try {
            if ($operation === 'routes') {
                $current = hmm_open_routes();
                $config = hmm_open_validate_routes([
                    'gateways' => array_values(array_filter(array_map('trim', explode(',', hmm_open_input($_POST, 'gateways'))), static fn($s) => $s !== '')),
                    'primary' => trim(hmm_open_input($_POST, 'primary')),
                    'direct' => $current['direct'],
                    'prefer_direct' => hmm_open_input($_POST, 'prefer_direct') === '1',
                ]);
                foreach (array_merge($config['gateways'], array_values($config['direct'])) as $root) {
                    if (hmm_open_route_taken($root)) throw new InvalidArgumentException('The route ' . $root . ' is already used by a short link or page.');
                }
                yourls_update_option('hmm_open_routes', $config);
                $notice = ['success', 'Routes saved.'];
            } elseif ($operation === 'app-save') {
                $input = is_array($_POST['app'] ?? null) ? $_POST['app'] : [];
                $original = hmm_open_input($_POST, 'original');
                try {
                    $key = hmm_open_save_app($input, $original);
                    $notice = ['success', 'App “' . $key . '” saved.'];
                } catch (\InvalidArgumentException | \JsonException $e) {
                    // Keep the user's input on screen with the reason it was not saved.
                    $view = ['name' => 'edit', 'original' => $original, 'values' => hmm_open_app_row($input)];
                    throw $e;
                }
            } elseif ($operation === 'app-delete') {
                $key = hmm_open_input($_POST, 'original');
                hmm_open_delete_app($key);
                $notice = ['success', 'App “' . $key . '” removed.'];
            } elseif ($operation === 'auto') {
                yourls_update_option('hmm_open_auto_create', hmm_open_input($_POST, 'auto_create') === '1');
                $notice = ['success', 'Automatic creation settings saved.'];
            } elseif ($operation === 'opening') {
                $delay = trim(hmm_open_input($_POST, 'delay'));
                if (!preg_match('/^[0-9]{1,2}$/D', $delay) || (int)$delay > 30) throw new InvalidArgumentException('Enter a whole number of seconds from 0 to 30.');
                yourls_update_option('hmm_open_redirect_delay', (int)$delay);
                $notice = ['success', 'Opening settings saved.'];
            } elseif ($operation === 'owners') {
                hmm_open_save_owners(is_array($_POST['owners'] ?? null) ? $_POST['owners'] : []);
                $notice = ['success', 'Linked short URLs saved.'];
            }
        } catch (\InvalidArgumentException | \JsonException $e) {
            $notice = ['error', 'Not saved: ' . $e->getMessage()];
        }
    } elseif (isset($_GET['app']) && is_string($_GET['app'])) {
        $rows = hmm_open_app_rows();
        if ($_GET['app'] === '') $view = ['name' => 'edit', 'original' => '', 'values' => null];
        elseif (isset($rows[$_GET['app']])) $view = ['name' => 'edit', 'original' => $_GET['app'], 'values' => $rows[$_GET['app']]];
        else $notice = ['error', 'This app no longer exists.'];
    }

    hmm_open_admin_styles();
    echo '<div class="hmm-admin">';
    echo '<header class="hmm-head"><h2>App Links</h2><p>Paste an app URI into the normal YOURLS URL field or use the authenticated <code>shorturl</code> API. YOURLS stores the readable app URL as the destination.</p></header>';
    if ($notice) echo '<div class="hmm-notice hmm-' . $notice[0] . '" role="' . ($notice[0] === 'error' ? 'alert' : 'status') . '">' . hmm_open_escape($notice[1]) . '</div>';
    foreach (hmm_open_roots() as $root) {
        if (hmm_open_route_taken($root)) {
            echo '<div class="hmm-notice hmm-warning" role="alert">A short link or page already uses <code>' . hmm_open_escape($root) . '</code>. Move it before using this route.</div>';
        }
    }
    if ($view['name'] === 'edit') {
        hmm_open_app_form($view['values'], $view['original']);
    } else {
        hmm_open_apps_table();
        hmm_open_routes_form();
        hmm_open_opening_form();
        hmm_open_auto_form();
        hmm_open_owner_form();
        echo '<section class="hmm-card"><h3>API</h3><p class="hmm-muted">At <code>yourls-api.php</code> with standard YOURLS authentication: <code>open-convert</code> (<code>uri</code>), <code>open-resolve</code> (<code>url</code>) and <code>open-apps</code>. These use the saved templates and do not create short links or count visits.</p></section>';
    }
    echo '</div>';
}

function hmm_open_admin_styles(): void {
    echo <<<'CSS'
<style>
.hmm-admin{--hmm-fg:#1f2937;--hmm-muted:#6b7280;--hmm-line:#e5e7eb;--hmm-bg:#f9fafb;--hmm-accent:#2563eb;--hmm-accent-dark:#1d4ed8;--hmm-danger:#dc2626;
  font:14px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;color:var(--hmm-fg);max-width:960px;margin:0 auto 32px}
.hmm-admin *{box-sizing:border-box}
.hmm-admin h2{font-size:24px;font-weight:650;margin:8px 0 4px;color:var(--hmm-fg)}
.hmm-admin h3{font-size:16px;font-weight:600;margin:0 0 12px;color:var(--hmm-fg)}
.hmm-admin p{margin:0 0 12px}
.hmm-admin code{font:12.5px/1.4 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;background:#f3f4f6;border-radius:4px;padding:1px 5px;overflow-wrap:anywhere}
.hmm-admin a{color:var(--hmm-accent)}
.hmm-head{margin-bottom:16px}.hmm-head p,.hmm-muted{color:var(--hmm-muted)}
.hmm-card{background:#fff;border:1px solid var(--hmm-line);border-radius:12px;padding:20px 24px;margin:0 0 16px;box-shadow:0 1px 2px rgba(0,0,0,.04)}
.hmm-card-head{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:12px}.hmm-card-head h3{margin:0}
.hmm-notice{border-radius:10px;padding:12px 16px;margin:0 0 16px;font-weight:500;border:1px solid}
.hmm-success{background:#ecfdf5;border-color:#a7f3d0;color:#065f46}
.hmm-error{background:#fef2f2;border-color:#fecaca;color:#991b1b}
.hmm-warning{background:#fffbeb;border-color:#fde68a;color:#92400e}
.hmm-table{width:100%;border-collapse:collapse}
.hmm-table th{font-size:12px;font-weight:600;text-transform:uppercase;letter-spacing:.04em;color:var(--hmm-muted);text-align:left;padding:8px 10px;border-bottom:1px solid var(--hmm-line);background:transparent}
.hmm-table td{padding:12px 10px;border-bottom:1px solid var(--hmm-line);vertical-align:top;background:transparent}
.hmm-table tr:last-child td{border-bottom:0}
.hmm-table td.hmm-actions{text-align:right;white-space:nowrap}
.hmm-name{font-weight:600}.hmm-key{color:var(--hmm-muted);font-size:12.5px}
.hmm-field{margin:0 0 16px}
.hmm-field label,.hmm-label{display:block;font-weight:600;margin-bottom:4px}
.hmm-field small{display:block;color:var(--hmm-muted);margin-top:4px}
.hmm-admin input[type=text],.hmm-admin input[type=number],.hmm-admin textarea{width:100%;max-width:100%;font:13px/1.4 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;color:var(--hmm-fg);background:#fff;border:1px solid #d1d5db;border-radius:8px;padding:8px 10px;margin:0}
.hmm-admin input[type=text]:focus,.hmm-admin input[type=number]:focus,.hmm-admin textarea:focus{outline:none;border-color:var(--hmm-accent);box-shadow:0 0 0 3px rgba(37,99,235,.15)}
.hmm-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:0 16px}
.hmm-check{display:flex;gap:8px;align-items:flex-start;margin:0 0 16px;font-weight:400}.hmm-check input{margin-top:3px}
.hmm-btn{display:inline-block;font:600 13px/1 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;border-radius:8px;padding:9px 14px;border:1px solid var(--hmm-accent);background:var(--hmm-accent);color:#fff!important;text-decoration:none;cursor:pointer}
.hmm-btn:hover{background:var(--hmm-accent-dark);border-color:var(--hmm-accent-dark)}
.hmm-btn-secondary{background:#fff;color:var(--hmm-fg)!important;border-color:#d1d5db}.hmm-btn-secondary:hover{background:#f3f4f6;border-color:#d1d5db}
.hmm-btn-danger{background:#fff;color:var(--hmm-danger)!important;border-color:#fecaca}.hmm-btn-danger:hover{background:#fef2f2;border-color:var(--hmm-danger)}
.hmm-btn-small{padding:6px 10px;font-size:12px}
.hmm-buttons{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.hmm-split{display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-top:8px}
.hmm-admin details{margin:0 0 16px}.hmm-admin summary{cursor:pointer;font-weight:600}
.hmm-help{background:var(--hmm-bg);border:1px solid var(--hmm-line);border-radius:10px;padding:12px 16px;margin:0 0 16px;color:var(--hmm-muted)}
.hmm-help ul{margin:4px 0 0 18px;padding:0}.hmm-help li{margin:2px 0}
.hmm-targets{border:0;padding:0;margin:0 0 16px}.hmm-targets legend{padding:0;margin-bottom:4px}
.hmm-target{display:grid;grid-template-columns:minmax(140px,1fr) 3fr auto;gap:0 12px;align-items:end;border-top:1px solid var(--hmm-line);padding-top:12px}
.hmm-target .hmm-field{margin-bottom:12px}.hmm-target .hmm-remove{margin-bottom:20px;white-space:nowrap}
.hmm-target-new{grid-template-columns:minmax(140px,1fr) 3fr}
.hmm-target-label{font-weight:600;font-size:12.5px}
@media (max-width:640px){.hmm-target,.hmm-target-new{grid-template-columns:1fr}}
.hmm-admin select{font:inherit;border:1px solid #d1d5db;border-radius:8px;padding:6px 8px;background:#fff}
</style>
CSS;
}

function hmm_open_apps_table(): void {
    $rows = hmm_open_app_rows();
    $site = rtrim(YOURLS_SITE, '/');
    echo '<section class="hmm-card"><div class="hmm-card-head"><h3>Apps</h3><a class="hmm-btn" href="' . hmm_open_escape(hmm_open_admin_url(['app' => ''])) . '">Add app</a></div>';
    echo '<table class="hmm-table"><thead><tr><th>App</th><th>Readable URL</th><th>Opens</th><th></th></tr></thead><tbody>';
    foreach ($rows as $key => $row) {
        $route = $row['direct'] !== '' ? $row['direct'] : $key;
        echo '<tr><td><div class="hmm-name">' . hmm_open_escape($row['label']) . '</div><div class="hmm-key">' . hmm_open_escape($key) . '</div></td>';
        echo '<td><code>' . hmm_open_escape($site . '/' . $route . '/' . $row['path']) . '</code></td>';
        $opens = [];
        foreach ($row['targets'] as $t) $opens[] = (count($row['targets']) > 1 ? '<span class="hmm-target-label">' . hmm_open_escape($t['label']) . '</span> ' : '') . '<code>' . hmm_open_escape($t['uri']) . '</code>';
        echo '<td>' . implode('<br>', $opens) . '</td>';
        echo '<td class="hmm-actions"><a class="hmm-btn hmm-btn-secondary hmm-btn-small" href="' . hmm_open_escape(hmm_open_admin_url(['app' => $key])) . '">Edit</a></td></tr>';
    }
    echo '</tbody></table></section>';
}

function hmm_open_app_form(?array $values, string $original): void {
    $values = ($values ?? []) + ['key' => '', 'label' => '', 'direct' => '', 'path' => '', 'targets' => [], 'constraints' => ''];
    if (!is_array($values['targets'])) $values['targets'] = [];
    if ($values['constraints'] === '{}') $values['constraints'] = '';
    $isNew = $original === '';
    echo '<p><a href="' . hmm_open_escape(hmm_open_admin_url()) . '">← All apps</a></p>';
    echo '<section class="hmm-card"><h3>' . ($isNew ? 'Add app' : 'Edit ' . hmm_open_escape($values['label'] !== '' ? $values['label'] : $original)) . '</h3>';
    echo '<div class="hmm-help"><strong>Templates</strong><ul>';
    echo '<li><code>{name}</code> is one value; <code>{name...}</code> keeps slashes (only at the end of the path).</li>';
    echo '<li>Optional trailing part: path <code>{vault}[/{file...}]</code> with URI <code>obsidian://open?vault={vault}[&amp;file={file}]</code>. Nested blocks also work: <code>{orderId}[/{productId}[/{skuId}]]</code>.</li>';
    echo '<li>Websites that open in an app, such as AliExpress: an <code>https://</code> template with a fixed host, e.g. <code>https://www.aliexpress.com/item/{id}.html</code>. Only URLs that match exactly become app links; other web links remain normal short links.</li>';
    echo '<li><strong>Several targets</strong> show a page with a button per target. Example for barcodes: path <code>{orderId}[/{productId}]</code> with targets “Order” → <code>https://www.aliexpress.com/p/order/detail.html?orderId={orderId}</code> and “Product” → <code>https://www.aliexpress.com/item/{productId}.html</code>. A target is shown only when all its values are present; with one visible target the link opens directly.</li>';
    echo '<li>Changing a template or route can break existing readable links.</li></ul></div>';
    echo '<form method="post" action="' . hmm_open_escape(hmm_open_admin_url()) . '">';
    yourls_nonce_field('hmm-open-settings');
    echo '<input type="hidden" name="operation" value="app-save"><input type="hidden" name="original" value="' . hmm_open_escape($original) . '">';
    $field = static function (string $name, string $label, string $help = '', string $placeholder = '') use ($values): void {
        echo '<div class="hmm-field"><label for="hmm-' . $name . '">' . $label . '</label><input type="text" id="hmm-' . $name . '" name="app[' . $name . ']" value="' . hmm_open_escape($values[$name]) . '" placeholder="' . hmm_open_escape($placeholder) . '" spellcheck="false" autocomplete="off">';
        if ($help !== '') echo '<small>' . $help . '</small>';
        echo '</div>';
    };
    echo '<div class="hmm-grid">';
    $field('label', 'Display name', '', 'AliExpress');
    $field('key', 'App key', 'Lowercase letters, numbers, <code>_</code> or <code>-</code>.', 'aliexpress');
    $field('direct', 'Direct route', 'Optional. Defaults to the app key. May be nested, e.g. <code>ae/o</code>.', $values['key'] !== '' ? $values['key'] : 'aliexpress');
    echo '</div>';
    $field('path', 'Path template', 'The part after the route in the readable URL.', '{id}');
    echo '<fieldset class="hmm-targets"><legend class="hmm-label">Targets</legend><p class="hmm-muted">What the link opens. With more than one target, each needs a label and the link shows a choice page. A target may use any placeholders from the path template.</p>';
    $rows = array_values($values['targets']);
    $rows[] = ['label' => '', 'uri' => ''];
    foreach ($rows as $i => $t) {
        $t = (is_array($t) ? $t : []) + ['label' => '', 'uri' => ''];
        $isNewRow = $i === count($rows) - 1;
        echo '<div class="hmm-target' . ($isNewRow ? ' hmm-target-new' : '') . '">';
        echo '<div class="hmm-field"><label for="hmm-t' . $i . '-label">' . ($isNewRow ? 'Add target: label' : 'Label') . '</label><input type="text" id="hmm-t' . $i . '-label" name="app[targets][' . $i . '][label]" value="' . hmm_open_escape($t['label']) . '" placeholder="Order" autocomplete="off"></div>';
        echo '<div class="hmm-field"><label for="hmm-t' . $i . '-uri">URI template</label><input type="text" id="hmm-t' . $i . '-uri" name="app[targets][' . $i . '][uri]" value="' . hmm_open_escape($t['uri']) . '" placeholder="https://www.aliexpress.com/p/order/detail.html?orderId={orderId}" spellcheck="false" autocomplete="off"></div>';
        if (!$isNewRow) echo '<label class="hmm-check hmm-remove"><input type="checkbox" name="app[targets][' . $i . '][remove]" value="1"' . (($t['remove'] ?? '') === '1' ? ' checked' : '') . '> Remove</label>';
        echo '</div>';
    }
    echo '</fieldset>';
    echo '<details' . ($values['constraints'] !== '' ? ' open' : '') . '><summary>Value constraints (optional)</summary><div class="hmm-field" style="margin-top:8px"><textarea name="app[constraints]" rows="3" spellcheck="false">' . hmm_open_escape($values['constraints']) . '</textarea>';
    echo '<small>JSON object per placeholder: a list of allowed values, <code>"numeric"</code> (digits only), <code>"alphanumeric"</code> or <code>"file_path"</code>. Example: <code>{"type":["track","album"],"id":"alphanumeric"}</code></small></div></details>';
    echo '<div class="hmm-buttons"><button type="submit" class="hmm-btn">' . ($isNew ? 'Add app' : 'Save app') . '</button><a class="hmm-btn hmm-btn-secondary" href="' . hmm_open_escape(hmm_open_admin_url()) . '">Cancel</a></div></form>';
    if (!$isNew) {
        echo '<form method="post" action="' . hmm_open_escape(hmm_open_admin_url()) . '" class="hmm-split" onsubmit="return confirm(\'Remove this app? Existing readable links for it stop working.\')">';
        yourls_nonce_field('hmm-open-settings');
        echo '<input type="hidden" name="operation" value="app-delete"><input type="hidden" name="original" value="' . hmm_open_escape($original) . '">';
        echo '<span class="hmm-muted">Removing an app breaks its existing readable links.</span><button type="submit" class="hmm-btn hmm-btn-danger">Remove app</button></form>';
    }
    echo '</section>';
}

function hmm_open_routes_form(): void {
    $config = hmm_open_routes();
    echo '<section class="hmm-card"><h3>Gateways</h3><p class="hmm-muted">Gateways accept readable and raw app links, e.g. <code>/_/obsidian/…</code>. Direct app routes (set per app) remove the prefix. Removing or renaming a gateway breaks links that use it.</p>';
    echo '<form method="post" action="' . hmm_open_escape(hmm_open_admin_url()) . '">';
    yourls_nonce_field('hmm-open-settings');
    echo '<input type="hidden" name="operation" value="routes"><div class="hmm-grid">';
    echo '<div class="hmm-field"><label for="hmm-gateways">Gateways</label><input type="text" id="hmm-gateways" name="gateways" required value="' . hmm_open_escape(implode(', ', $config['gateways'])) . '"><small>Comma-separated.</small></div>';
    echo '<div class="hmm-field"><label for="hmm-primary">Preferred gateway</label><input type="text" id="hmm-primary" name="primary" required value="' . hmm_open_escape($config['primary']) . '"><small>Used for raw fallback links.</small></div></div>';
    echo '<label class="hmm-check"><input type="checkbox" name="prefer_direct" value="1"' . ($config['prefer_direct'] ? ' checked' : '') . '> Prefer direct app routes when creating readable links</label>';
    echo '<button type="submit" class="hmm-btn">Save gateways</button></form></section>';
}

function hmm_open_opening_form(): void {
    echo '<section class="hmm-card"><h3>Opening</h3><p class="hmm-muted">With a delay, a link with one destination first shows a page that counts down before the app opens, with a link to stay on the page. Pages with several targets never open by themselves.</p>';
    echo '<form method="post" action="' . hmm_open_escape(hmm_open_admin_url()) . '">';
    yourls_nonce_field('hmm-open-settings');
    echo '<input type="hidden" name="operation" value="opening"><div class="hmm-field"><label for="hmm-delay">Seconds before the app opens</label><input type="number" id="hmm-delay" name="delay" min="0" max="30" step="1" required value="' . hmm_open_redirect_delay() . '"><small>0 opens immediately.</small></div>';
    echo '<button type="submit" class="hmm-btn">Save</button></form></section>';
}

function hmm_open_auto_form(): void {
    echo '<section class="hmm-card"><h3>Unregistered app URLs</h3><p class="hmm-muted">Valid app URLs always open. Without a linked short URL, visits are not counted unless automatic creation is enabled. HEAD requests never create links.</p>';
    echo '<form method="post" action="' . hmm_open_escape(hmm_open_admin_url()) . '">';
    yourls_nonce_field('hmm-open-settings');
    echo '<input type="hidden" name="operation" value="auto"><label class="hmm-check"><input type="checkbox" name="auto_create" value="1"' . (hmm_open_auto_enabled() ? ' checked' : '') . '> Automatically create a short link when a public GET visits an unregistered app URL</label>';
    echo '<button type="submit" class="hmm-btn">Save</button></form></section>';
}

function hmm_open_owner_form(): void {
    $groups = [];
    foreach (hmm_open_saved_rows() as $row) {
        $row = (array)$row;
        try {
            $uri = hmm_open_target($row['url']); if ($uri === null) continue;
            $id = hmm_open_identity($uri); $groups[$id]['uri'] = $uri; $groups[$id]['keywords'][] = (string)$row['keyword'];
        } catch (InvalidArgumentException $e) { continue; }
    }
    if (!$groups) return;
    echo '<section class="hmm-card"><h3>Linked short URLs</h3><p class="hmm-muted">Each readable URL counts visits against one existing keyword. Duplicates keep their own counters. If the linked short URL is deleted or changed, select another one.</p>';
    echo '<form method="post" action="' . hmm_open_escape(hmm_open_admin_url()) . '">';
    yourls_nonce_field('hmm-open-settings');
    echo '<input type="hidden" name="operation" value="owners"><table class="hmm-table"><thead><tr><th>Readable URL</th><th>Short URL</th></tr></thead><tbody>';
    foreach ($groups as $id => $group) {
        $owner = hmm_open_owner($group['uri']);
        echo '<tr><td><code>' . hmm_open_escape(hmm_open_link($group['uri'])) . '</code></td><td><select name="owners[' . $id . ']" aria-label="Linked short URL"><option value="">Select…</option>';
        foreach ($group['keywords'] as $key) echo '<option value="' . hmm_open_escape($key) . '"' . ($owner === $key ? ' selected' : '') . '>' . hmm_open_escape($key) . '</option>';
        echo '</select></td></tr>';
    }
    echo '</tbody></table><p></p><button type="submit" class="hmm-btn">Save linked short URLs</button></form></section>';
}
