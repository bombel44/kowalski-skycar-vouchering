<?php
require_once __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/../../src/http.php';
require_once __DIR__ . '/../../src/session.php';
require_once __DIR__ . '/../../src/db.php';
require_once __DIR__ . '/../../src/sessions.php';

start_app_session();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['error' => 'method not allowed'], 405);
}

$user = require_login();

$pdo = get_pdo();
$session = start_session($pdo, (int) $user['id']);

if ($session === null) {
    json_response(['error' => 'already clocked in'], 409);
}

json_response(['started_at' => $session['started_at']], 201);
