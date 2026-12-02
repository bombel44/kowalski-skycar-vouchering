<?php
// Locks in the documented Start/Stop lifecycle and the sequential
// double-Start/double-Stop guard behavior (active_session()/start_session()/
// stop_session(), src/sessions.php) — including the known TOCTOU gap's
// single-request-guard behavior (test-plan.md Risk #2 response guidance).
// Scoped to sequential calls only: a true concurrent-request race is
// pre-existing, documented, accepted MVP debt (PRD Open Question 2), not
// something this suite decides or fixes.

return [
    'active_session: a freshly seeded employee has no active session' => function (PDO $pdo): void {
        $userId = seed_employee($pdo);

        $session = active_session($pdo, $userId);

        assert_true($session === null, 'active_session() should return null before any Start');
    },

    'start_session: creates an open session visible via active_session()' => function (PDO $pdo): void {
        $userId = seed_employee($pdo);

        $started = start_session($pdo, $userId);

        assert_true($started !== null, 'start_session() should return the new session row');
        assert_true($started['ended_at'] === null, 'newly started session should have ended_at === null');

        $active = active_session($pdo, $userId);

        assert_true($active !== null, 'active_session() should return the just-started session');
        assert_same($started['id'], $active['id'], 'active_session() should report the same session id just created');
    },

    'start_session: a second sequential Start for the same user is rejected' => function (PDO $pdo): void {
        $userId = seed_employee($pdo);

        $first = start_session($pdo, $userId);
        assert_true($first !== null, 'first Start should succeed');

        $second = start_session($pdo, $userId);
        assert_true($second === null, 'second sequential Start for the same user should be rejected');

        $stmt = $pdo->prepare('SELECT COUNT(*) FROM work_sessions WHERE user_id = ? AND ended_at IS NULL');
        $stmt->execute([$userId]);
        $openCount = (int) $stmt->fetchColumn();

        assert_same(1, $openCount, 'exactly one open session should exist for the user after the rejected second Start');
    },

    'start_session: a different user is unaffected by another user already being clocked in' => function (PDO $pdo): void {
        $userA = seed_employee($pdo);
        $userB = seed_employee($pdo);

        $startedA = start_session($pdo, $userA);
        assert_true($startedA !== null, 'user A Start should succeed');

        $startedB = start_session($pdo, $userB);
        assert_true($startedB !== null, 'user B Start should succeed even though user A is already clocked in — the guard is per-user');
    },

    'stop_session: closes the active session' => function (PDO $pdo): void {
        $userId = seed_employee($pdo);

        start_session($pdo, $userId);
        $stopped = stop_session($pdo, $userId);

        assert_true($stopped !== null, 'stop_session() should return the closed session row');
        assert_true($stopped['ended_at'] !== null, 'closed session should have a non-null ended_at');

        $active = active_session($pdo, $userId);
        assert_true($active === null, 'active_session() should return null after Stop');
    },

    'stop_session: a second sequential Stop is a no-op' => function (PDO $pdo): void {
        $userId = seed_employee($pdo);

        start_session($pdo, $userId);
        $firstStop = stop_session($pdo, $userId);
        assert_true($firstStop !== null, 'first Stop should succeed');

        $secondStop = stop_session($pdo, $userId);
        assert_true($secondStop === null, 'second sequential Stop should be a no-op');

        $stmt = $pdo->prepare('SELECT ended_at FROM work_sessions WHERE id = ?');
        $stmt->execute([$firstStop['id']]);
        $endedAtAfter = $stmt->fetchColumn();

        assert_same($firstStop['ended_at'], $endedAtAfter, 'session row should be unchanged by the no-op second Stop');
    },

    'start_session: a new session can start after the previous one closed' => function (PDO $pdo): void {
        $userId = seed_employee($pdo);

        $first = start_session($pdo, $userId);
        stop_session($pdo, $userId);
        $second = start_session($pdo, $userId);

        assert_true($second !== null, 'Start after a previous Stop should succeed');
        assert_true($second['id'] !== $first['id'], 'the new session should have a different id than the first');
    },
];
