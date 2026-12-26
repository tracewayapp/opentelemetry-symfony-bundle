<?php

declare(strict_types=1);

// Minimal OTLP/HTTP receiver for the local failure and recovery scenario.
if ('POST' !== $_SERVER['REQUEST_METHOD'] || '/v1/traces' !== $_SERVER['REQUEST_URI']) {
    http_response_code(404);
    return;
}

$payload = json_decode((string) file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
if (empty($payload['resourceSpans'])) {
    http_response_code(400);
    return;
}
file_put_contents(__DIR__.'/var/recovered.exports', "received\n", FILE_APPEND | LOCK_EX);
header('Content-Type: application/json');
echo '{}';
