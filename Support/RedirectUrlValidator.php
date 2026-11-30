<?php

namespace Modules\Payment\Support;

class RedirectUrlValidator
{
    /**
     * Determine whether a candidate redirect URL is a safe local relative path
     * or an http(s) URL pointing to the application host or an explicitly allowlisted host.
     */
    public static function isSafe(mixed $candidate): bool
    {
        if (! is_string($candidate)) {
            return false;
        }

        $candidate = trim($candidate);
        if ($candidate === '' || preg_match('/[\x00-\x1F\x7F\\\\]/', $candidate)) {
            return false;
        }

        // Allow safe same-origin relative paths (reject protocol-relative "//evil.com")
        if (str_starts_with($candidate, '/')) {
            return ! str_starts_with($candidate, '//');
        }

        if (! filter_var($candidate, FILTER_VALIDATE_URL)) {
            return false;
        }

        $parsed = parse_url($candidate);
        if (! is_array($parsed)) {
            return false;
        }

        // Reject userinfo (e.g. https://trusted.com@evil.com) to prevent parser differentials
        if (isset($parsed['user']) || isset($parsed['pass'])) {
            return false;
        }

        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true)) {
            return false;
        }

        $targetHost = strtolower((string) ($parsed['host'] ?? ''));
        if ($targetHost === '') {
            return false;
        }

        return in_array($targetHost, self::allowedHosts(), true);
    }

    /**
     * Resolve a safe redirect URL or fall back to a local path (defaults to application root).
     */
    public static function resolve(mixed $candidate, ?string $fallback = null): string
    {
        $default = $fallback ?? url('/');

        if (! self::isSafe($candidate)) {
            return $default;
        }

        $trimmed = trim((string) $candidate);

        if (str_starts_with($trimmed, '/')) {
            return url($trimmed);
        }

        return $trimmed;
    }

    /**
     * @return list<string>
     */
    public static function allowedHosts(): array
    {
        $appHost = strtolower((string) parse_url((string) config('app.url', 'http://localhost'), PHP_URL_HOST));

        $hosts = array_filter(array_map(
            static fn (mixed $host): string => strtolower(trim((string) $host)),
            array_merge([$appHost], (array) config('payment.allowed_redirect_hosts', []))
        ));

        return array_values(array_unique($hosts));
    }
}
