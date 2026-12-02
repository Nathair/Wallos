<?php
require_once '../../includes/connect_endpoint.php';
require_once '../../includes/validate_endpoint.php';
require_once '../../includes/payment_history.php';

$postData = file_get_contents("php://input");
$data = json_decode($postData, true);

$subscriptionId = $data["id"] ?? null;
if (!$subscriptionId) {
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

$query = "SELECT * FROM subscriptions WHERE id = :id AND user_id = :user_id";
$stmt = $db->prepare($query);
$stmt->bindValue(':id', $subscriptionId, SQLITE3_INTEGER);
$stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
$result = $stmt->execute();
$subscription = $result->fetchArray(SQLITE3_ASSOC);

if ($subscription === false) {
    die(json_encode([
        "success" => false,
        "message" => translate("error", $i18n)
    ]));
}

$today = (new DateTime())->format('Y-m-d');
$nextPayment = trim((string) ($subscription['next_payment'] ?? ''));
$targetDueDate = ($requestedDueDate !== null && $requestedDueDate !== '') ? $requestedDueDate : $nextPayment;

$historySaved = true;
if ($targetDueDate !== '' && wallos_valid_payment_date($targetDueDate)) {
    $historySaved = wallos_set_occurrence_status($db, $userId, 'subscription', (int) $subscriptionId, $targetDueDate, 'unpaid', null);
}

$parentUpdated = true;
if ($targetDueDate === '' || $targetDueDate === $nextPayment) {
    $updateQuery = "UPDATE subscriptions SET paid_at = NULL WHERE id = :id AND user_id = :userId";
    $updateStmt = $db->prepare($updateQuery);
    $updateStmt->bindValue(':id', $subscriptionId, SQLITE3_INTEGER);
    $updateStmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $parentUpdated = $updateStmt->execute() !== false;
}

if ($historySaved && $parentUpdated) {
    $newStatus = ($targetDueDate !== '' && $targetDueDate < $today) ? 'overdue' : 'pending';
    echo json_encode([
        "success" => true,
        "message" => translate('success', $i18n),
        "id" => $subscriptionId,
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
