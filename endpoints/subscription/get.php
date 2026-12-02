<?php
require_once '../../includes/connect_endpoint.php';
require_once '../../includes/markdown.php';
require_once '../../includes/subscription_payers.php';
require_once '../../includes/subscription_categories.php';
require_once '../../includes/payment_history.php';

if (isset($_SESSION['loggedin']) && $_SESSION['loggedin'] === true) {
    if (isset($_GET['id']) && $_GET['id'] != "") {
        $subscriptionId = intval($_GET['id']);
        $query = "SELECT * FROM subscriptions WHERE id = :subscriptionId AND user_id = :userId";
        $stmt = $db->prepare($query);
        $stmt->bindParam(':subscriptionId', $subscriptionId, SQLITE3_INTEGER);
        $stmt->bindParam(':userId', $userId, SQLITE3_INTEGER);
        $result = $stmt->execute();

        $subscriptionData = array();

        if ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $subscriptionData['id'] = $subscriptionId;
            $subscriptionData['name'] = htmlspecialchars_decode($row['name'] ?? "");
            $subscriptionData['logo'] = $row['logo'];
            $subscriptionData['logo_text_color'] = $row['logo_text_color'];
            $subscriptionData['logo_variant'] = $row['logo_variant'];
            $subscriptionData['price'] = $row['price'];
            $subscriptionData['currency_id'] = $row['currency_id'];
            $subscriptionData['auto_renew'] = $row['auto_renew'];
            $subscriptionData['start_date'] = $row['start_date'];
            $subscriptionData['next_payment'] = $row['next_payment'];
            $subscriptionData['frequency'] = $row['frequency'];
            $subscriptionData['cycle'] = $row['cycle'];
            $subscriptionData['notes'] = $row['notes'] ?? "";
            $subscriptionData['notes_html'] = render_notes_markdown($row['notes'] ?? "");
            $subscriptionData['payment_method_id'] = $row['payment_method_id'];
            $subscriptionData['payer_user_id'] = $row['payer_user_id'];
            $subscriptionData['payer_user_ids'] = getPayersBySubscription($db, [$row])[$row['id']] ?? [];
            $subscriptionData['category_id'] = $row['category_id'];
            $subscriptionData['category_ids'] = getCategoriesBySubscription($db, [$row])[$row['id']] ?? [];
            $subscriptionData['folder_id'] = $row['folder_id'];
            $subscriptionData['notify'] = $row['notify'];
            $subscriptionData['inactive'] = $row['inactive'];
            $subscriptionData['url'] = htmlspecialchars_decode($row['url'] ?? "");
            $subscriptionData['notify_days_before'] = $row['notify_days_before'];
            $subscriptionData['cancellation_date'] = $row['cancellation_date'];
            $subscriptionData['replacement_subscription_id'] = $row['replacement_subscription_id'];
            $subscriptionData['paid_at'] = $row['paid_at'];

            $requestedDueDate = isset($_GET['due_date']) && is_string($_GET['due_date']) && wallos_valid_payment_date(trim($_GET['due_date']))
                ? trim($_GET['due_date'])
                : null;
            $entityHistory = wallos_get_entity_payment_history($db, $userId, 'subscription', $subscriptionId);
            $nextPaymentStr = trim((string) ($row['next_payment'] ?? ''));
            $occurrenceDate = $requestedDueDate ?? $nextPaymentStr;
            $historyRecord = $entityHistory[$occurrenceDate] ?? null;
            $occurrenceStatus = $occurrenceDate !== ''
                ? wallos_resolve_occurrence_status($row, 'subscription', $occurrenceDate, $historyRecord)
                : 'pending';
            $occurrencePaidAt = null;
            if (is_array($historyRecord) && ($historyRecord['status'] ?? '') === 'paid') {
                $occurrencePaidAt = $historyRecord['paid_at'] ?? null;
            } elseif ($occurrenceStatus === 'paid' && $occurrenceDate === $nextPaymentStr && !empty($row['paid_at'])) {
                $occurrencePaidAt = $row['paid_at'];
            }

            $subscriptionData['paid_this_cycle'] = wallos_is_entity_paid_for_next_payment($row, 'subscription', $entityHistory);
            $subscriptionData['occurrence_date'] = $occurrenceDate;
            $subscriptionData['occurrence_status'] = $occurrenceStatus;
            $subscriptionData['occurrence_paid_at'] = $occurrencePaidAt;
            $subscriptionData['recent_history'] = wallos_get_recent_cycles($row, 'subscription', $entityHistory, 6, null, $occurrenceDate);

            $subscriptionJson = json_encode($subscriptionData);
            header('Content-Type: application/json');
            echo $subscriptionJson;
        } else {
            echo translate('error', $i18n);
        }
    } else {
        echo translate('error', $i18n);
    }
} else {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['error' => translate('session_expired', $i18n)]);
}
$db->close();
?>