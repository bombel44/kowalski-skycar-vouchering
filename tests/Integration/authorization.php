<?php
// Locks in the cross-employee isolation guarantee (test-plan.md Risk #4,
// PRD FR-012 / Access Control guardrail): an authenticated employee must
// never be granted another employee's data just by being logged in.
// Exercises can_view_employee() (src/session.php), the single predicate
// public/api/employee.php's GET path relies on to deny the adversarial
// "wrong id, right role" case.

return [
    'can_view_employee: admin can view any employee' => function (PDO $pdo): void {
        $adminId = seed_employee($pdo);
        $targetId = seed_employee($pdo);

        $admin = ['id' => $adminId, 'role' => 'admin'];

        assert_true(
            can_view_employee($admin, $targetId),
            'an admin caller should be allowed to view any employee id'
        );
    },

    'can_view_employee: employee can view their own data' => function (PDO $pdo): void {
        $employeeId = seed_employee($pdo);

        $caller = ['id' => $employeeId, 'role' => 'employee'];

        assert_true(
            can_view_employee($caller, $employeeId),
            'an employee caller should be allowed to view their own id'
        );
    },

    'can_view_employee: employee cannot view another employee\'s data (IDOR)' => function (PDO $pdo): void {
        $employeeA = seed_employee($pdo);
        $employeeB = seed_employee($pdo);

        $caller = ['id' => $employeeA, 'role' => 'employee'];

        assert_true(
            can_view_employee($caller, $employeeA) === true,
            'sanity check: employee A viewing their own id should still be allowed'
        );

        assert_true(
            can_view_employee($caller, $employeeB) === false,
            'an employee caller must be denied another employee\'s id, even though both are authenticated'
        );
    },
];
