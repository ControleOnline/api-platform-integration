<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

$env = WebhookReceiver\settings();
header('Cache-Control: no-store');

if (!in_array(strtolower($env('WEBHOOK_RECEIVER_ENABLED')), ['1', 'true', 'yes', 'on'], true)) {
    http_response_code(503);
    header('Retry-After: 60');
    echo '{"accepted":false,"error":"receiver disabled"}';
    exit;
}

$headers = [];
foreach ($_SERVER as $key => $value) {
    if (str_starts_with($key, 'HTTP_')) {
        $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = (string) $value;
    }
}
// Apache with PHP as CGI/FPM drops Authorization; .htaccess hands it over under these names.
foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
    if (!empty($_SERVER[$key])) {
        $headers['authorization'] = (string) $_SERVER[$key];
        break;
    }
}
if (isset($_SERVER['CONTENT_TYPE'])) {
    $headers['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
}
$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$query = (string) ($_SERVER['QUERY_STRING'] ?? '');

[$status, $body, $extra] = WebhookReceiver\build($env)->handle(
    (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
    $path,
    $query,
    $headers,
    (string) file_get_contents('php://input'),
);

http_response_code($status);
foreach ($extra as $name => $value) {
    header($name . ': ' . $value);
}
if (isset($body['__raw'])) {
    header('Content-Type: text/plain');
    echo $body['__raw'];
    exit;
}
header('Content-Type: application/json');
echo json_encode($body, JSON_UNESCAPED_SLASHES);
