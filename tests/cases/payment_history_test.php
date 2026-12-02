<?php
/*
  Per-occurrence payment & income status history tests:
  - Migration 000075 creates payment_history with uniqueness per (user, type, id, due_date)
  - Marking one cycle paid never leaks into future or past cycles
  - auto_renew = 1 vs auto_renew = 0 status resolution rules
  - One-time expenses (cycle = 5) support paid/unpaid statuses
  - Inactive entities retain historical paid dates / occurrences up to cancellation_date
  - Recent cycles mini-history builder produces accurate per-cycle states
  - Calendar allows browsing historical months and uses per-occurrence statuses
*/

require_once WALLOS_ROOT . '/includes/payment_history.php';

wallos_test('payment_history table exists and enforces unique occurrence keys', function () {
    $db = wallos_test_open_database();
    wallos_test_create_user($db, 1, 'alice');

    assert_true(wallos_payment_history_table_exists($db), 'payment_history table created by migration 000075');

    assert_true(
        wallos_set_occurrence_status($db, 1, 'subscription', 10, '2026-12-15', 'paid', '2026-12-02'),
        'inserts paid status for Dec 15'
    );
    assert_true(
        wallos_set_occurrence_status($db, 1, 'subscription', 10, '2026-12-15', 'unpaid', null),
        'replaces status cleanly on same occurrence key'
    );

    $count = (int) $db->querySingle("SELECT COUNT(*) FROM payment_history WHERE user_id = 1 AND entity_type = 'subscription' AND entity_id = 10 AND due_date = '2026-12-15'");
    assert_same(1, $count, 'upsert keeps a single row per (user, type, entity, due_date)');

    $status = $db->querySingle("SELECT status FROM payment_history WHERE user_id = 1 AND entity_type = 'subscription' AND entity_id = 10 AND due_date = '2026-12-15'");
    assert_same('unpaid', $status, 'updated status is persisted');

    assert_same(
        false,
        wallos_set_occurrence_status($db, 1, 'subscription', 10, 'not-a-date', 'paid', '2026-12-02'),
        'rejects invalid due_date'
    );

    $db->close();
});

wallos_test('marking current month paid does not mark next month paid', function () {
    $db = wallos_test_open_database();
    wallos_test_create_user($db, 1, 'alice');

    $subscription = [
        'id' => 42,
        'cycle' => 3,
        'frequency' => 1,
        'auto_renew' => 1,
        'next_payment' => '2026-12-15',
        'start_date' => '2026-01-15',
        'paid_at' => '2026-12-02',
        'inactive' => 0,
    ];

    wallos_set_occurrence_status($db, 1, 'subscription', 42, '2026-12-15', 'paid', '2026-12-02');
    $history = wallos_get_entity_payment_history($db, 1, 'subscription', 42);

    $today = '2026-12-02';
    assert_same(
        'paid',
        wallos_resolve_occurrence_status($subscription, 'subscription', '2026-12-15', $history['2026-12-15'] ?? null, $today),
        'December occurrence marked early is paid'
    );
    assert_same(
        'pending',
        wallos_resolve_occurrence_status($subscription, 'subscription', '2027-01-15', $history['2027-01-15'] ?? null, $today),
        'January occurrence stays pending and does not inherit December paid status'
    );
    assert_same(
        'paid',
        wallos_resolve_occurrence_status($subscription, 'subscription', '2026-11-15', $history['2026-11-15'] ?? null, $today),
        'Past auto-renew November occurrence defaults to paid'
    );

    // Explicitly unmarking a past auto-renew occurrence switches only that month to overdue
    wallos_set_occurrence_status($db, 1, 'subscription', 42, '2026-11-15', 'unpaid', null);
    $history = wallos_get_entity_payment_history($db, 1, 'subscription', 42);

    assert_same(
        'overdue',
        wallos_resolve_occurrence_status($subscription, 'subscription', '2026-11-15', $history['2026-11-15'] ?? null, $today),
        'Explicitly unmarked past auto-renew occurrence becomes overdue'
    );
    assert_same(
        'paid',
        wallos_resolve_occurrence_status($subscription, 'subscription', '2026-12-15', $history['2026-12-15'] ?? null, $today),
        'Unmarking November leaves December paid'
    );

    $db->close();
});

wallos_test('manual recurring and one-time expenses follow overdue/pending/paid rules', function () {
    $today = '2026-12-02';

    $manualSub = [
        'id' => 7,
        'cycle' => 3,
        'frequency' => 1,
        'auto_renew' => 0,
        'next_payment' => '2026-12-10',
        'paid_at' => null,
        'inactive' => 0,
    ];

    assert_same('overdue', wallos_resolve_occurrence_status($manualSub, 'subscription', '2026-11-10', null, $today),
        'unconfirmed past manual payment is overdue');
    assert_same('pending', wallos_resolve_occurrence_status($manualSub, 'subscription', '2026-12-10', null, $today),
        'future manual payment is pending');
    assert_same('paid', wallos_resolve_occurrence_status($manualSub, 'subscription', '2026-11-10', ['status' => 'paid', 'paid_at' => '2026-11-11'], $today),
        'explicitly confirmed past manual payment is paid');

    $oneTimeExpense = [
        'id' => 9,
        'cycle' => 5,
        'frequency' => 1,
        'auto_renew' => 0,
        'next_payment' => '2026-11-20',
        'paid_at' => null,
        'inactive' => 0,
    ];
    assert_same('overdue', wallos_resolve_occurrence_status($oneTimeExpense, 'subscription', '2026-11-20', null, $today),
        'unpaid past one-time expense is overdue');
    assert_same('paid', wallos_resolve_occurrence_status($oneTimeExpense, 'subscription', '2026-11-20', ['status' => 'paid', 'paid_at' => '2026-11-20'], $today),
        'marked one-time expense is paid');
    assert_true(isPaidThisCycle('2026-11-20', 5, 1, '2026-11-20'),
        'isPaidThisCycle accepts paid one-time expenses');
});

wallos_test('historical calendar shows manual paid history and closed subscriptions up to cancellation', function () {
    $manualIncome = [
        'id' => 12,
        'cycle' => 3,
        'frequency' => 1,
        'auto_renew' => 0,
        'next_payment' => '2026-12-05',
        'start_date' => '2026-01-05',
        'inactive' => 0,
    ];
    $historyMap = [
        '2026-11-05' => ['status' => 'paid', 'paid_at' => '2026-11-05'],
    ];

    $novDates = wallos_get_calendar_occurrences_for_entity(
        $manualIncome,
        'income',
        new DateTime('2026-11-01'),
        new DateTime('2026-11-30'),
        $historyMap
    );
    assert_same(['2026-11-05'], $novDates, 'manual income shows recorded November payment in historical view');

    $closedSub = [
        'id' => 15,
        'cycle' => 3,
        'frequency' => 1,
        'auto_renew' => 1,
        'next_payment' => '2026-10-15',
        'start_date' => '2026-08-15',
        'cancellation_date' => '2026-10-20',
        'inactive' => 1,
    ];

    $octDates = wallos_get_calendar_occurrences_for_entity(
        $closedSub,
        'subscription',
        new DateTime('2026-10-01'),
        new DateTime('2026-10-31'),
        []
    );
    assert_same(['2026-10-15'], $octDates, 'closed auto-renew subscription still appears in October up to cancellation_date');

    $novClosedDates = wallos_get_calendar_occurrences_for_entity(
        $closedSub,
        'subscription',
        new DateTime('2026-11-01'),
        new DateTime('2026-11-30'),
        []
    );
    assert_same([], $novClosedDates, 'closed subscription does not appear after cancellation_date');
});

wallos_test('recent cycles helper builds 6 chronological cycles with independent statuses', function () {
    $subscription = [
        'id' => 30,
        'cycle' => 3,
        'frequency' => 1,
        'auto_renew' => 1,
        'next_payment' => '2026-12-15',
        'start_date' => '2026-01-15',
        'inactive' => 0,
    ];
    $history = [
        '2026-12-15' => ['status' => 'paid', 'paid_at' => '2026-12-02'],
        '2026-11-15' => ['status' => 'unpaid', 'paid_at' => null],
    ];

    $cycles = wallos_get_recent_cycles($subscription, 'subscription', $history, 6, '2026-12-02', '2026-12-15');
    assert_same(6, count($cycles), 'returns 6 nearby cycles');

    $byDate = [];
    foreach ($cycles as $item) {
        $byDate[$item['due_date']] = $item;
    }

    assert_same('paid', $byDate['2026-10-15']['status'], 'October auto-renew is paid');
    assert_same('overdue', $byDate['2026-11-15']['status'], 'November explicitly unmarked is overdue');
    assert_same('paid', $byDate['2026-12-15']['status'], 'December marked early is paid');
    assert_true($byDate['2026-12-15']['is_current'], 'December is flagged as current focus');
    assert_same('pending', $byDate['2027-01-15']['status'], 'January remains pending');
});

wallos_test('calendar allows past months and renders per-occurrence status controls', function () {
    $source = file_get_contents(WALLOS_ROOT . '/calendar.php');
    assert_not_contains('Don\'t allow viewing past months', $source, 'past-month clamp comment removed');
    assert_not_contains('$selectedTimestamp < $currentTimestamp', $source, 'past-month clamp condition removed');
    assert_contains('wallos_get_payment_history_map', $source, 'calendar loads payment_history map');
    assert_contains('toggleCalendarOccurrenceStatus', $source, 'calendar exposes 1-click occurrence toggle');
    assert_contains('calendar-filters', $source, 'calendar renders filter chips');
    assert_contains('calendar-month-picker', $source, 'calendar renders month/year picker');
    assert_contains('paid_this_month', $source, 'calendar displays paid total');
});
