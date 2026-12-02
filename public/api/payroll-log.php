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
    require_role('admin');

    if (!isset($_GET['id']) || !ctype_digit($_GET['id'])) {
        json_response(['error' => 'id must be a positive integer'], 400);
    }

    $stmt = $pdo->prepare('SELECT id, username, active FROM users WHERE id = ?');
    $stmt->execute([$id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($user === false) {
        json_response(['error' => 'not found'], 404);
    }

    $hourlyRate = current_rate($pdo, (int) $user['id']);
    $active = active_session($pdo, (int) $user['id']);
    [$monthStart, $monthEnd] = current_month_bounds();

    $days = daily_hours_and_earnings($pdo, (int) $user['id'], $hourlyRate, $monthStart, $monthEnd, $active);

    json_response([
        'id' => (int) $user['id'],
        'username' => $user['username'],
        'active' => (bool) $user['active'],
        'current_hourly_rate' => $hourlyRate,
        'days' => $days,
    ]);
}

json_response(['error' => 'method not allowed'], 405);
