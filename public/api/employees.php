<?php
require_once __DIR__ . '/../../src/http.php';
require_once __DIR__ . '/../../src/session.php';
require_once __DIR__ . '/../../src/db.php';
require_once __DIR__ . '/../../src/auth.php';

start_app_session();

$pdo = get_pdo();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    require_role('admin');

    $stmt = $pdo->prepare("SELECT id, username, active FROM users WHERE role = 'employee' ORDER BY username");
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $employees = array_map(function (array $row) use ($pdo) {
        return [
            'id' => (int) $row['id'],
            'username' => $row['username'],
            'active' => (bool) $row['active'],
            'current_hourly_rate' => current_rate($pdo, (int) $row['id']),
        ];
    }, $rows);

    json_response($employees);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_role('admin');

    $input = json_input();
    $username = $input['username'] ?? '';
    $password = $input['password'] ?? '';
    $hourlyRate = isset($input['hourly_rate']) ? (float) $input['hourly_rate'] : 0;

    if ($hourlyRate <= 0) {
        json_response(['error' => 'hourly_rate must be greater than 0'], 400);
    }

    $stmt = $pdo->prepare('SELECT id FROM users WHERE username = ?');
    $stmt->execute([$username]);

    if ($stmt->fetch() !== false) {
        json_response(['error' => 'username already exists'], 409);
    }

    $id = create_employee($pdo, $username, $password, $hourlyRate);

    json_response(['id' => $id, 'username' => $username], 201);
}

json_response(['error' => 'method not allowed'], 405);
