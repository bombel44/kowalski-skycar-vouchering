<?php
// Assertion helpers and fixture builders shared by every test under
// tests/Integration/. Plain functions, matching the rest of the codebase's
// style — no classes, no autoloader.
//
// Fixture helpers seed rows via direct INSERT rather than calling
// create_employee()/set_employee_rate() (src/auth.php): those functions
// open their own internal transaction, and PDO/MySQL don't support nested
// transactions — every test here already runs inside its own wrapping
// transaction (see run_test() below).

function assert_true(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function assert_same(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            $message . ' (expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . ')'
        );
    }
}

function assert_float_within(float $expected, float $actual, float $epsilon, string $message): void
{
    if (abs($expected - $actual) > $epsilon) {
        throw new RuntimeException(
            $message . ' (expected ' . $expected . ' within ' . $epsilon . ', got ' . $actual . ')'
        );
    }
}

function seed_employee(PDO $pdo, string $usernamePrefix = 'test'): int
{
    $stmt = $pdo->prepare(
        'INSERT INTO users (username, password_hash, role, active) VALUES (?, ?, ?, ?)'
    );
    $stmt->execute([
        $usernamePrefix . '_' . uniqid(),
        password_hash('irrelevant', PASSWORD_DEFAULT),
        'employee',
        1,
    ]);

    return (int) $pdo->lastInsertId();
}

function seed_rate(PDO $pdo, int $userId, float $hourlyRate, string $effectiveFrom): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO employee_rates (user_id, hourly_rate, effective_from) VALUES (?, ?, ?)'
    );
    $stmt->execute([$userId, $hourlyRate, $effectiveFrom]);
}

function seed_closed_session(PDO $pdo, int $userId, string $startedAt, string $endedAt): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO work_sessions (user_id, started_at, ended_at) VALUES (?, ?, ?)'
    );
    $stmt->execute([$userId, $startedAt, $endedAt]);
}

function seed_open_session(PDO $pdo, int $userId, string $startedAt): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO work_sessions (user_id, started_at, ended_at) VALUES (?, ?, NULL)'
    );
    $stmt->execute([$userId, $startedAt]);
}

function run_test(string $name, callable $fn): bool
{
    $pdo = get_pdo();
    $pdo->beginTransaction();

    try {
        $fn($pdo);
        echo "PASS: {$name}\n";

        return true;
    } catch (Throwable $e) {
        echo "FAIL: {$name} — {$e->getMessage()}\n";

        return false;
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
}
