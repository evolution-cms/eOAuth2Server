<?php

// Router for PHP's built-in server: a local stand-in for a document host.
$path = $_SERVER['REQUEST_URI'];
header('Content-Type: application/json');
match ($path) {
    '/redirect' => header('Location: /ok', true, 302),
    '/limit' => print(str_repeat('a', 65536)),
    '/large' => print(str_repeat('a', 65537)),
    '/error' => http_response_code(500),
    '/ok' => [header('Cache-Control: max-age=600'), header('Expires: 0'), print('{}')],
    default => print(json_encode(['host' => $_SERVER['HTTP_HOST'], 'path' => $path])),
};
