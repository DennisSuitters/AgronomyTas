<?php
declare(strict_types=1);

/*
 * Sign-in helper for API checks.
 *
 * The API checks make changes through the API. In login mode they must sign in
 * first. This helper sends a sign-in request to a temporary test server and
 * returns the Cookie header value and the CSRF token.
 */

/**
 * Sign in to the API of a test server in login mode.
 *
 * @return array{cookie: string, csrf: string}
 */
function farmApiLogin(string $base, string $username, string $password): array
{
    $url = rtrim($base, '/') . '/api.php?resource=auth';
    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\nX-Farm-Request: 1\r\n",
            'content' => json_encode(['username' => $username, 'password' => $password], JSON_UNESCAPED_SLASHES),
            'ignore_errors' => true,
            'timeout' => 10,
        ],
    ]);
    $raw = @file_get_contents($url, false, $context);
    $headers = $http_response_header ?? [];
    $status = 0;
    $cookies = [];
    $csrf = '';
    foreach ($headers as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $match)) {
            $status = (int) $match[1];
            $cookies = [];
            $csrf = '';
        } elseif (preg_match('/^Set-Cookie:\s*([^=;\s]+=[^;\r\n]*)/i', $line, $match)) {
            $pair = trim($match[1]);
            $cookies[strstr($pair, '=', true)] = $pair;
        } elseif (preg_match('/^X-Farm-CSRF:\s*([A-Fa-f0-9]+)\s*$/i', $line, $match)) {
            $csrf = $match[1];
        }
    }
    if ($status !== 200 || $cookies === [] || $csrf === '') {
        throw new RuntimeException(
            'Could not sign in to the test API: status ' . $status . ' ' . substr((string) $raw, 0, 200)
        );
    }
    return [
        'cookie' => implode('; ', array_values($cookies)),
        'csrf' => $csrf,
    ];
}
