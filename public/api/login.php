<?php
require_once __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/../../src/http.php';
require_once __DIR__ . '/../../src/session.php';
require_once __DIR__ . '/../../src/db.php';
require_once __DIR__ . '/../../src/auth.php';

start_app_session();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['error' => 'method not allowed'], 405);
}

$input = json_input();
$username = $input['username'] ?? '';
$password = $input['password'] ?? '';

if (!is_string($username) || !is_string($password)) {
    json_response(['error' => 'invalid request body'], 400);
}

$user = verify_login(get_pdo(), $username, $password);

if ($user === null) {
    json_response(['error' => 'invalid credentials'], 401);
}

session_regenerate_id(true);

$_SESSION['user'] = [
    'id' => (int) $user['id'],
    'username' => $user['username'],
    'role' => $user['role'],
];

json_response([
    'username' => $user['username'],
    'role' => $user['role'],
]);
