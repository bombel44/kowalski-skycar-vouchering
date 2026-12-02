<?php
// Locks in the day/week/month hours/earnings aggregation math
// (period_hours_and_earnings() / employee_summary() / daily_hours_and_earnings(),
// src/sessions.php) against independently hand-computed expected values —
// never against "whatever the query currently returns" (test-plan.md Risk #1
// response guidance).

// active_session() derives started_at_unix via MySQL's own UNIX_TIMESTAMP(),
// which interprets a stored DATETIME string in MySQL's session time zone
// (CET/CEST here), not PHP's (UTC, per php.ini). A started_at computed with
// PHP's date()/strtotime() would silently pick up that offset once read back
// through UNIX_TIMESTAMP(), inflating the "elapsed hours" top-up by the
// zone difference. Asking MySQL itself for "N hours before its own NOW()"
// keeps the seeded string round-trip-consistent with however
// UNIX_TIMESTAMP() will later interpret it, regardless of what offset is
// configured.
function mysql_hours_ago(PDO $pdo, float $hours): string
{
    $seconds = (int) round($hours * 3600);
    $stmt = $pdo->prepare('SELECT DATE_FORMAT(NOW() - INTERVAL ? SECOND, "%Y-%m-%d %H:%i:%s")');
    $stmt->execute([$seconds]);

    return (string) $stmt->fetchColumn();
}

return [
    'employee_summary: single mid-day session at a single rate matches hand-computed hours and earnings' => function (PDO $pdo): void {
        $userId = seed_employee($pdo);
        $rate = 40.0;
        seed_rate($pdo, $userId, $rate, date('Y-m-d H:i:s', strtotime('-10 days')));

        // Safely inside today's bounds regardless of time-of-day, as long as
        // the suite isn't run in the small hours — 09:00-11:00 is 2 hours.
        $start = date('Y-m-d 09:00:00');
        $end = date('Y-m-d 11:00:00');
        seed_closed_session($pdo, $userId, $start, $end);

        $expectedHours = 2.0;
        $expectedEarnings = $expectedHours * $rate;

        $summary = employee_summary($pdo, $userId, $rate, null);

        assert_float_within($expectedHours, $summary['hours_today'], 0.001, 'hours_today');
        assert_float_within($expectedEarnings, $summary['earnings_today'], 0.001, 'earnings_today');
        assert_float_within($expectedHours, $summary['hours_week'], 0.001, 'hours_week');
        assert_float_within($expectedEarnings, $summary['earnings_week'], 0.001, 'earnings_week');
        assert_float_within($expectedHours, $summary['hours_month'], 0.001, 'hours_month');
        assert_float_within($expectedEarnings, $summary['earnings_month'], 0.001, 'earnings_month');
    },

    'period_hours_and_earnings: prices each session at the rate in effect at its own ended_at, not the current rate' => function (PDO $pdo): void {
        $userId = seed_employee($pdo);
        [$monthStart, $monthEnd] = current_month_bounds();

        $monthStartTs = strtotime($monthStart);
        $now = time();
        $span = $now - $monthStartTs; // seconds between month start and "now"

        // Place the rate change and both sessions as fractions of the
        // elapsed month-to-date span, so this stays inside the current
        // month no matter what day of the month the suite runs on.
        $oldRate = 30.0;
        $newRate = 50.0;
        $rateChangeAt = $monthStartTs + (int) ($span * 0.5);

        seed_rate($pdo, $userId, $oldRate, date('Y-m-d H:i:s', $monthStartTs));
        seed_rate($pdo, $userId, $newRate, date('Y-m-d H:i:s', $rateChangeAt));

        // Session A: 1 hour, ending shortly before the rate change (still
        // priced at oldRate).
        $sessionAEnd = $rateChangeAt - 300; // 5 minutes before the change
        $sessionAStart = $sessionAEnd - 3600;
        seed_closed_session($pdo, $userId, date('Y-m-d H:i:s', $sessionAStart), date('Y-m-d H:i:s', $sessionAEnd));

        // Session B: 1 hour, ending shortly before "now" (after the rate
        // change, priced at newRate).
        $sessionBEnd = $now - 300;
        $sessionBStart = $sessionBEnd - 3600;
        seed_closed_session($pdo, $userId, date('Y-m-d H:i:s', $sessionBStart), date('Y-m-d H:i:s', $sessionBEnd));

        $hoursA = 1.0;
        $hoursB = 1.0;
        $expectedEarnings = $hoursA * $oldRate + $hoursB * $newRate;
        $wrongEarnings = ($hoursA + $hoursB) * $newRate;

        $result = period_hours_and_earnings($pdo, $userId, $newRate, $monthStart, $monthEnd, null);

        assert_float_within($hoursA + $hoursB, $result['hours'], 0.001, 'total hours');
        assert_float_within($expectedEarnings, $result['earnings'], 0.001, 'per-session historical-rate earnings');
        assert_true(
            abs($result['earnings'] - $wrongEarnings) > 0.01,
            'earnings must not equal the all-sessions-at-current-rate miscalculation'
        );
    },

    'current_week_bounds: starts on Monday and spans exactly 7 days' => function (PDO $pdo): void {
        [$weekStart, $weekEnd] = current_week_bounds();

        assert_same('1', date('N', strtotime($weekStart)), 'week start must fall on a Monday (ISO day 1)');
        assert_same(
            strtotime($weekStart) + 7 * 86400,
            strtotime($weekEnd),
            'week end must be exactly 7 days after week start'
        );
    },

    'current_month_bounds: starts on the 1st at midnight and ends on the 1st of next month at midnight' => function (PDO $pdo): void {
        [$monthStart, $monthEnd] = current_month_bounds();

        assert_same(date('Y-m-01 00:00:00'), $monthStart, 'month start must be the 1st of the current month at 00:00:00');
        assert_same(
            date('Y-m-d 00:00:00', strtotime($monthStart . ' +1 month')),
            $monthEnd,
            'month end must be the 1st of next month at 00:00:00'
        );
    },

    'period_hours_and_earnings: half-open week interval counts a session ending exactly at weekStart but not one ending a second earlier' => function (PDO $pdo): void {
        $userId = seed_employee($pdo);
        $rate = 20.0;
        seed_rate($pdo, $userId, $rate, date('Y-m-d H:i:s', strtotime('-30 days')));

        [$weekStart, $weekEnd] = current_week_bounds();

        // Included: ends exactly at the half-open interval's inclusive start.
        $includedEnd = $weekStart;
        $includedStart = date('Y-m-d H:i:s', strtotime($weekStart) - 3600);
        seed_closed_session($pdo, $userId, $includedStart, $includedEnd);

        // Excluded: ends one second before weekStart, just outside [weekStart, weekEnd).
        $excludedEnd = date('Y-m-d H:i:s', strtotime($weekStart) - 1);
        $excludedStart = date('Y-m-d H:i:s', strtotime($weekStart) - 3601);
        seed_closed_session($pdo, $userId, $excludedStart, $excludedEnd);

        $result = period_hours_and_earnings($pdo, $userId, $rate, $weekStart, $weekEnd, null);

        assert_float_within(1.0, $result['hours'], 0.001, 'only the session ending exactly at weekStart should be counted');
        assert_float_within(1.0 * $rate, $result['earnings'], 0.001, 'earnings should reflect only the included session');
    },

    'employee_summary: in-progress session tops up hours_today/earnings_today by its elapsed time' => function (PDO $pdo): void {
        $userId = seed_employee($pdo);
        $rate = 25.0;
        seed_rate($pdo, $userId, $rate, date('Y-m-d H:i:s', strtotime('-5 days')));

        $startedAt = mysql_hours_ago($pdo, 2);
        seed_open_session($pdo, $userId, $startedAt);

        $activeSession = active_session($pdo, $userId);
        assert_true($activeSession !== null, 'active_session() must return the just-seeded open session');

        $summary = employee_summary($pdo, $userId, $rate, $activeSession);

        assert_float_within(2.0, $summary['hours_today'], 0.01, 'hours_today should reflect ~2 elapsed hours');
        assert_float_within(2.0 * $rate, $summary['earnings_today'], 0.01, 'earnings_today should reflect ~2 elapsed hours at the current rate');
    },

    'daily_hours_and_earnings: returns one correctly-dated entry per day, sorted ascending, with today topped up' => function (PDO $pdo): void {
        $userId = seed_employee($pdo);
        $rate = 15.0;

        // Self-contained window (not tied to current_month_bounds()) so this
        // case doesn't depend on there being two distinct past calendar days
        // within the real current month (e.g. when run on the 1st/2nd).
        $dayA = date('Y-m-d H:i:s', strtotime('-20 days'));
        $dayB = date('Y-m-d H:i:s', strtotime('-10 days'));
        $today = date('Y-m-d');

        seed_rate($pdo, $userId, $rate, date('Y-m-d H:i:s', strtotime('-30 days')));

        $dayAEnd = date('Y-m-d H:i:s', strtotime($dayA) + 3600 * 3); // 3-hour session
        seed_closed_session($pdo, $userId, $dayA, $dayAEnd);

        $dayBEnd = date('Y-m-d H:i:s', strtotime($dayB) + 3600 * 1.5); // 1.5-hour session
        seed_closed_session($pdo, $userId, $dayB, $dayBEnd);

        $openStartedAt = mysql_hours_ago($pdo, 2);
        seed_open_session($pdo, $userId, $openStartedAt);
        $activeSession = active_session($pdo, $userId);

        $windowStart = date('Y-m-d H:i:s', strtotime($dayA) - 86400);
        $windowEnd = date('Y-m-d 00:00:00', strtotime('+1 day'));

        $days = daily_hours_and_earnings($pdo, $userId, $rate, $windowStart, $windowEnd, $activeSession);

        assert_same(3, count($days), 'expected exactly 3 per-day entries: dayA, dayB, today');

        $dayAKey = date('Y-m-d', strtotime($dayA));
        $dayBKey = date('Y-m-d', strtotime($dayB));

        assert_same($dayAKey, $days[0]['date'], 'first entry should be the earliest day (ascending sort)');
        assert_same($dayBKey, $days[1]['date'], 'second entry should be the middle day (ascending sort)');
        assert_same($today, $days[2]['date'], 'third entry should be today (ascending sort)');

        assert_float_within(3.0, $days[0]['hours'], 0.001, 'dayA hours');
        assert_float_within(3.0 * $rate, $days[0]['earnings'], 0.001, 'dayA earnings');

        assert_float_within(1.5, $days[1]['hours'], 0.001, 'dayB hours');
        assert_float_within(1.5 * $rate, $days[1]['earnings'], 0.001, 'dayB earnings');

        assert_float_within(2.0, $days[2]['hours'], 0.01, "today's hours should reflect the in-progress top-up (~2 elapsed hours)");
        assert_float_within(2.0 * $rate, $days[2]['earnings'], 0.01, "today's earnings should reflect the in-progress top-up");
    },
];
