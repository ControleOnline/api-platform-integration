<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

$env = WebhookWorker\settings();
[$status, $answer] = WebhookWorker\Endpoint::handle(
    WebhookWorker\build($env),
    $env,
    (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
    (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH),
    (string) ($_SERVER['HTTP_X_WEBHOOK_TRIGGER_TOKEN'] ?? ''),
    (string) file_get_contents('php://input'),
);
http_response_code($status);
header('Content-Type: application/json');
header('Cache-Control: no-store');
echo json_encode($answer);
