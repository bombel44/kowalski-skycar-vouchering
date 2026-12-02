<?php
require_once __DIR__ . '/http.php';

set_exception_handler(function (Throwable $e) {
    error_log($e->getMessage());
    json_response(['error' => 'internal error'], 500);
});
