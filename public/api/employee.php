<?php
require_once __DIR__ . '/../../src/http.php';
require_once __DIR__ . '/../../src/session.php';
require_once __DIR__ . '/../../src/db.php';
require_once __DIR__ . '/../../src/auth.php';

start_app_session();

$pdo = get_pdo();
$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $caller = require_login();

    if ($caller['role'] !== 'admin' && $caller['id'] !== $id) {
        json_response(['error' => 'forbidden'], 403);
    }

    $stmt = $pdo->prepare('SELECT id, username, role, active FROM users WHERE id = ?');
    $stmt->execute([$id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($user === false) {
        json_response(['error' => 'not found'], 404);
    }

    json_response([
        'id' => (int) $user['id'],
        'username' => $user['username'],
        'role' => $user['role'],
        'active' => (bool) $user['active'],
        'current_hourly_rate' => current_rate($pdo, (int) $user['id']),
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'PATCH') {
    require_role('admin');

    $input = json_input();

    if (empty($input)) {
        json_response(['error' => 'request body must not be empty'], 400);
    }

    $stmt = $pdo->prepare('SELECT id, username FROM users WHERE id = ?');
    $stmt->execute([$id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($user === false) {
        json_response(['error' => 'not found'], 404);
    }

    if (isset($input['username'])) {
        $stmt = $pdo->prepare('SELECT id FROM users WHERE username = ? AND id != ?');
        $stmt->execute([$input['username'], $id]);

        if ($stmt->fetch() !== false) {
            json_response(['error' => 'username already exists'], 409);
        }
    }

    if (isset($input['hourly_rate']) && (float) $input['hourly_rate'] <= 0) {
        json_response(['error' => 'hourly_rate must be greater than 0'], 400);
    }

    if (isset($input['username'])) {
        rename_employee($pdo, $id, $input['username']);
    }

    if (isset($input['active'])) {
        set_employee_active($pdo, $id, (bool) $input['active']);
    }

    if (isset($input['hourly_rate'])) {
        set_employee_rate($pdo, $id, (float) $input['hourly_rate']);
    }

    $stmt = $pdo->prepare('SELECT id, username, active FROM users WHERE id = ?');
    $stmt->execute([$id]);
    $updated = $stmt->fetch(PDO::FETCH_ASSOC);

    json_response([
        'id' => (int) $updated['id'],
        'username' => $updated['username'],
        'active' => (bool) $updated['active'],
        'current_hourly_rate' => current_rate($pdo, (int) $updated['id']),
    ]);
}

json_response(['error' => 'method not allowed'], 405);
