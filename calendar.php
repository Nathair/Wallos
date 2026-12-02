<?php
require_once 'includes/header.php';
require_once 'includes/currency_rates.php';
require_once 'includes/payment_history.php';

function getPriceConverted($price, $currency, $database, $userId)
{
  return wallos_convert_price($price, $currency, $database, $userId);
}

function formatCalendarPrice($price, $currencyId, $currencies)
{
  if (!isset($currencies[$currencyId])) {
    return number_format((float) $price, 2);
  }

  $currency = $currencies[$currencyId];
  $formattedPrice = CurrencyFormatter::format($price, $currency['code']);
  if ($currency['symbol'] != "" && strstr($formattedPrice, $currency['code'])) {
    $formattedPrice = str_replace($currency['code'], $currency['symbol'], $formattedPrice);
  }

  return $formattedPrice;
}

// Get budget from user table
$query = "SELECT budget FROM user WHERE id = :userId";
$stmt = $db->prepare($query);
$stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$result = $stmt->execute();
$row = $result->fetchArray(SQLITE3_ASSOC);
$budget = $row['budget'] ?? 0;

$currentMonth = date('m');
$currentYear = date('Y');
$minCalendarYear = (int) $currentYear - 10;
$maxCalendarYear = (int) $currentYear + 10;
$sameAsCurrent = false;

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['month']) && isset($_GET['year'])) {
  $parsedMonth = (int) $_GET['month'];
  $parsedYear = (int) $_GET['year'];

  if ($parsedMonth < 1 || $parsedMonth > 12) {
    $parsedMonth = (int) $currentMonth;
  }
  if ($parsedYear < $minCalendarYear) {
    $parsedYear = $minCalendarYear;
  } elseif ($parsedYear > $maxCalendarYear) {
    $parsedYear = $maxCalendarYear;
  }

  $calendarMonth = str_pad((string) $parsedMonth, 2, '0', STR_PAD_LEFT);
  $calendarYear = (string) $parsedYear;

  if ($calendarMonth == $currentMonth && $calendarYear == $currentYear) {
    $sameAsCurrent = true;
  }
} else {
  $calendarMonth = $currentMonth;
  $calendarYear = $currentYear;
  $sameAsCurrent = true;
}

$isAtMinMonth = ((int) $calendarYear === $minCalendarYear && (int) $calendarMonth === 1);
$isAtMaxMonth = ((int) $calendarYear === $maxCalendarYear && (int) $calendarMonth === 12);

// When the user has opted into a pay period, the page is framed by that period
// instead of the calendar month: a month grid would keep answering the question
// they said was the wrong one.
require_once 'includes/budget_period_calculations.php';
$useCustomPeriod = !empty($userData['use_custom_period']);
$budgetPeriodType = sanitizeBudgetPeriodType($userData['budget_period_type'] ?? 'monthly');
$budgetPeriodAnchorDate = sanitizeBudgetAnchorDate($userData['budget_period_anchor_date'] ?? getDefaultBudgetAnchorDate());
$budgetPeriodSecondDay = sanitizeBudgetSecondDay($userData['budget_period_second_day'] ?? 16);

$todayDate = new DateTime('today');
$todayString = $todayDate->format('Y-m-d');
$currentPeriod = getActiveBudgetPeriod($todayDate, $budgetPeriodType, $budgetPeriodAnchorDate, $budgetPeriodSecondDay);
$periodView = $useCustomPeriod
  && ($currentPeriod['start']->format('Y-m-d') !== $todayDate->format('Y-m-01')
    || $currentPeriod['end']->format('Y-m-d') !== $todayDate->format('Y-m-t'));

$periodOffset = 0;
if ($periodView) {
  $periodOffset = isset($_GET['period']) ? (int) $_GET['period'] : 0;
  $periodOffset = max(-120, min(120, $periodOffset));

  $displayedPeriod = $currentPeriod;
  for ($step = 0; $step < abs($periodOffset); $step++) {
    $pivot = $periodOffset > 0
      ? (clone $displayedPeriod['end'])->modify('+1 day')
      : (clone $displayedPeriod['start'])->modify('-1 day');
    $displayedPeriod = getActiveBudgetPeriod($pivot, $budgetPeriodType, $budgetPeriodAnchorDate, $budgetPeriodSecondDay);
  }

  $periodStart = $displayedPeriod['start'];
  $periodEnd = $displayedPeriod['end'];
  $periodLabel = $displayedPeriod['label'];
  $periodHeading = $periodStart->format('Y') === $periodEnd->format('Y')
    ? $periodLabel . ', ' . $periodStart->format('Y')
    : $periodLabel;
  $sameAsCurrent = $periodOffset === 0;
}

$currenciesInUse = [];
$numberOfSubscriptionsToPayThisMonth = 0;
$totalCostThisMonth = 0;
$paidCostThisMonth = 0;
$amountDueThisMonth = 0;
$numberOfIncomesThisMonth = 0;
$totalIncomeThisMonth = 0;
$receivedIncomeThisMonth = 0;
$expectedIncomeThisMonth = 0;

$query = "SELECT * FROM subscriptions WHERE user_id = :user_id";
$stmt = $db->prepare($query);
$stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
$result = $stmt->execute();
$subscriptions = [];
while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
  $subscriptions[] = $row;
  if ((int) $row['inactive'] === 0) {
    $currenciesInUse[] = $row['currency_id'];
  }
}

$incomes = [];
if ($db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='incomes'") > 0) {
  $incAllStmt = $db->prepare("SELECT * FROM incomes WHERE user_id = :user_id");
  $incAllStmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
  $incAllRes = $incAllStmt->execute();
  while ($incAllRes && ($row = $incAllRes->fetchArray(SQLITE3_ASSOC))) {
    $incomes[] = $row;
    if ((int) $row['inactive'] === 0) {
      $currenciesInUse[] = $row['currency_id'];
    }
  }
}

$currenciesInUse = array_unique($currenciesInUse);
$usesMultipleCurrencies = count($currenciesInUse) > 1;

$showCantConverErrorMessage = false;
if ($usesMultipleCurrencies) {
  $query = "SELECT api_key FROM fixer WHERE user_id = :userId";
  $stmt = $db->prepare($query);
  $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
  $result = $stmt->execute();
  if ($result->fetchArray(SQLITE3_ASSOC) === false) {
    $showCantConverErrorMessage = true;
  }
}

// Get code of main currency to display on statistics
$query = "SELECT c.code
          FROM currencies c
          INNER JOIN user u ON c.id = u.main_currency
          WHERE u.id = :userId";
$stmt = $db->prepare($query);
$stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$result = $stmt->execute();
$row = $result->fetchArray(SQLITE3_ASSOC);
$code = $row['code'];

$calendarCurrencies = [];
$stmt = $db->prepare("SELECT id, code, symbol FROM currencies WHERE user_id = :userId");
$stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$result = $stmt->execute();
while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
  $calendarCurrencies[$row['id']] = $row;
}

$weekStartsSunday = !empty($settings['week_starts_sunday']);
$weekDays = [
  ['key' => 'mon', 'offset' => 0],
  ['key' => 'tue', 'offset' => 1],
  ['key' => 'wed', 'offset' => 2],
  ['key' => 'thu', 'offset' => 3],
  ['key' => 'fri', 'offset' => 4],
  ['key' => 'sat', 'offset' => 5],
  ['key' => 'sun', 'offset' => 6],
];

if ($weekStartsSunday) {
  $weekDays = [
    ['key' => 'sun', 'offset' => 6],
    ['key' => 'mon', 'offset' => 0],
    ['key' => 'tue', 'offset' => 1],
    ['key' => 'wed', 'offset' => 2],
    ['key' => 'thu', 'offset' => 3],
    ['key' => 'fri', 'offset' => 4],
    ['key' => 'sat', 'offset' => 5],
  ];
}

// Compute displayed grid range before rendering header/filters so counts are ready.
if ($periodView) {
  $rangeStart = clone $periodStart;
  $rangeEnd = clone $periodEnd;
} else {
  $rangeStart = new DateTime(sprintf('%04d-%02d-01', (int) $calendarYear, (int) $calendarMonth));
  $rangeEnd = (clone $rangeStart)->modify('last day of this month');
}

$firstDayOfWeek = (int) $rangeStart->format('N') - 1;
if ($weekStartsSunday) {
  $firstDayOfWeek = ($firstDayOfWeek + 1) % 7;
}

$historyMap = wallos_get_payment_history_map($db, $userId, $rangeStart, $rangeEnd);
$subHistoryMap = $historyMap['subscription'] ?? [];
$incHistoryMap = $historyMap['income'] ?? [];

$paymentsByDate = [];
$calendarExpenseEventsCount = 0;
$calendarIncomeEventsCount = 0;
$calendarUnpaidEventsCount = 0;

// Occurrences come from getSubscriptionOccurrencesInRange() via the shared
// payment_history helper so month-end dates and historical records stay exact.
foreach ($subscriptions as $subscription) {
  $entityId = (int) $subscription['id'];
  $entityHistory = $subHistoryMap[$entityId] ?? [];
  $occurrenceDates = wallos_get_calendar_occurrences_for_entity($subscription, 'subscription', $rangeStart, $rangeEnd, $entityHistory);

  foreach ($occurrenceDates as $dateStr) {
    $historyRecord = $entityHistory[$dateStr] ?? null;
    $status = wallos_resolve_occurrence_status($subscription, 'subscription', $dateStr, $historyRecord, $todayString);

    $eventItem = $subscription;
    $eventItem['occurrence_date'] = $dateStr;
    $eventItem['occurrence_status'] = $status;
    $eventItem['occurrence_paid_at'] = (is_array($historyRecord) && ($historyRecord['status'] ?? '') === 'paid')
      ? ($historyRecord['paid_at'] ?? null)
      : null;

    $paymentsByDate[$dateStr][] = $eventItem;
    $convertedPrice = getPriceConverted($subscription['price'], $subscription['currency_id'], $db, $userId);
    $totalCostThisMonth += $convertedPrice;
    $numberOfSubscriptionsToPayThisMonth++;
    $calendarExpenseEventsCount++;
    if ($status === 'paid') {
      $paidCostThisMonth += $convertedPrice;
    } else {
      $amountDueThisMonth += $convertedPrice;
      $calendarUnpaidEventsCount++;
    }
  }
}

require_once 'includes/upcoming_incomes.php';
$incomesByDate = [];
foreach ($incomes as $income) {
  $entityId = (int) $income['id'];
  $entityHistory = $incHistoryMap[$entityId] ?? [];
  $occurrenceDates = wallos_get_calendar_occurrences_for_entity($income, 'income', $rangeStart, $rangeEnd, $entityHistory);

  foreach ($occurrenceDates as $dateStr) {
    $historyRecord = $entityHistory[$dateStr] ?? null;
    $status = wallos_resolve_occurrence_status($income, 'income', $dateStr, $historyRecord, $todayString);

    $eventItem = $income;
    $eventItem['occurrence_date'] = $dateStr;
    $eventItem['occurrence_status'] = $status;
    $eventItem['occurrence_paid_at'] = (is_array($historyRecord) && ($historyRecord['status'] ?? '') === 'paid')
      ? ($historyRecord['paid_at'] ?? null)
      : null;

    $incomesByDate[$dateStr][] = $eventItem;
    $convertedIncome = getPriceConverted($income['price'], $income['currency_id'], $db, $userId);
    $totalIncomeThisMonth += $convertedIncome;
    $numberOfIncomesThisMonth++;
    $calendarIncomeEventsCount++;
    if ($status === 'paid') {
      $receivedIncomeThisMonth += $convertedIncome;
    } else {
      $expectedIncomeThisMonth += $convertedIncome;
      $calendarUnpaidEventsCount++;
    }
  }
}

$calendarTotalEventsCount = $calendarExpenseEventsCount + $calendarIncomeEventsCount;

if (!empty($userData['budget_from_income']) && $totalIncomeThisMonth > 0) {
  $budget = $totalIncomeThisMonth;
}

$rangeSpansMonths = $rangeStart->format('Y-m') !== $rangeEnd->format('Y-m');
$shortMonthFormatter = null;
if ($rangeSpansMonths) {
  try {
    $shortMonthFormatter = new IntlDateFormatter($lang, IntlDateFormatter::SHORT, IntlDateFormatter::NONE, null, null, 'MMM');
  } catch (Throwable $e) {
    $shortMonthFormatter = new IntlDateFormatter('en', IntlDateFormatter::SHORT, IntlDateFormatter::NONE, null, null, 'MMM');
  }
}
?>

<section class="contain">
  <?php
  if ($showCantConverErrorMessage) {
    ?>
    <div class="error-box">
      <div class="error-message">
        <i class="fa-solid fa-exclamation-circle"></i>
        <?= translate('cant_convert_currency', $i18n) ?>
      </div>
    </div>
    <?php
  }
  ?>
  <div class="split-header">
    <div class="calendar-title">
      <?php if ($periodView) { ?>
        <h2><?= htmlspecialchars($periodHeading, ENT_QUOTES, 'UTF-8') ?></h2>
        <div class="calendar-nav">
          <button class="button secondary-button" id="prev" onclick="prevPeriod(<?= $periodOffset ?>)">
            <i class="fa-solid fa-chevron-left"></i>
          </button>
          <button class="button secondary-button" id="next" onclick="nextPeriod(<?= $periodOffset ?>)">
            <i class="fa-solid fa-chevron-right"></i>
          </button>
          <?php if (!$sameAsCurrent) { ?>
            <button class="button secondary-button" onClick="currentPeriod()" title="<?= translate('reset', $i18n) ?>">
              <i class="fa-solid fa-calendar-day"></i>
            </button>
          <?php } ?>
        </div>
      <?php } else { ?>
        <div class="calendar-month-picker-wrap">
          <button type="button" class="calendar-heading-btn" id="calendar-month-picker-btn"
            onclick="toggleCalendarMonthPicker(event)" aria-expanded="false" aria-haspopup="true"
            title="<?= translate('select_month_year', $i18n) ?>">
            <h2><?= translate('month-' . $calendarMonth, $i18n) ?> <?= $calendarYear ?></h2>
            <i class="fa-solid fa-caret-down calendar-heading-caret"></i>
          </button>
          <div class="calendar-month-picker" id="calendar-month-picker" role="dialog"
            aria-label="<?= translate('select_month_year', $i18n) ?>">
            <div class="calendar-month-picker-fields">
              <select id="picker-month" aria-label="<?= translate('month', $i18n) ?>">
                <?php for ($m = 1; $m <= 12; $m++) {
                  $mKey = str_pad((string) $m, 2, '0', STR_PAD_LEFT);
                  ?>
                  <option value="<?= $m ?>" <?= (int) $calendarMonth === $m ? 'selected' : '' ?>>
                    <?= translate('month-' . $mKey, $i18n) ?>
                  </option>
                <?php } ?>
              </select>
              <select id="picker-year" aria-label="<?= translate('year', $i18n) ?>">
                <?php for ($y = $minCalendarYear; $y <= $maxCalendarYear; $y++) { ?>
                  <option value="<?= $y ?>" <?= (int) $calendarYear === $y ? 'selected' : '' ?>>
                    <?= $y ?>
                  </option>
                <?php } ?>
              </select>
            </div>
            <div class="calendar-month-picker-actions">
              <button type="button" class="button secondary-button tiny" onclick="currentMoth()">
                <?= translate('current_month', $i18n) ?>
              </button>
              <button type="button" class="button tiny" onclick="goToSelectedMonthYear()">
                <?= translate('go_to_date', $i18n) ?>
              </button>
            </div>
          </div>
        </div>
        <div class="calendar-nav">
          <button class="button secondary-button" id="prev"
            onclick="prevMonth(<?= (int) $calendarMonth ?>, <?= (int) $calendarYear ?>)" <?= $isAtMinMonth ? 'disabled' : '' ?>>
            <i class="fa-solid fa-chevron-left"></i>
          </button>
          <button class="button secondary-button" id="next"
            onclick="nextMonth(<?= (int) $calendarMonth ?>, <?= (int) $calendarYear ?>)" <?= $isAtMaxMonth ? 'disabled' : '' ?>>
            <i class="fa-solid fa-chevron-right"></i>
          </button>
          <?php
          if (!$sameAsCurrent) {
            ?>
            <button class="button secondary-button" onClick="currentMoth()" title="<?= translate('current_month', $i18n) ?>">
              <i class="fa-solid fa-calendar-day"></i>
            </button>
            <?php
          }
          ?>
        </div>
      <?php } ?>
    </div>
    <button class="button secondary-button export-ical" onClick="showExportPopup()"
      title="<?= translate('export_icalendar', $i18n) ?>" aria-label="<?= translate('export_icalendar', $i18n) ?>">
      <?php require_once 'images/siteicons/svg/export_ical.php'; ?>
    </button>
    <div id="subscriptions_calendar" class="subscription-modal">
      <div class="modal-header">
        <h3><?= translate('export_icalendar', $i18n) ?></h3>
        <span class="fa-solid fa-xmark close-modal" onclick="closePopup()"></span>
      </div>
      <div class="form-group-inline">
        <input id="iCalendarUrl" type="text" value="" readonly>
        <input type="hidden" id="apiKey" value="<?= $userData['api_key'] ?>">
        <button onclick="copyToClipboard()" class="button tiny"> <?= translate('copy_to_clipboard', $i18n) ?> </button>
      </div>
    </div>
  </div>

  <div class="calendar-filters" id="calendar-filters" role="tablist" aria-label="<?= translate('filter', $i18n) ?>">
    <button type="button" class="calendar-filter-chip active" data-filter="all" onclick="setCalendarFilter('all')">
      <?= translate('filter_all', $i18n) ?>
      <span class="calendar-filter-count"><?= $calendarTotalEventsCount ?></span>
    </button>
    <button type="button" class="calendar-filter-chip" data-filter="expenses" onclick="setCalendarFilter('expenses')">
      <?= translate('filter_expenses', $i18n) ?>
      <span class="calendar-filter-count"><?= $calendarExpenseEventsCount ?></span>
    </button>
    <?php if (!empty($incomes)) { ?>
      <button type="button" class="calendar-filter-chip" data-filter="incomes" onclick="setCalendarFilter('incomes')">
        <?= translate('filter_incomes', $i18n) ?>
        <span class="calendar-filter-count"><?= $calendarIncomeEventsCount ?></span>
      </button>
    <?php } ?>
    <button type="button" class="calendar-filter-chip<?= $calendarUnpaidEventsCount > 0 ? ' has-pending' : '' ?>"
      data-filter="unpaid" onclick="setCalendarFilter('unpaid')">
      <?= translate('filter_unpaid', $i18n) ?>
      <span class="calendar-filter-count"><?= $calendarUnpaidEventsCount ?></span>
    </button>
  </div>

  <div>
    <div class="calendar">
      <div class="calendar-header">
        <?php foreach ($weekDays as $weekDay) { ?>
          <div class="calendar-cell"><?= translate($weekDay['key'], $i18n) ?></div>
        <?php } ?>
      </div>
      <div class="calendar-body">
        <div class="week calendar-row">
          <?php
          $dayOfWeek = 0;
          for ($i = 0; $i < $firstDayOfWeek; $i++) {
            echo '<div class="calendar-cell empty"></div>';
            $dayOfWeek++;
          }

          $cursor = clone $rangeStart;
          $isFirstCell = true;
          while ($cursor <= $rangeEnd) {
            if ($dayOfWeek > 0 && $dayOfWeek % 7 == 0) {
              echo '</div><div class="week calendar-row">';
            }
            $dateKey = $cursor->format('Y-m-d');
            $dayNumber = (int) $cursor->format('j');
            $isToday = $dateKey === $todayString;
            $monthMarker = ($shortMonthFormatter !== null && ($isFirstCell || $dayNumber === 1))
              ? $shortMonthFormatter->format($cursor)
              : null;
            ?>
            <div class="calendar-cell<?= $isToday ? ' today' : '' ?>">
              <span class="day">
                <?php if ($monthMarker !== null) { ?>
                  <span class="day-month"><?= htmlspecialchars($monthMarker, ENT_QUOTES, 'UTF-8') ?></span>
                <?php } ?>
                <?= $dayNumber ?>
              </span>
              <?php if (!empty($paymentsByDate[$dateKey]) || !empty($incomesByDate[$dateKey])) { ?>
                <div class="calendar-cell-content">
                  <?php foreach (($incomesByDate[$dateKey] ?? []) as $incomeEvent) {
                    $status = $incomeEvent['occurrence_status'];
                    $statusClass = 'is-' . $status;
                    $isArchived = !empty($incomeEvent['inactive']);
                    $toggleTitle = $status === 'paid'
                      ? translate('click_to_unmark_received', $i18n)
                      : translate('click_to_mark_received', $i18n);
                    $statusLabel = $status === 'paid'
                      ? translate('received', $i18n)
                      : ($status === 'overdue' ? translate('overdue', $i18n) : translate('pending', $i18n));
                    ?>
                    <div class="calendar-event income-event <?= $statusClass ?><?= $isArchived ? ' is-archived' : '' ?>"
                      data-entity-type="income"
                      data-entity-id="<?= (int) $incomeEvent['id'] ?>"
                      data-due-date="<?= $dateKey ?>"
                      data-status="<?= $status ?>"
                      onClick="showIncomeDetails(event, <?= (int) $incomeEvent['id'] ?>, '<?= $dateKey ?>')"
                      title="<?= htmlspecialchars($incomeEvent['name']) ?> · <?= htmlspecialchars($statusLabel) ?><?= $isArchived ? ' (' . htmlspecialchars(translate('archived_item', $i18n)) . ')' : '' ?>">
                      <span class="calendar-event-title">
                        <button type="button" class="calendar-event-status-toggle <?= $statusClass ?>"
                          onClick="toggleCalendarOccurrenceStatus(event, 'income', <?= (int) $incomeEvent['id'] ?>, '<?= $dateKey ?>', '<?= $status ?>')"
                          title="<?= htmlspecialchars($toggleTitle, ENT_QUOTES, 'UTF-8') ?>"
                          aria-label="<?= htmlspecialchars($toggleTitle, ENT_QUOTES, 'UTF-8') ?>">
                          <?php if ($status === 'paid') { ?>
                            <i class="fa-solid fa-check"></i>
                          <?php } elseif ($status === 'overdue') { ?>
                            <i class="fa-solid fa-exclamation"></i>
                          <?php } else { ?>
                            <i class="fa-regular fa-circle"></i>
                          <?php } ?>
                        </button>
                        <span class="calendar-event-name"><?= htmlspecialchars($incomeEvent['name']) ?></span>
                      </span>
                      <span class="calendar-event-price">+<?= formatCalendarPrice($incomeEvent['price'], $incomeEvent['currency_id'], $calendarCurrencies) ?></span>
                    </div>
                  <?php } ?>
                  <?php foreach (($paymentsByDate[$dateKey] ?? []) as $payment) {
                    $status = $payment['occurrence_status'];
                    $statusClass = 'is-' . $status;
                    $isArchived = !empty($payment['inactive']);
                    $toggleTitle = $status === 'paid'
                      ? translate('click_to_unmark_paid', $i18n)
                      : translate('click_to_mark_paid', $i18n);
                    $statusLabel = $status === 'paid'
                      ? translate('paid', $i18n)
                      : ($status === 'overdue' ? translate('overdue', $i18n) : translate('pending', $i18n));
                    ?>
                    <div class="calendar-event <?= $statusClass ?><?= $isArchived ? ' is-archived' : '' ?>"
                      data-entity-type="subscription"
                      data-entity-id="<?= (int) $payment['id'] ?>"
                      data-due-date="<?= $dateKey ?>"
                      data-status="<?= $status ?>"
                      onClick="showSubscriptionDetails(event, <?= (int) $payment['id'] ?>, '<?= $dateKey ?>')"
                      title="<?= htmlspecialchars($payment['name']) ?> · <?= htmlspecialchars($statusLabel) ?><?= $isArchived ? ' (' . htmlspecialchars(translate('archived_item', $i18n)) . ')' : '' ?>">
                      <span class="calendar-event-title">
                        <button type="button" class="calendar-event-status-toggle <?= $statusClass ?>"
                          onClick="toggleCalendarOccurrenceStatus(event, 'subscription', <?= (int) $payment['id'] ?>, '<?= $dateKey ?>', '<?= $status ?>')"
                          title="<?= htmlspecialchars($toggleTitle, ENT_QUOTES, 'UTF-8') ?>"
                          aria-label="<?= htmlspecialchars($toggleTitle, ENT_QUOTES, 'UTF-8') ?>">
                          <?php if ($status === 'paid') { ?>
                            <i class="fa-solid fa-check"></i>
                          <?php } elseif ($status === 'overdue') { ?>
                            <i class="fa-solid fa-exclamation"></i>
                          <?php } else { ?>
                            <i class="fa-regular fa-circle"></i>
                          <?php } ?>
                        </button>
                        <span class="calendar-event-name"><?= htmlspecialchars($payment['name']) ?></span>
                      </span>
                      <span class="calendar-event-price"><?= formatCalendarPrice($payment['price'], $payment['currency_id'], $calendarCurrencies) ?></span>
                    </div>
                  <?php } ?>
                </div>
              <?php } ?>
            </div>
            <?php
            $isFirstCell = false;
            $dayOfWeek++;
            $cursor->modify('+1 day');
          }
          while ($dayOfWeek % 7 != 0) {
            echo '<div class="calendar-cell empty"></div>';
            $dayOfWeek++;
          }
          ?>
        </div>
      </div>
    </div>

    <?php
      if ($budget > 0 && $totalCostThisMonth > $budget) {
        $overBudgetAmount = $totalCostThisMonth - $budget;
        $overBudgetAmount = CurrencyFormatter::format($overBudgetAmount, $code);
        ?>
          <div class="over-budget">
            <i class="fa-solid fa-triangle-exclamation"></i>
            <span><?= translate('over_budget_warning', $i18n) ?> <strong>(<?= $overBudgetAmount ?>)</strong></span>
          </div>
        <?php
      }
    ?>

    <div class="calendar-monthly-stats">
      <div class="calendar-monthly-stats-header">
        <h3><?= translate("stats", $i18n) ?></h3>
        <?php if ($periodView) { ?>
          <span class="period-range"><?= htmlspecialchars($periodLabel, ENT_QUOTES, 'UTF-8') ?></span>
        <?php } ?>
      </div>
      <div class="statistics">
        <div class="statistic">
          <span><?= $numberOfSubscriptionsToPayThisMonth ?></span>
          <div class="title"><?= translate("active_subscriptions", $i18n) ?></div>
        </div>
        <div class="statistic">
          <span><?= CurrencyFormatter::format($totalCostThisMonth, $code) ?></span>
          <div class="title"><?= translate("total_cost", $i18n) ?></div>
        </div>
        <div class="statistic">
          <span class="paid-value"><?= CurrencyFormatter::format($paidCostThisMonth, $code) ?></span>
          <div class="title"><?= translate("paid_this_month", $i18n) ?></div>
        </div>
        <div class="statistic">
          <span><?= CurrencyFormatter::format($amountDueThisMonth, $code) ?></span>
          <div class="title"><?= translate($periodView ? "amount_due_this_period" : "amount_due", $i18n) ?></div>
        </div>
        <?php if (!empty($incomes)) {
          $calendarNetBalance = $totalIncomeThisMonth - $totalCostThisMonth;
          ?>
          <div class="statistic">
            <span class="income-value">+<?= CurrencyFormatter::format($totalIncomeThisMonth, $code) ?></span>
            <div class="title"><?= translate("total_income", $i18n) ?></div>
          </div>
          <div class="statistic">
            <span class="income-value">+<?= CurrencyFormatter::format($receivedIncomeThisMonth, $code) ?></span>
            <div class="title"><?= translate("received_this_month", $i18n) ?></div>
          </div>
          <div class="statistic">
            <span class="income-value">+<?= CurrencyFormatter::format($expectedIncomeThisMonth, $code) ?></span>
            <div class="title"><?= translate("expected_income", $i18n) ?></div>
          </div>
          <div class="statistic">
            <span class="<?= $calendarNetBalance >= 0 ? 'balance-positive' : 'balance-negative' ?>"><?= ($calendarNetBalance >= 0 ? '+' : '-') . CurrencyFormatter::format(abs($calendarNetBalance), $code) ?></span>
            <div class="title"><?= translate("net_balance", $i18n) ?></div>
          </div>
        <?php } ?>
      </div>
    </div>

</section>

<?php require_once 'includes/subscription_details_popup.php'; ?>
<script src="scripts/calendar.js?<?= $version ?>"></script>
<?php
require_once 'includes/footer.php';
?>
