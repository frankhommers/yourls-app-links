<?php
declare(strict_types=1);

namespace HmmOpen;

use InvalidArgumentException;
require_once __DIR__ . "/Templates.php";

final class Router
{
    private array $apps;
    public function __construct(?array $apps = null)
    {
        $this->apps = $apps ?? self::defaults();
    }

    public static function defaults(): array
    {
        return Templates::compile(Templates::presets());
    }

    /** Internal identity for multi-target links: app-links:<key>/<canonical path>. Never public. */
    public const MARKER = 'app-links:';

    public function isMulti(string $key): bool
    {
        return !empty($this->apps[$key]['multi']);
    }

    private function schemes(): array
    {
        $schemes = [];
        foreach ($this->apps as $app) foreach ($app['schemes'] ?? [$app['scheme'] ?? ''] as $s) $schemes[$s] = true;
        return array_keys($schemes);
    }

    private static function isMarker(string $uri): bool
    {
        return stripos($uri, self::MARKER) === 0;
    }

    public function validateUri(string $uri): string
    {
        if (strlen($uri) > 16384 || preg_match('/[\x00-\x20\x7f]/', $uri) || !preg_match('/^([a-z][a-z0-9+.-]*):/i', $uri, $m)) {
            throw new InvalidArgumentException('Invalid app link. Encode spaces as %20.');
        }
        if (self::isMarker($uri)) {
            $route = substr($uri, strlen(self::MARKER));
            if (strpos($route, '_/') === 0 || $this->resolve($route) !== $uri) throw new InvalidArgumentException('Invalid app link.');
            return $uri;
        }
        $scheme = strtolower($m[1]);
        if ($scheme === 'https') {
            // Never an open redirect: only exact matches of a fixed-host template.
            if (!$this->matchesWebApp($uri)) throw new InvalidArgumentException('This web address does not match a registered app template.');
            return $uri;
        }
        if (in_array($scheme, ['javascript', 'data', 'vbscript', 'file', 'http', 'about', 'chrome'], true) || !in_array($scheme, $this->schemes(), true)) {
            throw new InvalidArgumentException('This app scheme is not enabled.');
        }
        return $uri;
    }

    /** True only for an https URL that exactly matches a registered fixed-host target (also partially). */
    public function matchesWebApp(string $uri): bool
    {
        foreach ($this->apps as $app) {
            if (isset($app['web_match'])) {
                if (($app['web_match'])($uri)) return true;
                continue;
            }
            // Apps registered through the hmm_open_apps hook.
            if (($app['scheme'] ?? '') !== 'https' || empty($app['origin']) || strpos($uri, $app['origin'] . '/') !== 0) continue;
            try {
                if (($app['encode'])($uri, []) !== null) return true;
            } catch (InvalidArgumentException $e) {
                // Try the next template.
            }
        }
        return false;
    }

    public function resolve(string $route): string
    {
        if (strpos($route, '_/') === 0) {
            $uri = substr($route, 2);
            // Accept both a pasted URI and the API's fully encoded, lossless form.
            $uri = preg_match('/^[a-z][a-z0-9+.-]*:/i', $uri) ? $uri : rawurldecode($uri);
            // The raw gateway opens one destination only, never a multi-target page.
            if (self::isMarker($uri)) throw new InvalidArgumentException('Invalid app link.');
            return $this->validateUri($uri);
        }
        if (strpbrk($route, '?#') !== false) throw new InvalidArgumentException('Create links with additional options through the YOURLS URL field or authenticated API.');
        $parts = explode('/', $route, 2);
        if (!isset($this->apps[$parts[0]], $parts[1])) throw new InvalidArgumentException('Unknown app pattern.');
        $app = $this->apps[$parts[0]];
        if ($this->isMulti($parts[0])) {
            $values = ($app['values'])($parts[1]);
            if (!($app['render'])($values)) throw new InvalidArgumentException('No target is available for this link.');
            return self::MARKER . $parts[0] . '/' . ($app['canonical'])($values);
        }
        $uri = ($app['decode'])($parts[1], []);
        return $this->validateUri($uri);
    }

    /** Visible targets for a route; single destinations become one "Open in app" target. */
    public function targets(string $route): array
    {
        $uri = $this->resolve($route);
        if (!self::isMarker($uri)) return [['label' => 'Open in app', 'uri' => $uri]];
        [$key, $path] = explode('/', substr($uri, strlen(self::MARKER)), 2);
        return ($this->apps[$key]['render'])(($this->apps[$key]['values'])($path));
    }

    /** Path values of a multi-target route, for display; [] otherwise. */
    public function values(string $route): array
    {
        $uri = $this->resolve($route);
        if (!self::isMarker($uri)) return [];
        [$key, $path] = explode('/', substr($uri, strlen(self::MARKER)), 2);
        return ($this->apps[$key]['values'])($path);
    }

    /** The URI native creation and identity use: a marker for multi-target apps, the URI itself, or null. */
    public function appLink(string $uri): ?string
    {
        if (!preg_match('/^([a-z][a-z0-9+.-]*):/i', $uri, $m) || self::isMarker($uri)) return null;
        $scheme = strtolower($m[1]);
        if ($scheme !== 'https' && (in_array($scheme, ['javascript', 'data', 'vbscript', 'file', 'http', 'about', 'chrome'], true) || !in_array($scheme, $this->schemes(), true))) return null;
        foreach ($this->apps as $name => $app) {
            try {
                $path = ($app['encode'])($uri, []);
                if ($path === null) continue;
                if ($this->isMulti($name)) return $this->resolve($name . '/' . $path);
                return $this->validateUri($uri);
            } catch (InvalidArgumentException $e) {
                // Try the next app.
            }
        }
        // Partial https matches stay ordinary short links; other enabled schemes use the raw fallback.
        return $scheme === 'https' ? null : $this->validateUri($uri);
    }

    public function simplify(string $uri): string
    {
        $this->validateUri($uri);
        if (self::isMarker($uri)) return substr($uri, strlen(self::MARKER));
        foreach ($this->apps as $name => $app) {
            try {
                $path = ($app['encode'])($uri, []);
                if ($path !== null) {
                    $route = $name . '/' . $path;
                    $this->resolve($route);
                    return $route;
                }
            } catch (InvalidArgumentException $e) {
                // Unrepresentable paths (including dot segments) use the lossless fallback.
            }
        }
        return '_/' . rawurlencode($uri);
    }

}
