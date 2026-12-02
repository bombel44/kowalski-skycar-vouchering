<?php
// Proves the isolation guarantee itself: a row inserted during a test is
// visible within that test's own transaction and gone once it rolls back.
// Every test gets its own independent transaction via run_test(), so this
// doesn't need to run before any other test — isolation holds per-test,
// not by run order.

return [
    'harness isolates seeded rows via transaction rollback' => function (PDO $pdo): void {
        $countBefore = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();

        seed_employee($pdo);

        $countDuring = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        assert_same($countBefore + 1, $countDuring, 'seeded row should be visible within the same transaction');

        // Manually roll back here (independent of run_test()'s own
        // automatic rollback, which runs after this closure regardless) to
        // prove the isolation guarantee itself, not just the runner's
        // cleanup behavior.
        $pdo->rollBack();

        $countAfter = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        assert_same($countBefore, $countAfter, 'seeded row should be gone after rollback');
    },
];
