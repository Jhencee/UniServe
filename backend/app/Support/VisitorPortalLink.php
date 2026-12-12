<?php
namespace App\Support;

/** Builds links to the public visitor portal from the configured application entry URL. */
final class VisitorPortalLink
{
    public static function checkMyVisit(): ?string
    {
        $configured = trim((string) config('services.uniserve.login_url'));
        $parts = parse_url($configured);
        if (!$parts || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) return null;
        $host = strtolower(trim((string) $parts['host'], '[]'));
        if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) return null;

        $path = $parts['path'] ?? '/';
        if (preg_match('~/Landing/landing\.html$~i', $path)) {
            $path = preg_replace('~/Landing/landing\.html$~i', '/User/user.html', $path);
        } elseif (!preg_match('~/User/user\.html$~i', $path)) {
            $path = rtrim($path, '/').'/User/user.html';
        }

        $base = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '').$path;
        return $base.'?flow=checkvisit';
    }
}
