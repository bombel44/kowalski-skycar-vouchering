<?php
require_once __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/../../src/http.php';
require_once __DIR__ . '/../../src/session.php';
require_once __DIR__ . '/../../src/db.php';
require_once __DIR__ . '/../../src/auth.php';
require_once __DIR__ . '/../../src/sessions.php';

start_app_session();

$pdo = get_pdo();
$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $caller = require_login();

    if (!isset($_GET['id']) || !ctype_digit($_GET['id'])) {
        json_response(['error' => 'id must be a positive integer'], 400);
    }

    if ($caller['role'] !== 'admin' && $caller['id'] !== $id) {
        json_response(['error' => 'forbidden'], 403);
    }

    $stmt = $pdo->prepare('SELECT id, username, role, active FROM users WHERE id = ?');
    $stmt->execute([$id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($user === false) {
        json_response(['error' => 'not found'], 404);
    }

    $hourlyRate = current_rate($pdo, (int) $user['id']);
    $active = active_session($pdo, (int) $user['id']);

    [$dayStart, $dayEnd] = current_day_bounds();
    [$weekStart, $weekEnd] = current_week_bounds();
    [$monthStart, $monthEnd] = current_month_bounds();

    $today = period_hours_and_earnings($pdo, (int) $user['id'], $hourlyRate, $dayStart, $dayEnd, $active);
    $week = period_hours_and_earnings($pdo, (int) $user['id'], $hourlyRate, $weekStart, $weekEnd, $active);
    $month = period_hours_and_earnings($pdo, (int) $user['id'], $hourlyRate, $monthStart, $monthEnd, $active);

    json_response([
        'id' => (int) $user['id'],
        'username' => $user['username'],
        'role' => $user['role'],
        'active' => (bool) $user['active'],
        'current_hourly_rate' => $hourlyRate,
        'hours_today' => $today['hours'],
        'earnings_today' => $today['earnings'],
        'hours_week' => $week['hours'],
        'earnings_week' => $week['earnings'],
        'hours_month' => $month['hours'],
        'earnings_month' => $month['earnings'],
        'clocked_in_since' => $active['started_at'] ?? null,
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'PATCH') {
    require_role('admin');

    if (!isset($_GET['id']) || !ctype_digit($_GET['id'])) {
        json_response(['error' => 'id must be a positive integer'], 400);
    }

    $input = json_input();

    if (!array_intersect_key($input, ['username' => 1, 'active' => 1, 'hourly_rate' => 1])) {
        json_response(['error' => 'request body must include at least one of username, active, hourly_rate'], 400);
    }

    $stmt = $pdo->prepare('SELECT id, username FROM users WHERE id = ?');
    $stmt->execute([$id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($user === false) {
        json_response(['error' => 'not found'], 404);
    }

    if (isset($input['username'])) {
        $newUsername = $input['username'];

        if ($newUsername === '' || strlen($newUsername) > 50 || preg_match('/[\x00-\x1F\x7F]/', $newUsername)) {
            json_response(['error' => 'username must be 1-50 characters with no control characters'], 400);
        }

        $stmt = $pdo->prepare('SELECT id FROM users WHERE username = ? AND id != ?');
        $stmt->execute([$newUsername, $id]);

        if ($stmt->fetch() !== false) {
            json_response(['error' => 'username already exists'], 409);
        }
    }

    if (isset($input['hourly_rate']) && ((float) $input['hourly_rate'] <= 0 || (float) $input['hourly_rate'] > 999999.99)) {
        json_response(['error' => 'hourly_rate must be between 0 and 999999.99'], 400);
    }

    if (isset($input['username'])) {
        try {
            rename_employee($pdo, $id, $input['username']);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                json_response(['error' => 'username already exists'], 409);
            }

            throw $e;
        }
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
