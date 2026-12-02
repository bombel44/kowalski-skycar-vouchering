<?php
// Session and role checks — the single place enforcing "who is logged in"
// and "are they allowed here". This is where the FR-012 per-employee
// isolation guarantee is centrally enforced rather than left to each
// endpoint to get right independently.

require_once __DIR__ . '/http.php';

function start_app_session(): void
{
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function current_user(): ?array
{
    return $_SESSION['user'] ?? null;
}

function require_login(): array
{
    $user = current_user();

    if ($user === null) {
        json_response(['error' => 'not logged in'], 401);
    }

    return $user;
}

function require_role(string $role): array
{
    $user = require_login();

    if ($user['role'] !== $role) {
        json_response(['error' => 'forbidden'], 403);
    }

    return $user;
}

function can_view_employee(array $caller, int $targetId): bool
{
    return $caller['role'] === 'admin' || $caller['id'] === $targetId;
}
