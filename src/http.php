<?php
// Shared JSON request/response helpers so every endpoint has the same
// request/response shape without a framework enforcing it.

function json_response(array $data, int $status = 200): void
{
    header('Content-Type: application/json');
    http_response_code($status);
    echo json_encode($data, empty($data) ? JSON_FORCE_OBJECT : 0);
    exit;
}

function json_input(): array
{
    $raw = file_get_contents('php://input');

    if ($raw === false || $raw === '') {
        return [];
    }

    $decoded = json_decode($raw, true);

    if (!is_array($decoded)) {
        return [];
    }

    return $decoded;
}
