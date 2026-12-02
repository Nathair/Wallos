<?php
require_once '../../includes/connect_endpoint.php';
require_once '../../includes/validate_endpoint.php';
require_once '../../includes/payment_history.php';

$postData = file_get_contents("php://input");
$data = json_decode($postData, true);

$incomeId = $data["id"] ?? null;
if (!$incomeId) {
    die(json_encode([
        "success" => false,
        "message" => translate("error", $i18n)
    ]));
}

$requestedDueDate = isset($data["due_date"]) && is_string($data["due_date"]) ? trim($data["due_date"]) : null;
if ($requestedDueDate !== null && $requestedDueDate !== '' && !wallos_valid_payment_date($requestedDueDate)) {
    http_response_code(400);
    die(json_encode([
        "success" => false,
        "message" => translate("error", $i18n)
    ]));
}

$query = "SELECT * FROM incomes WHERE id = :id AND user_id = :user_id";
$stmt = $db->prepare($query);
$stmt->bindValue(':id', $incomeId, SQLITE3_INTEGER);
$stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
$result = $stmt->execute();
$income = $result->fetchArray(SQLITE3_ASSOC);

if ($income === false) {
    die(json_encode([
        "success" => false,
        "message" => translate("error", $i18n)
    ]));
}

$today = (new DateTime())->format('Y-m-d');
$nextPayment = trim((string) ($income['next_payment'] ?? ''));
$targetDueDate = ($requestedDueDate !== null && $requestedDueDate !== '') ? $requestedDueDate : $nextPayment;

$historySaved = true;
if ($targetDueDate !== '' && wallos_valid_payment_date($targetDueDate)) {
    $historySaved = wallos_set_occurrence_status($db, $userId, 'income', (int) $incomeId, $targetDueDate, 'unpaid', null);
}

$parentUpdated = true;
if ($targetDueDate === '' || $targetDueDate === $nextPayment) {
    // If a one-time income had auto-credit enabled and its date has arrived,
    // unmarking it also switches auto_renew off so it genuinely stays pending.
    if ((int) $income['cycle'] === 5 && (int) $income['auto_renew'] === 1) {
        $updateQuery = "UPDATE incomes SET paid_at = NULL, auto_renew = 0 WHERE id = :id AND user_id = :userId";
    } else {
        $updateQuery = "UPDATE incomes SET paid_at = NULL WHERE id = :id AND user_id = :userId";
    }

    $updateStmt = $db->prepare($updateQuery);
    $updateStmt->bindValue(':id', $incomeId, SQLITE3_INTEGER);
    $updateStmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $parentUpdated = $updateStmt->execute() !== false;
}

if ($historySaved && $parentUpdated) {
    $newStatus = ($targetDueDate !== '' && $targetDueDate < $today) ? 'overdue' : 'pending';
    echo json_encode([
        "success" => true,
        "message" => translate('success', $i18n),
        "id" => $incomeId,
        "due_date" => $targetDueDate,
        "status" => $newStatus,
        "paid_at" => null
    ]);
} else {
    die(json_encode([
        "success" => false,
        "message" => translate("error", $i18n)
    ]));
}
