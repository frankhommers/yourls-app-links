<?php
if (!defined('YOURLS_ABSPATH')) exit;

function hmm_open_apps(): array {
    return yourls_apply_filter('hmm_open_apps', \HmmOpen\Templates::compile(hmm_open_app_templates()));
}

function hmm_open_routes(): array {
    $config = yourls_get_option('hmm_open_routes', [
        'gateways' => ['open', '_'], 'primary' => '_',
        'direct' => [], 'prefer_direct' => true,
    ]);
    foreach (hmm_open_apps() as $key=>$app) {
        if (empty($config['direct'][$key])) $config['direct'][$key]=$key;
    }
    return $config;
}

function hmm_open_validate_routes(array $config, ?array $apps = null): array {
    $gateways = $config['gateways'] ?? [];
    $direct = $config['direct'] ?? [];
    if (!is_array($gateways) || !$gateways || !is_array($direct)) {
        throw new InvalidArgumentException('Configure at least one gateway.');
    }
    $seen = [];
    $system = ['admin', 'user', 'includes', 'css', 'js', 'images'];
    foreach (array_values($gateways) as $slug) {
        if (!is_string($slug) || !preg_match('/^[a-z0-9_-]{1,40}$/D', $slug) || in_array($slug, $system, true)) {
            throw new InvalidArgumentException('Use one path segment containing lowercase letters, numbers, _ or - for a gateway. System directories are not allowed.');
        }
    }
    foreach (array_merge(array_values($gateways), array_values($direct)) as $slug) {
        // Direct routes may be nested (e.g. ae/o); the longest matching route wins.
        if (!is_string($slug) || !preg_match('#^[a-z0-9_-]{1,40}(?:/[a-z0-9_-]{1,40}){0,2}$#D', $slug) || in_array(explode('/', $slug)[0], $system, true)) {
            throw new InvalidArgumentException('Use up to three path segments (e.g. ae/o) containing lowercase letters, numbers, _ or -. System directories are not allowed.');
        }
        if (isset($seen[$slug])) throw new InvalidArgumentException('Each route must have a unique name.');
        $seen[$slug] = true;
    }
    if (!in_array($config['primary'] ?? null, $gateways, true)) {
        throw new InvalidArgumentException('The preferred gateway must be included in the gateway list.');
    }
    $apps = $apps ?? hmm_open_apps();
    foreach ($direct as $app => $slug) {
        if (!isset($apps[$app])) throw new InvalidArgumentException('Unknown app for a direct route.');
    }
    return ['gateways' => array_values($gateways), 'primary' => $config['primary'], 'direct' => $direct, 'prefer_direct' => !empty($config['prefer_direct'])];
}

/** All routes, longest first so a nested route (ae/o) is matched before its parent (ae). */
function hmm_open_roots(): array {
    $config = hmm_open_routes();
    $roots = array_merge($config['gateways'], array_values($config['direct']));
    usort($roots, static fn($a, $b) => substr_count($b, '/') <=> substr_count($a, '/'));
    return $roots;
}

/** True when a short link or page uses the route or one of its parent segments. */
function hmm_open_route_taken(string $root): bool {
    $prefix = '';
    foreach (explode('/', $root) as $segment) {
        $prefix = $prefix === '' ? $segment : $prefix . '/' . $segment;
        if (yourls_keyword_is_taken($prefix) || yourls_is_page($prefix)) return true;
    }
    return false;
}
