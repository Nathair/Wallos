<?php

require_once __DIR__ . '/inputvalidation.php';
require_once __DIR__ . '/budget_period_calculations.php';
require_once __DIR__ . '/upcoming_payments.php';

if (!function_exists('wallos_payment_history_table_exists')) {
    function wallos_payment_history_table_exists(SQLite3 $db): bool
    {
        return (int) $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'payment_history'") > 0;
    }
}

if (!function_exists('wallos_get_payment_history_map')) {
    /**
     * Load payment history records for a user, optionally bounded by due_date range.
     * Returns ['subscription' => [id => [dueDate => row]], 'income' => [id => [dueDate => row]]].
     *
     * @param SQLite3              $db
     * @param int                  $userId
     * @param DateTime|string|null $rangeStart
     * @param DateTime|string|null $rangeEnd
     * @return array<string, array<int, array<string, array>>>
     */
    function wallos_get_payment_history_map(SQLite3 $db, $userId, $rangeStart = null, $rangeEnd = null): array
    {
        $map = [
            'subscription' => [],
            'income' => [],
        ];

        if (!wallos_payment_history_table_exists($db)) {
            return $map;
        }

        $startStr = $rangeStart instanceof DateTime ? $rangeStart->format('Y-m-d') : (is_string($rangeStart) ? trim($rangeStart) : null);
        $endStr = $rangeEnd instanceof DateTime ? $rangeEnd->format('Y-m-d') : (is_string($rangeEnd) ? trim($rangeEnd) : null);

        if ($startStr !== null && $endStr !== null) {
            $stmt = $db->prepare("SELECT entity_type, entity_id, due_date, status, paid_at
                FROM payment_history
                WHERE user_id = :userId
                  AND due_date >= :rangeStart
                  AND due_date <= :rangeEnd");
            $stmt->bindValue(':userId', (int) $userId, SQLITE3_INTEGER);
            $stmt->bindValue(':rangeStart', $startStr, SQLITE3_TEXT);
            $stmt->bindValue(':rangeEnd', $endStr, SQLITE3_TEXT);
        } else {
            $stmt = $db->prepare("SELECT entity_type, entity_id, due_date, status, paid_at
                FROM payment_history
                WHERE user_id = :userId");
            $stmt->bindValue(':userId', (int) $userId, SQLITE3_INTEGER);
        }

        $result = $stmt->execute();
        while ($result && ($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $type = $row['entity_type'];
            $entityId = (int) $row['entity_id'];
            $dueDate = $row['due_date'];
            if (!isset($map[$type])) {
                $map[$type] = [];
            }
            $map[$type][$entityId][$dueDate] = $row;
        }

        return $map;
    }
}

if (!function_exists('wallos_get_entity_payment_history')) {
    /**
     * Load all payment history records for a single subscription or income, keyed by due_date.
     *
     * @param SQLite3 $db
     * @param int     $userId
     * @param string  $entityType 'subscription' | 'income'
     * @param int     $entityId
     * @return array<string, array>
     */
    function wallos_get_entity_payment_history(SQLite3 $db, $userId, string $entityType, $entityId): array
    {
        if (!in_array($entityType, ['subscription', 'income'], true) || !wallos_payment_history_table_exists($db)) {
            return [];
        }

        $stmt = $db->prepare("SELECT entity_type, entity_id, due_date, status, paid_at
            FROM payment_history
            WHERE user_id = :userId
              AND entity_type = :entityType
              AND entity_id = :entityId
            ORDER BY due_date ASC");
        $stmt->bindValue(':userId', (int) $userId, SQLITE3_INTEGER);
        $stmt->bindValue(':entityType', $entityType, SQLITE3_TEXT);
        $stmt->bindValue(':entityId', (int) $entityId, SQLITE3_INTEGER);

        $rows = [];
        $result = $stmt->execute();
        while ($result && ($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $rows[$row['due_date']] = $row;
        }

        return $rows;
    }
}

if (!function_exists('wallos_set_occurrence_status')) {
    /**
     * Persist explicit paid/unpaid status for a single (entity_type, entity_id, due_date).
     */
    function wallos_set_occurrence_status(SQLite3 $db, $userId, string $entityType, $entityId, string $dueDate, string $status, ?string $paidAt = null): bool
    {
        if (!in_array($entityType, ['subscription', 'income'], true)) {
            return false;
        }
        if (!in_array($status, ['paid', 'unpaid'], true)) {
            return false;
        }
        if (!wallos_valid_payment_date($dueDate)) {
            return false;
        }
        if (!wallos_payment_history_table_exists($db)) {
            return false;
        }

        $stmt = $db->prepare("INSERT OR REPLACE INTO payment_history
            (user_id, entity_type, entity_id, due_date, status, paid_at, updated_at)
            VALUES (:userId, :entityType, :entityId, :dueDate, :status, :paidAt, CURRENT_TIMESTAMP)");
        $stmt->bindValue(':userId', (int) $userId, SQLITE3_INTEGER);
        $stmt->bindValue(':entityType', $entityType, SQLITE3_TEXT);
        $stmt->bindValue(':entityId', (int) $entityId, SQLITE3_INTEGER);
        $stmt->bindValue(':dueDate', $dueDate, SQLITE3_TEXT);
        $stmt->bindValue(':status', $status, SQLITE3_TEXT);
        if ($paidAt !== null && $paidAt !== '') {
            $stmt->bindValue(':paidAt', $paidAt, SQLITE3_TEXT);
        } else {
            $stmt->bindValue(':paidAt', null, SQLITE3_NULL);
        }

        return $stmt->execute() !== false;
    }
}

if (!function_exists('wallos_resolve_occurrence_status')) {
    /**
     * Determine the status of a specific occurrence date: 'paid', 'overdue', or 'pending'.
     *
     * Rules:
     * - Explicit record in payment_history always wins ('paid' -> paid; 'unpaid' -> overdue if < today else pending).
     * - Without an explicit record:
     *   - auto_renew = 1: due_date <= today -> 'paid', due_date > today -> 'pending'.
     *   - auto_renew = 0: legacy paid_at fallback for next_payment only; otherwise < today -> 'overdue', >= today -> 'pending'.
     */
    function wallos_resolve_occurrence_status(array $entity, string $entityType, string $dueDate, ?array $historyRecord = null, ?string $today = null): string
    {
        $today = $today ?: (new DateTime('now'))->format('Y-m-d');
        $dueDate = trim($dueDate);
        $cycle = (int) ($entity['cycle'] ?? 0);
        $frequency = max(1, (int) ($entity['frequency'] ?? 1));
        $autoRenew = isset($entity['auto_renew']) ? (int) $entity['auto_renew'] : 1;

        if (is_array($historyRecord)) {
            $explicitStatus = $historyRecord['status'] ?? '';
            if ($explicitStatus === 'paid') {
                return 'paid';
            }
            if ($explicitStatus === 'unpaid') {
                return $dueDate < $today ? 'overdue' : 'pending';
            }
        }

        if ($autoRenew === 1) {
            return $dueDate <= $today ? 'paid' : 'pending';
        }

        // Legacy fallback when paid_at was set directly on the parent row without payment_history
        $nextPayment = trim((string) ($entity['next_payment'] ?? ''));
        $paidAt = trim((string) ($entity['paid_at'] ?? ''));
        if ($paidAt !== '' && $dueDate !== '' && $dueDate === $nextPayment) {
            if ($cycle === 5) {
                return 'paid';
            }
            if (isPaidThisCycle($paidAt, $cycle, $frequency, $dueDate)) {
                return 'paid';
            }
        }

        return $dueDate < $today ? 'overdue' : 'pending';
    }
}

if (!function_exists('wallos_is_entity_paid_for_next_payment')) {
    /**
     * Check whether an entity is paid/received for its current next_payment cycle,
     * honoring explicit payment_history records first and falling back to paid_at.
     */
    function wallos_is_entity_paid_for_next_payment(array $entity, string $entityType, array $entityHistoryMap = [], ?string $today = null): bool
    {
        $nextPayment = trim((string) ($entity['next_payment'] ?? ''));
        if ($nextPayment !== '' && isset($entityHistoryMap[$nextPayment])) {
            return ($entityHistoryMap[$nextPayment]['status'] ?? '') === 'paid';
        }

        $cycle = (int) ($entity['cycle'] ?? 0);
        $frequency = max(1, (int) ($entity['frequency'] ?? 1));
        $paidAt = $entity['paid_at'] ?? null;
        $autoRenew = isset($entity['auto_renew']) ? (int) $entity['auto_renew'] : 1;

        if ($entityType === 'income') {
            if ($cycle === 5) {
                if (!empty($paidAt)) {
                    return true;
                }
                if ($autoRenew === 1 && $nextPayment !== '') {
                    $today = $today ?: (new DateTime('now'))->format('Y-m-d');
                    return $nextPayment <= $today;
                }
                return false;
            }
            return isPaidThisCycle($paidAt, $cycle, $frequency, $nextPayment);
        }

        if ($cycle === 5) {
            return !empty($paidAt);
        }

        return isPaidThisCycle($paidAt, $cycle, $frequency, $nextPayment);
    }
}

if (!function_exists('wallos_get_calendar_occurrences_for_entity')) {
    /**
     * Return sorted unique due_date strings ('Y-m-d') for a subscription or income inside [rangeStart, rangeEnd].
     *
     * - Active entities: scheduled occurrences starting from start_date + any explicit payment_history dates in range.
     * - Inactive entities: explicit 'paid' payment_history dates in range, plus (if cancellation_date is set and
     *   auto_renew = 1) historical occurrences within [start_date, cancellation_date].
     *
     * @return string[]
     */
    function wallos_get_calendar_occurrences_for_entity(array $entity, string $entityType, DateTime $rangeStart, DateTime $rangeEnd, array $entityHistoryMap = []): array
    {
        $rangeStartDate = createDateAtMidnight($rangeStart);
        $rangeEndDate = createDateAtMidnight($rangeEnd);
        $rangeStartStr = $rangeStartDate->format('Y-m-d');
        $rangeEndStr = $rangeEndDate->format('Y-m-d');

        $isInactive = !empty($entity['inactive']);
        $startDate = !empty($entity['start_date'])
            ? DateTime::createFromFormat('!Y-m-d', trim((string) $entity['start_date']))
            : null;
        $cancelDate = !empty($entity['cancellation_date'])
            ? DateTime::createFromFormat('!Y-m-d', trim((string) $entity['cancellation_date']))
            : null;

        $dates = [];

        if (!$isInactive) {
            foreach (getSubscriptionOccurrencesInRange($entity, $rangeStartDate, $rangeEndDate) as $occurrence) {
                if ($startDate instanceof DateTime && $occurrence < $startDate) {
                    continue;
                }
                $dates[$occurrence->format('Y-m-d')] = true;
            }

            foreach ($entityHistoryMap as $histDate => $histRow) {
                if ($histDate >= $rangeStartStr && $histDate <= $rangeEndStr) {
                    $dates[$histDate] = true;
                }
            }
        } else {
            foreach ($entityHistoryMap as $histDate => $histRow) {
                if (($histRow['status'] ?? '') === 'paid' && $histDate >= $rangeStartStr && $histDate <= $rangeEndStr) {
                    $dates[$histDate] = true;
                }
            }

            if ($cancelDate instanceof DateTime && (int) ($entity['auto_renew'] ?? 0) === 1) {
                $effectiveEnd = $cancelDate < $rangeEndDate ? $cancelDate : $rangeEndDate;
                if ($effectiveEnd >= $rangeStartDate) {
                    foreach (getSubscriptionOccurrencesInRange($entity, $rangeStartDate, $effectiveEnd) as $occurrence) {
                        if ($startDate instanceof DateTime && $occurrence < $startDate) {
                            continue;
                        }
                        $dates[$occurrence->format('Y-m-d')] = true;
                    }
                }
            }
        }

        $result = array_keys($dates);
        sort($result);
        return $result;
    }
}

if (!function_exists('wallos_get_recent_cycles')) {
    /**
     * Build up to $count recent/nearby cycles for the details popup mini-history list.
     *
     * @return array<int, array{due_date: string, status: string, paid_at: ?string, is_current: bool}>
     */
    function wallos_get_recent_cycles(array $entity, string $entityType, array $entityHistoryMap = [], int $count = 6, ?string $today = null, ?string $focusDate = null): array
    {
        $today = $today ?: (new DateTime('now'))->format('Y-m-d');
        $cycle = (int) ($entity['cycle'] ?? 0);
        $nextPaymentStr = trim((string) ($entity['next_payment'] ?? ''));
        $anchorStr = ($focusDate !== null && wallos_valid_payment_date($focusDate)) ? $focusDate : $nextPaymentStr;

        if ($anchorStr === '' || !wallos_valid_payment_date($anchorStr)) {
            return [];
        }

        if ($cycle === 5) {
            $rec = $entityHistoryMap[$nextPaymentStr] ?? null;
            return [[
                'due_date' => $nextPaymentStr,
                'status' => wallos_resolve_occurrence_status($entity, $entityType, $nextPaymentStr, $rec, $today),
                'paid_at' => $rec['paid_at'] ?? (!empty($entity['paid_at']) ? trim((string) $entity['paid_at']) : null),
                'is_current' => true,
            ]];
        }

        $anchorObj = DateTime::createFromFormat('!Y-m-d', $anchorStr);
        $nextPaymentObj = wallos_valid_payment_date($nextPaymentStr)
            ? DateTime::createFromFormat('!Y-m-d', $nextPaymentStr)
            : clone $anchorObj;
        $startDate = !empty($entity['start_date'])
            ? DateTime::createFromFormat('!Y-m-d', trim((string) $entity['start_date']))
            : null;
        $cancelDate = !empty($entity['inactive']) && !empty($entity['cancellation_date'])
            ? DateTime::createFromFormat('!Y-m-d', trim((string) $entity['cancellation_date']))
            : null;

        $dates = [$anchorStr => true];

        // Walk backward up to 4 cycles (respecting start_date)
        $cursor = clone $anchorObj;
        for ($i = 0; $i < 4; $i++) {
            $prev = shiftSubscriptionOccurrence($cursor, $entity, $nextPaymentObj, -1);
            if ($prev === null || $prev >= $cursor) {
                break;
            }
            if ($startDate instanceof DateTime && $prev < $startDate) {
                break;
            }
            $dates[$prev->format('Y-m-d')] = true;
            $cursor = $prev;
        }

        // Walk forward up to 2 cycles (or more if fewer past cycles exist)
        $remaining = max(1, $count - count($dates));
        $cursor = clone $anchorObj;
        for ($i = 0; $i < $remaining; $i++) {
            $next = shiftSubscriptionOccurrence($cursor, $entity, $nextPaymentObj, 1);
            if ($next === null || $next <= $cursor) {
                break;
            }
            if ($cancelDate instanceof DateTime && $next > $cancelDate) {
                break;
            }
            $dates[$next->format('Y-m-d')] = true;
            $cursor = $next;
        }

        $sortedDates = array_keys($dates);
        sort($sortedDates);
        if (count($sortedDates) > $count) {
            // Keep window centered around anchorStr
            $anchorIdx = array_search($anchorStr, $sortedDates, true);
            $startIdx = max(0, min($anchorIdx - 3, count($sortedDates) - $count));
            $sortedDates = array_slice($sortedDates, $startIdx, $count);
        }

        $items = [];
        foreach ($sortedDates as $dateStr) {
            $rec = $entityHistoryMap[$dateStr] ?? null;
            $status = wallos_resolve_occurrence_status($entity, $entityType, $dateStr, $rec, $today);
            $paidAt = null;
            if (is_array($rec) && ($rec['status'] ?? '') === 'paid') {
                $paidAt = $rec['paid_at'] ?? null;
            } elseif ($status === 'paid' && $dateStr === $nextPaymentStr && !empty($entity['paid_at'])) {
                $paidAt = trim((string) $entity['paid_at']);
            }
            $items[] = [
                'due_date' => $dateStr,
                'status' => $status,
                'paid_at' => $paidAt,
                'is_current' => $dateStr === $anchorStr,
            ];
        }

        return $items;
    }
}
