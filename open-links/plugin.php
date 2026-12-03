<?php
/*
Plugin Name: App Links for YOURLS
Description: Readable app links with configurable routes, native YOURLS statistics and API support.
Version: 0.13.1
Author: App Links contributors
*/
if (!defined('YOURLS_ABSPATH')) exit;
require_once __DIR__ . '/Router.php';
require_once __DIR__ . '/Stats.php';
require_once __DIR__ . '/Routes.php';
require_once __DIR__ . '/Apps.php';
require_once __DIR__ . '/Api.php';
require_once __DIR__ . '/Native.php';
require_once __DIR__ . '/Auto.php';
require_once __DIR__ . '/Admin.php';
yourls_add_filter('shunt_check_IP_flood','hmm_open_auto_flood');

yourls_add_action('pre_load_template', 'hmm_open_route');
yourls_add_action('plugins_loaded', 'hmm_open_register');
yourls_add_filter('keyword_is_reserved', 'hmm_open_reserved');
yourls_add_action('redirect_shorturl', 'hmm_open_short_redirect');
yourls_add_filter('api_actions', 'hmm_open_api_actions');
yourls_add_filter('shunt_add_new_link', 'hmm_open_native_add');
yourls_add_filter('shunt_edit_link', 'hmm_open_native_edit');
yourls_add_filter('edit_link', 'hmm_open_after_edit');

function hmm_open_reserved($reserved, $keyword) {
    if ($reserved) return true;
    foreach (hmm_open_roots() as $root) {
        // Also reserve the first segment of a nested route (ae for ae/o).
        if ($keyword === $root || $keyword === explode('/', $root)[0] || strpos($keyword, $root . '/') === 0) return true;
    }
    return false;
}

function hmm_open_register() {
    yourls_register_plugin_page('open-links', 'App Links', 'hmm_open_admin');
}

function hmm_open_router(): \HmmOpen\Router {
    return new \HmmOpen\Router(hmm_open_apps());
}

function hmm_open_escape($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function hmm_open_base(): string {
    return rtrim(YOURLS_SITE, '/') . '/' . hmm_open_routes()['primary'] . '/';
}

function hmm_open_link(string $uri): string {
    return hmm_open_route_link(hmm_open_router()->simplify($uri));
}

/** Public readable URL for a route (app/path or _/raw). */
function hmm_open_route_link(string $route): string {
    $config = hmm_open_routes();
    if ($config['prefer_direct'] && strpos($route, '_/') !== 0) {
        [$app, $tail] = explode('/', $route, 2);
        if (isset($config['direct'][$app])) {
            return rtrim(YOURLS_SITE, '/') . '/' . $config['direct'][$app] . '/' . $tail;
        }
    }
    // The generic marker is internal only; public URLs never repeat it.
    if (strpos($route, '_/') === 0) $route = substr($route, 2);
    return hmm_open_base() . $route;
}

function hmm_open_match(string $request): ?array {
    $base = rtrim((string)parse_url(YOURLS_SITE, PHP_URL_PATH), '/');
    $path = explode('?', $request, 2)[0];
    $config = hmm_open_routes();
    foreach (hmm_open_roots() as $root) {
        $prefix = $base . '/' . $root;
        if ($path !== $prefix && strpos($path, $prefix . '/') !== 0) continue;
        if (hmm_open_route_taken($root)) return null;
        $route = $path === $prefix ? '' : substr($request, strlen($prefix) + 1);
        $app = array_search($root, $config['direct'], true);
        if ($app !== false) return ['root' => $root, 'route' => $app . '/' . $route];
        // Removed public double-prefix syntax. The router's _/ remains internal.
        if (strpos($route, '_/') === 0) return ['root' => $root, 'route' => '!removed-double-prefix'];
        // Both /_/obsidian://... and /_/obsidian%3A%2F%2F... are generic.
        if (preg_match('/^[a-z][a-z0-9+.-]*(?::|%3a)/i', $route)) $route = '_/' . $route;
        return ['root' => $root, 'route' => $route];
    }
    return null;
}

function hmm_open_short_redirect($args) {
    [$url, $keyword] = $args;
    try {
        $uri=hmm_open_target($url);
        if ($uri===null) return;
        // Multi-target links render their readable route; single URIs keep the lossless raw form.
        $route=stripos($uri,\HmmOpen\Router::MARKER)===0 ? hmm_open_router()->simplify($uri) : '_/'.rawurlencode($uri);
        hmm_open_render($route, (string)$keyword);
    } catch (InvalidArgumentException $e) {
        $scheme=strtolower((string)parse_url($url,PHP_URL_SCHEME));
        if (!in_array($scheme,['http','https'],true) && in_array($scheme,array_column(hmm_open_apps(),'scheme'),true)) hmm_open_render('!invalid');
        // Never pass a malformed local app URL on to a second redirect/count.
        if (strpos($url,rtrim(YOURLS_SITE,'/').'/')===0 && hmm_open_match(substr($url,strlen(rtrim(YOURLS_SITE,'/'))))!==null) hmm_open_render('!invalid');
    }
}

function hmm_open_input(array $source, string $key): string {
    return isset($source[$key]) && is_string($source[$key]) ? $source[$key] : '';
}

function hmm_open_route() {
    // YOURLS sanitizes its request and removes queries. Read the original URI instead.
    $match = hmm_open_match($_SERVER['REQUEST_URI'] ?? '');
    if ($match === null) return;
    hmm_open_render($match['route']);
}

/**
 * True for a signed-in YOURLS user, based on the auth cookie only.
 * Public pages never accept login parameters, signatures or logout requests.
 */
function hmm_open_viewer_is_user(): bool {
    foreach (['username', 'password', 'signature', 'timestamp', 'action'] as $param) {
        if (isset($_REQUEST[$param])) return false;
    }
    if (function_exists('yourls_cookie_name') && !isset($_COOKIE[yourls_cookie_name()])) return false;
    return yourls_is_valid_user() === true;
}

function hmm_open_render(string $route, ?string $sourceKeyword = null) {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    // The only POST: a signed-in user creates the short link for this readable URL.
    $create = $method === 'POST' && $sourceKeyword === null && hmm_open_input($_POST, 'hmm_open') === 'create';
    if (!in_array($method, ['GET', 'HEAD'], true) && !$create) {
        header('Allow: GET, HEAD'); http_response_code(405); exit;
    }
    if ($create) {
        if (!hmm_open_viewer_is_user()) { http_response_code(403); exit; }
        yourls_verify_nonce('hmm-open-create');
    }
    $nonce = base64_encode(random_bytes(18));
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
    header('X-Robots-Tag: noindex, nofollow');
    header("Content-Security-Policy: default-src 'none'; script-src 'nonce-$nonce'; style-src 'self' 'nonce-$nonce'; img-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
    $target = $error = $shortUrl = $appLabel = $notice = '';
    $canCreate = false;
    $existing = [];
    $targets = $values = [];
    try {
        if ($route==='') throw new InvalidArgumentException('This app link is not registered.');
        $router=hmm_open_router();
        $identity=$router->resolve($route);
        $targets=$router->targets($route);
        if (count($targets)===1) $target=$targets[0]['uri'];
        else {
            $values=$router->values($route);
            $appLabel=(string)(hmm_open_apps()[explode('/',substr($identity,strlen(\HmmOpen\Router::MARKER)),2)[0]]['label']??'');
        }
        $keyword=$sourceKeyword;
        try {
            $keyword=$keyword ?? hmm_open_owner($identity);
            if ($keyword===null && $create) {
                $existing=array_keys(hmm_open_candidates($identity));
                if (count($existing)===1) {
                    // The signed-in user explicitly links the only existing short link.
                    hmm_open_save_owners([hmm_open_identity($identity)=>(string)$existing[0]]);
                } elseif (!$existing) {
                    $result=yourls_add_new_link(hmm_open_route_link($route),'','App Links');
                    if (($result['status']??'')!=='success') $notice=(string)($result['message']??'The short link could not be created.');
                }
                $keyword=hmm_open_owner($identity);
                if ($keyword!==null) { header('Location: '.hmm_open_route_link($route), true, 303); exit; }
            }
            if ($keyword===null && $method==='GET') $keyword=hmm_open_auto_create($identity,$route);
        } catch (Exception $e) { yourls_do_action('hmm_open_stats_error',$e); }
        if ($keyword!==null) {
            $shortUrl=yourls_link($keyword);
            if ($method==='GET') hmm_open_count($keyword);
        } elseif ($method!=='HEAD' && hmm_open_viewer_is_user()) {
            $canCreate=true;
            $existing=array_map('strval',array_keys(hmm_open_candidates($identity)));
        }
    } catch (InvalidArgumentException $e) {
        http_response_code(404); $target=''; $targets=[]; $canCreate=false; $existing=[]; $error='This app link is unavailable. Create and manage links in the YOURLS administration.';
    } catch (Exception $e) {
        http_response_code(503); $target=''; $targets=[]; $canCreate=false; $existing=[]; $error='This app link is temporarily unavailable.';
        yourls_do_action('hmm_open_stats_error',$e);
    }
    if ($method==='HEAD') exit;
    // Signed-in users who can still create a link only get automatic opening with a countdown.
    $delay=$target ? hmm_open_redirect_delay() : 0;
    $autoOpen=!$canCreate || $delay>0;
    require __DIR__ . '/page.php';
    exit;
}
