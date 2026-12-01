<?php
// Account and rate business logic — kept here so endpoint files stay thin
// dispatch scripts. All SQL uses PDO prepared statements with bound
// parameters; no string interpolation into SQL, no ORM.

function verify_login(PDO $pdo, string $username, string $password): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM users WHERE username = ?');
    $stmt->execute([$username]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($user === false) {
        return null;
    }

    if ((int) $user['active'] !== 1) {
        return null;
    }

    if (!password_verify($password, $user['password_hash'])) {
        return null;
    }

    return $user;
}

function create_employee(PDO $pdo, string $username, string $password, float $hourlyRate): int
{
    $pdo->beginTransaction();

    try {
        $stmt = $pdo->prepare(
            'INSERT INTO users (username, password_hash, role, active) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([
            $username,
            password_hash($password, PASSWORD_DEFAULT),
            'employee',
            1,
        ]);

        $userId = (int) $pdo->lastInsertId();

        $stmt = $pdo->prepare(
            'INSERT INTO employee_rates (user_id, hourly_rate, effective_from) VALUES (?, ?, NOW())'
        );
        $stmt->execute([$userId, $hourlyRate]);

        $pdo->commit();

        return $userId;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function set_employee_rate(PDO $pdo, int $userId, float $hourlyRate): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO employee_rates (user_id, hourly_rate, effective_from) VALUES (?, ?, NOW())'
    );
    $stmt->execute([$userId, $hourlyRate]);
}

function current_rate(PDO $pdo, int $userId): ?float
{
    $stmt = $pdo->prepare(
        'SELECT hourly_rate FROM employee_rates WHERE user_id = ? AND effective_from <= NOW() ORDER BY effective_from DESC LIMIT 1'
    );
    $stmt->execute([$userId]);
    $rate = $stmt->fetchColumn();

    if ($rate === false) {
        return null;
    }

    return (float) $rate;
}

function set_employee_active(PDO $pdo, int $userId, bool $active): void
{
    $stmt = $pdo->prepare('UPDATE users SET active = ? WHERE id = ?');
    $stmt->execute([$active ? 1 : 0, $userId]);
}

function rename_employee(PDO $pdo, int $userId, string $newUsername): void
{
    $stmt = $pdo->prepare('UPDATE users SET username = ? WHERE id = ?');
    $stmt->execute([$newUsername, $userId]);
}
