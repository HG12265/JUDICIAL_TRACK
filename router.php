<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Hardened PHP Built-In Server Router
 *
 * Startup command:
 *   php -S localhost:8000 router.php
 *
 * Blocks direct web access to .env files, config, database migrations/seeds,
 * includes, CLI scripts, tests, internal docs, Git metadata, and raw SQL/Markdown files.
 */

$uriPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$uriPath = is_string($uriPath) ? rawurldecode($uriPath) : '/';
$normalized = '/' . ltrim(str_replace('\\', '/', $uriPath), '/');

// Block dot-files, sensitive directories, router itself, and non-public file extensions
$blockedPrefixes = [
    '/.',
    '/config/',
    '/database/',
    '/includes/',
    '/scripts/',
    '/tests/',
    '/docs/',
    '/vendor/',
];

foreach ($blockedPrefixes as $prefix) {
    if (str_starts_with($normalized, $prefix) || $normalized === rtrim($prefix, '/')) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
        exit('403 Forbidden: Access to restricted resource is denied.');
    }
}

if (
    $normalized === '/router.php'
    || preg_match('/\.(sql|md|log|sh|bak|dump|env|ini|yml|yaml|json|lock)$/i', $normalized)
) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('403 Forbidden: Access to restricted file type is denied.');
}

// Serve static files under /assets/ directly via built-in server
if (str_starts_with($normalized, '/assets/')) {
    $assetFile = __DIR__ . $normalized;
    if (is_file($assetFile)) {
        return false;
    }
    http_response_code(404);
    exit('404 Not Found');
}

// Resolve root and clean directory index routes
if ($normalized === '/' || $normalized === '') {
    require __DIR__ . '/index.php';
    return true;
}

if (str_ends_with($normalized, '/')) {
    $indexTarget = __DIR__ . $normalized . 'index.php';
    if (is_file($indexTarget)) {
        require $indexTarget;
        return true;
    }
    http_response_code(404);
    exit('404 Not Found');
}

// Resolve explicit PHP scripts within allowed public paths
$targetFile = realpath(__DIR__ . $normalized);
$rootReal = realpath(__DIR__);

if (
    $targetFile !== false
    && $rootReal !== false
    && str_starts_with($targetFile, $rootReal . DIRECTORY_SEPARATOR)
    && is_file($targetFile)
    && str_ends_with(strtolower($targetFile), '.php')
) {
    require $targetFile;
    return true;
}

http_response_code(404);
header('Content-Type: text/plain; charset=UTF-8');
exit('404 Not Found');
