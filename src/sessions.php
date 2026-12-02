<?php
// Start/stop and today's-totals business logic — kept here so endpoint
// files stay thin dispatch scripts. All SQL uses PDO prepared statements
// with bound parameters; no string interpolation into SQL, no ORM.

function active_session(PDO $pdo, int $userId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT *, UNIX_TIMESTAMP(started_at) AS started_at_unix
         FROM work_sessions WHERE user_id = ? AND ended_at IS NULL'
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

function period_hours_and_earnings(
    PDO $pdo,
    int $userId,
    ?float $currentHourlyRate,
    string $start,
    string $end,
    ?array $activeSession
): array {
    $stmt = $pdo->prepare(
        'SELECT
            COALESCE(SUM(TIMESTAMPDIFF(SECOND, started_at, ended_at)), 0) / 3600.0 AS hours,
            SUM(
                TIMESTAMPDIFF(SECOND, started_at, ended_at) / 3600.0 *
                (SELECT er.hourly_rate FROM employee_rates er
                 WHERE er.user_id = ws.user_id AND er.effective_from <= ws.ended_at
                 ORDER BY er.effective_from DESC LIMIT 1)
            ) AS earnings
         FROM work_sessions ws
         WHERE ws.user_id = ? AND ws.ended_at IS NOT NULL AND ws.ended_at >= ? AND ws.ended_at < ?'
    );
    $stmt->execute([$userId, $start, $end]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    $hours = (float) $row['hours'];
    $earnings = $currentHourlyRate !== null
        ? ($row['earnings'] !== null ? (float) $row['earnings'] : 0.0)
        : null;

    if ($activeSession !== null) {
        $now = time();
        // started_at is a MySQL-local DATETIME string; strtotime() would
        // misinterpret it under PHP's own timezone, so MySQL converts it
        // to a true Unix epoch itself via UNIX_TIMESTAMP() at query time.
        $activeStart = (int) $activeSession['started_at_unix'];
        $startTs = strtotime($start);
        $endTs = strtotime($end);

        if ($now >= $startTs && $now < $endTs) {
            $elapsedHours = ($now - $activeStart) / 3600.0;
            $hours += $elapsedHours;

            if ($currentHourlyRate !== null) {
                $earnings += $elapsedHours * $currentHourlyRate;
            }
        }
    }

    return [
        'hours' => $hours,
        'earnings' => $earnings,
    ];
}

function current_day_bounds(): array
{
    $start = date('Y-m-d 00:00:00');
    $end = date('Y-m-d 00:00:00', strtotime($start . ' +1 day'));

    return [$start, $end];
}

function current_week_bounds(): array
{
    $isoDow = (int) date('N');
    $weekStart = date('Y-m-d 00:00:00', strtotime('-' . ($isoDow - 1) . ' days'));
    $weekEnd = date('Y-m-d 00:00:00', strtotime($weekStart . ' +7 days'));

    return [$weekStart, $weekEnd];
}

function current_month_bounds(): array
{
    $start = date('Y-m-01 00:00:00');
    $end = date('Y-m-d 00:00:00', strtotime($start . ' +1 month'));

    return [$start, $end];
}
