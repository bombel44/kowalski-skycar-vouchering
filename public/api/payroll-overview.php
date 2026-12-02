<?php
require_once __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/../../src/http.php';
require_once __DIR__ . '/../../src/session.php';
require_once __DIR__ . '/../../src/db.php';
require_once __DIR__ . '/../../src/auth.php';
require_once __DIR__ . '/../../src/sessions.php';

start_app_session();

$pdo = get_pdo();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    require_role('admin');

    $stmt = $pdo->prepare("SELECT id, username, active FROM users WHERE role = 'employee' ORDER BY username");
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $overview = array_map(function (array $row) use ($pdo) {
        $userId = (int) $row['id'];
        $payroll = employee_payroll_data($pdo, $userId);

        return [
            'id' => $userId,
            'username' => $row['username'],
            'active' => (bool) $row['active'],
            'current_hourly_rate' => $payroll['current_hourly_rate'],
            'hours_today' => $payroll['hours_today'],
            'earnings_today' => $payroll['earnings_today'],
            'hours_week' => $payroll['hours_week'],
            'earnings_week' => $payroll['earnings_week'],
            'hours_month' => $payroll['hours_month'],
            'earnings_month' => $payroll['earnings_month'],
            'clocked_in_since' => $payroll['clocked_in_since'],
        ];
    }, $rows);

    json_response($overview);
}

json_response(['error' => 'method not allowed'], 405);
