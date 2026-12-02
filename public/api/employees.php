<?php
require_once __DIR__ . '/../../src/bootstrap.php';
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

    if ($username === '' || strlen($username) > 50 || preg_match('/[\x00-\x1F\x7F]/', $username)) {
        json_response(['error' => 'username must be 1-50 characters with no control characters'], 400);
    }

    if ($password === '') {
        json_response(['error' => 'password must not be empty'], 400);
    }

    if ($hourlyRate <= 0 || $hourlyRate > 999999.99) {
        json_response(['error' => 'hourly_rate must be between 0 and 999999.99'], 400);
    }

    $stmt = $pdo->prepare('SELECT id FROM users WHERE username = ?');
    $stmt->execute([$username]);

    if ($stmt->fetch() !== false) {
        json_response(['error' => 'username already exists'], 409);
    }

    try {
        $id = create_employee($pdo, $username, $password, $hourlyRate);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            json_response(['error' => 'username already exists'], 409);
        }

        throw $e;
    }

    json_response(['id' => $id, 'username' => $username], 201);
}

json_response(['error' => 'method not allowed'], 405);
