<?php

// php -S router standing in for the KOMOJU API in KomojuClientTest: echoes each request,
// except a declined payment (KOMOJU's JSON error shape) and a broken one (non-JSON 502).
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$headers = array_change_key_case(getallheaders(), CASE_LOWER);
if ($path === '/api/v1/payments/declined') {
    http_response_code(422);
    echo json_encode(['error' => ['code' => 'invalid_payment_type', 'message' => 'Cannot capture', 'param' => 'id']]);
} elseif ($path === '/api/v1/payments/broken') {
    http_response_code(502);
    echo 'Bad Gateway';
} else {
    echo json_encode([
        'method' => $_SERVER['REQUEST_METHOD'],
        'path' => $path,
        'auth' => base64_decode(substr($headers['authorization'] ?? '', 6)),
        'via' => $headers['komoju-via'] ?? null,
        'body' => json_decode(file_get_contents('php://input'), true),
    ]);
}
