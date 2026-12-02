<?php
// Per-occurrence payment & income receipt history table.
// Stores explicit user actions (paid/unpaid) tied to (entity_type, entity_id, due_date)
// without duplicating prices; parent entity edits remain the single source of truth.
// Self-contained: migrations may run from an isolated sandbox directory without includes/.

$db->exec("CREATE TABLE IF NOT EXISTS payment_history (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    entity_type TEXT NOT NULL CHECK (entity_type IN ('subscription', 'income')),
    entity_id INTEGER NOT NULL,
    due_date TEXT NOT NULL,
    status TEXT NOT NULL CHECK (status IN ('paid', 'unpaid')),
    paid_at TEXT,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(user_id, entity_type, entity_id, due_date)
)");

$db->exec("CREATE INDEX IF NOT EXISTS idx_payment_history_lookup
    ON payment_history(user_id, entity_type, due_date)");

$db->exec("CREATE INDEX IF NOT EXISTS idx_payment_history_entity
    ON payment_history(user_id, entity_type, entity_id)");

$isActiveCyclePaid = static function ($paidAt, $cycle, $frequency, $nextPayment) {
    $paidAt = trim((string) $paidAt);
    $nextPayment = trim((string) $nextPayment);
    if ($paidAt === '' || $nextPayment === '') {
        return false;
    }
    $cycle = (int) $cycle;
    if ($cycle === 5) {
        return true;
    }
    $frequency = max(1, (int) $frequency);
    $cycleDaysMap = [1 => 1, 2 => 7, 3 => 30, 4 => 365];
    if (!isset($cycleDaysMap[$cycle])) {
        return false;
    }
    $paymentCycleDays = $cycleDaysMap[$cycle] * $frequency;
    try {
        $paidDate = new DateTime($paidAt);
        $nextPaymentDate = new DateTime($nextPayment);
        $currentDate = new DateTime((new DateTime('now'))->format('Y-m-d'));
    } catch (Throwable $e) {
        return false;
    }
    if ($currentDate > $nextPaymentDate) {
        $cycleEnd = clone $nextPaymentDate;
        $cycleEnd->modify('+' . $paymentCycleDays . ' days');
        return $paidDate >= $nextPaymentDate && $paidDate <= $cycleEnd;
    }
    $daysUntilNextPayment = $currentDate->diff($nextPaymentDate)->days;
    $cyclesBack = max(1, (int) ceil($daysUntilNextPayment / $paymentCycleDays));
    $cycleStart = clone $nextPaymentDate;
    $cycleStart->modify('-' . ($cyclesBack * $paymentCycleDays) . ' days');
    return $paidDate >= $cycleStart && $paidDate <= $nextPaymentDate;
};

$insertStmt = $db->prepare("INSERT OR IGNORE INTO payment_history
    (user_id, entity_type, entity_id, due_date, status, paid_at)
    VALUES (:user_id, :entity_type, :entity_id, :due_date, 'paid', :paid_at)");

$subHasPaidAt = $db->querySingle("SELECT COUNT(*) FROM pragma_table_info('subscriptions') WHERE name = 'paid_at'") > 0;
if ($subHasPaidAt) {
    $subRows = $db->query("SELECT id, user_id, cycle, frequency, next_payment, paid_at
        FROM subscriptions
        WHERE paid_at IS NOT NULL AND TRIM(paid_at) != ''
          AND next_payment IS NOT NULL AND TRIM(next_payment) != ''");
    while ($subRows && ($row = $subRows->fetchArray(SQLITE3_ASSOC))) {
        if ($isActiveCyclePaid($row['paid_at'], $row['cycle'] ?? 0, $row['frequency'] ?? 1, $row['next_payment'])) {
            $insertStmt->reset();
            $insertStmt->bindValue(':user_id', (int) $row['user_id'], SQLITE3_INTEGER);
            $insertStmt->bindValue(':entity_type', 'subscription', SQLITE3_TEXT);
            $insertStmt->bindValue(':entity_id', (int) $row['id'], SQLITE3_INTEGER);
            $insertStmt->bindValue(':due_date', trim($row['next_payment']), SQLITE3_TEXT);
            $insertStmt->bindValue(':paid_at', trim($row['paid_at']), SQLITE3_TEXT);
            $insertStmt->execute();
        }
    }
}

$incomesExists = $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'incomes'") > 0;
if ($incomesExists) {
    $incHasPaidAt = $db->querySingle("SELECT COUNT(*) FROM pragma_table_info('incomes') WHERE name = 'paid_at'") > 0;
    if ($incHasPaidAt) {
        $incRows = $db->query("SELECT id, user_id, cycle, frequency, next_payment, paid_at
            FROM incomes
            WHERE paid_at IS NOT NULL AND TRIM(paid_at) != ''
              AND next_payment IS NOT NULL AND TRIM(next_payment) != ''");
        while ($incRows && ($row = $incRows->fetchArray(SQLITE3_ASSOC))) {
            if ($isActiveCyclePaid($row['paid_at'], $row['cycle'] ?? 0, $row['frequency'] ?? 1, $row['next_payment'])) {
                $insertStmt->reset();
                $insertStmt->bindValue(':user_id', (int) $row['user_id'], SQLITE3_INTEGER);
                $insertStmt->bindValue(':entity_type', 'income', SQLITE3_TEXT);
                $insertStmt->bindValue(':entity_id', (int) $row['id'], SQLITE3_INTEGER);
                $insertStmt->bindValue(':due_date', trim($row['next_payment']), SQLITE3_TEXT);
                $insertStmt->bindValue(':paid_at', trim($row['paid_at']), SQLITE3_TEXT);
                $insertStmt->execute();
            }
        }
    }
}
