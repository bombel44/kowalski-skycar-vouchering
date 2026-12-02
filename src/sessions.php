<?php
// Start/stop and today's-totals business logic — kept here so endpoint
// files stay thin dispatch scripts. All SQL uses PDO prepared statements
// with bound parameters; no string interpolation into SQL, no ORM.

function active_session(PDO $pdo, int $userId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT * FROM work_sessions WHERE user_id = ? AND ended_at IS NULL'
    );
    $stmt->execute([$userId]);
    $session = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($session === false) {
        return null;
    }

    return $session;
}

function start_session(PDO $pdo, int $userId): ?array
{
    if (active_session($pdo, $userId) !== null) {
        return null;
    }

    $stmt = $pdo->prepare(
        'INSERT INTO work_sessions (user_id, started_at) VALUES (?, NOW())'
    );
    $stmt->execute([$userId]);

    $sessionId = (int) $pdo->lastInsertId();

    $stmt = $pdo->prepare('SELECT * FROM work_sessions WHERE id = ?');
    $stmt->execute([$sessionId]);

    return $stmt->fetch(PDO::FETCH_ASSOC);
}

function stop_session(PDO $pdo, int $userId): ?array
{
    $session = active_session($pdo, $userId);

    if ($session === null) {
        return null;
    }

    $stmt = $pdo->prepare('UPDATE work_sessions SET ended_at = NOW() WHERE id = ?');
    $stmt->execute([$session['id']]);

    $stmt = $pdo->prepare('SELECT * FROM work_sessions WHERE id = ?');
    $stmt->execute([$session['id']]);

    return $stmt->fetch(PDO::FETCH_ASSOC);
}

function todays_summary(PDO $pdo, int $userId, ?float $hourlyRate): array
{
    $stmt = $pdo->prepare(
        'SELECT COALESCE(SUM(TIMESTAMPDIFF(SECOND, started_at, ended_at)), 0) / 3600.0
         FROM work_sessions
         WHERE user_id = ? AND ended_at IS NOT NULL AND DATE(ended_at) = CURDATE()'
    );
    $stmt->execute([$userId]);
    $hoursToday = (float) $stmt->fetchColumn();

    $active = active_session($pdo, $userId);
    $clockedInSince = null;

    if ($active !== null) {
        $clockedInSince = $active['started_at'];

        $stmt = $pdo->prepare('SELECT TIMESTAMPDIFF(SECOND, ?, NOW()) / 3600.0');
        $stmt->execute([$active['started_at']]);
        $hoursToday += (float) $stmt->fetchColumn();
    }

    $earningsToday = $hourlyRate !== null ? $hoursToday * $hourlyRate : null;

    return [
        'hours_today' => $hoursToday,
        'earnings_today' => $earningsToday,
        'clocked_in_since' => $clockedInSince,
    ];
}
