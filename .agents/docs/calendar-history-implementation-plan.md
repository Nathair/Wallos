# План реалізації: Історичні місяці календаря, поциклові статуси оплат/приходів та візуальні індикатори

## Опис мети

У поточній реалізації Wallos календар і механіка підтвердження оплат/приходів мають три системні обмеження:
1. **Заблоковано перегляд минулих місяців** у `calendar.php` (`$selectedTimestamp < $currentTimestamp` примусово скидає дату на поточний місяць, а кнопка `#prev` заблокована).
2. **Одне поле `paid_at` на весь запис** у `subscriptions` та `incomes` не прив'язане до конкретної дати циклу — при позначенні платежу «Оплачено» статус некоректно дублюється на сусідні/майбутні місяці в календарі, а історія минулих оплат перезаписується.
3. **Відсутнє візуальне розрізнення статусів на календарі** — події виглядають однаково незалежно від того, чи платіж/прихід уже сплачений, прострочений чи ще попереду.

Цей план вводить легку дочірню таблицю історії статусів по датах (`payment_history`) без дублювання сум (із каскадним очищенням при видаленні сутності або користувача), відкриває навігацію по історичних місяцях, додає чітке візуальне оформлення + 1-клік перемикач на календарі, реальний перерахунок підсумків, фільтри, швидкий вибір місяця/року, міні-історію у попапі деталей та симетричну підтримку статусу оплати для одноразових витрат (`cycle = 5`).

---

## Важливі архітектурні рішення (узгоджено)

> [!IMPORTANT]
> **Модель даних без ускладнення історичних сум**: таблиця `payment_history` зберігає лише прив'язку до дати циклу та статус (`paid` / `unpaid` + дату фактичної дії `paid_at`). Ціна й валюта завжди беруться із батьківської підписки/доходу. Якщо користувач змінює умови (наприклад, подорожчання), він може деактивувати стару підписку (`inactive = 1`) і створити нову — закрита підписка залишиться видимою в минулих місяцях за підтвердженими датами або до `cancellation_date`.

> [!NOTE]
> **Правило визначення статусу конкретної дати (`due_date`)**:
> - **Автоматичні (`auto_renew = 1`)**: якщо користувач явно не зняв позначку (`status = 'unpaid'`), дати `<= сьогодні` вважаються `paid`, майбутні (`> сьогодні`) — `pending` (можна позначити наперед як `paid`).
> - **Ручні (`auto_renew = 0`)**: вважаються `paid` лише за наявності явного запису `status = 'paid'` для цієї дати; інакше `< сьогодні` → `overdue`, `>= сьогодні` → `pending`.

```mermaid
flowchart TD
    A["Отримати (entity, due_date, historyRecord, today)"] --> B{"Є запис у payment_history?"}
    B -- "status = 'paid'" --> P["PAID (Оплачено / Отримано)"]
    B -- "status = 'unpaid'" --> U{"due_date < today?"}
    U -- Так --> O["OVERDUE (Прострочено)"]
    U -- Ні --> W["PENDING (Заплановано)"]
    B -- Немає --> AR{"auto_renew == 1?"}
    AR -- Так --> D1{"due_date <= today?"}
    D1 -- Так --> P
    D1 -- Ні --> W
    AR -- Ні --> LEG{"due_date == next_payment і legacy paid_at активний?"}
    LEG -- Так --> P
    LEG -- Ні --> D2{"due_date < today?"}
    D2 -- Так --> O
    D2 -- Ні --> W
```

---

## Запропоновані зміни

### 1. База даних та міграція

#### [NEW] `migrations/000075.php`
Створює таблицю `payment_history` з індексами та переносить існуючі позначки `paid_at` із `subscriptions` і `incomes`:
```sql
CREATE TABLE IF NOT EXISTS payment_history (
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
);
CREATE INDEX IF NOT EXISTS idx_payment_history_lookup
    ON payment_history(user_id, entity_type, due_date);
CREATE INDEX IF NOT EXISTS idx_payment_history_entity
    ON payment_history(user_id, entity_type, entity_id);
```
- **Міграція існуючих даних**: для кожної активної підписки/доходу, де `paid_at` не порожнє і поточний цикл вже вважається оплаченим/отриманим, вставляється відповідний рядок `(user_id, entity_type, id, next_payment, 'paid', paid_at)` через `INSERT OR IGNORE`.

#### [MODIFY] `endpoints/subscription/delete.php`
#### [MODIFY] `endpoints/income/delete.php`
#### [MODIFY] `endpoints/subscriptions/bulkedit.php`
#### [MODIFY] `endpoints/incomes/bulkedit.php`
При одиничному або масовому видаленні підписок/доходів видаляються всі прив'язані рядки з `payment_history` (`WHERE user_id = :userId AND entity_type = '...' AND entity_id = ...`).

#### [MODIFY] `endpoints/settings/deleteaccount.php`
#### [MODIFY] `endpoints/admin/deleteuser.php`
Обидва файли доповнюються запитом `DELETE FROM payment_history WHERE user_id = :id` для дотримання критичного інваріанта `tests/cases/account_deletion_test.php`.

---

### 2. Спільна бізнес-логіка поциклових статусів

#### [NEW] `includes/payment_history.php`
Центральний модуль для роботи з історією та статусами екземплярів:
- `wallos_payment_history_table_exists(SQLite3 $db): bool` — безпечна перевірка наявності таблиці.
- `wallos_get_payment_history_map(SQLite3 $db, int $userId, ?string $rangeStart = null, ?string $rangeEnd = null): array` — вибірка всіх записів користувача за період одним запитом у структуру `[$entityType][$entityId][$dueDate] => $row`.
- `wallos_get_entity_payment_history(SQLite3 $db, int $userId, string $entityType, int $entityId): array` — історія конкретної підписки/доходу, проіндексована за `due_date`.
- `wallos_set_occurrence_status(SQLite3 $db, int $userId, string $entityType, int $entityId, string $dueDate, string $status, ?string $paidAt = null): bool` — атомарний `INSERT ... ON CONFLICT(...) DO UPDATE`.
- `wallos_resolve_occurrence_status(array $entity, string $entityType, string $dueDate, ?array $historyRecord, ?string $today = null): string` — реалізує алгоритм на діаграмі вище (`'paid' | 'overdue' | 'pending'`).
- `wallos_get_calendar_occurrences_for_entity(array $entity, string $entityType, DateTime $rangeStart, DateTime $rangeEnd, array $entityHistoryMap): array` — повертає впорядкований унікальний список дат `Y-m-d` у діапазоні:
  - для `inactive = 0`: регулярні/одноразові дати з `getSubscriptionOccurrencesInRange()` починаючи з `start_date` **плюс** будь-які дати з `$entityHistoryMap` у межах `[rangeStart, rangeEnd]` (що гарантує відображення історичних оплат для ручних `auto_renew = 0` записів!);
  - для `inactive = 1`: дати з `$entityHistoryMap` зі статусом `'paid'` у межах діапазону, а також (якщо задано `cancellation_date`) дати з `getSubscriptionOccurrencesInRange()` у межах `[start_date, cancellation_date]` для `auto_renew = 1`.
- `wallos_get_recent_cycles(array $entity, string $entityType, array $entityHistoryMap, int $count = 6, ?string $today = null): array` — генерує масив до 6 сусідніх циклів (наприклад, 4 минулих/поточний + 2 найближчих або єдиний для `cycle = 5`) із полями `due_date`, `status`, `paid_at`, `is_current` для відображення міні-історії в попапі.

#### [MODIFY] `includes/upcoming_payments.php`
#### [MODIFY] `includes/upcoming_incomes.php`
#### [MODIFY] `includes/list_subscriptions.php`
- Підтримка одноразових витрат (`cycle = 5`): у `isPaidThisCycle()` при `$cycle === 5` повертати `true`, якщо `!empty($paidAt)`, замість жорсткого `return false`.
- У `get_upcoming_payments()`, `get_upcoming_incomes()`, `get_overdue_incomes()`, а також у `subscriptions.php`, `income.php`, `endpoints/subscriptions/get.php`, `endpoints/incomes/get.php` та `index.php` — перевіряти статус для `next_payment` через `wallos_resolve_occurrence_status()` (із `payment_history`), щоб явне зняття оплати на поточному циклі (`status = 'unpaid'`) або оплата наперед коректно узгоджувалися між календарем, списками й дашбордом.
- У `includes/list_subscriptions.php` зняти заборону `!$subscription['one_time']` з кнопок «Позначити оплаченим / Зняти позначку» (залишити її лише на кнопці «Продовжити / Renew», оскільки одноразовий платіж не продовжується).

---

### 3. Ендпоінти AJAX (підтримка `due_date` та історії)

#### [MODIFY] `endpoints/subscription/mark_paid.php`
#### [MODIFY] `endpoints/subscription/unmark_paid.php`
- Зняти фільтр `AND cycle != 5`, щоб дозволити підтвердження одноразових витрат.
- Приймати опціональний параметр `due_date` (`YYYY-MM-DD`, перевірка через `wallos_valid_payment_date()`). Якщо не переданий — брати `$subscription['next_payment']`.
- Записувати у `payment_history` статус `'paid'` (з `paid_at = today`) або `'unpaid'` (з `paid_at = NULL`) саме для цього `due_date`.
- Оновлювати `subscriptions.paid_at` **тільки** якщо `$dueDate === $subscription['next_payment']` (щоб дії в інших місяцях не псували статус поточного циклу).
- Повертати у JSON: `success`, `message`, `id`, `due_date`, `status` (перерахований через `wallos_resolve_occurrence_status`), `paid_at`.

#### [MODIFY] `endpoints/income/mark_received.php`
#### [MODIFY] `endpoints/income/unmark_received.php`
- Ідентична симетрична підтримка `due_date` та запис у `payment_history` (`entity_type = 'income'`).
- Зберігається існуюча сумісність для `cycle = 5` (при `unmark_received` на `next_payment` додатково оновлюється `paid_at = NULL`, а `payment_history` фіксує `status = 'unpaid'`).

#### [MODIFY] `endpoints/subscription/get.php`
#### [MODIFY] `endpoints/income/get.php`
- Приймають опціональний query-параметр `?due_date=YYYY-MM-DD`.
- Повертають нові поля в JSON:
  - `occurrence_date`: передана `due_date` або `next_payment`
  - `occurrence_status`: `'paid' | 'overdue' | 'pending'`
  - `occurrence_paid_at`: дата фактичної оплати для цього екземпляра (або `null`)
  - `recent_history`: масив до 6 циклів від `wallos_get_recent_cycles()`

---

### 4. Календар: історичні місяці, візуальні статуси, 1-клік, фільтри, підсумки

#### [MODIFY] `calendar.php`
1. **Історичні місяці та ліміт навігації**:
   - Знімається перевірка `if ($selectedTimestamp < $currentTimestamp)`.
   - Валідується коректність `month` (`1..12`) та `year` (обмеження ±10 років від поточного року, `currentYear - 10` … `currentYear + 10`).
   - Кнопка `#prev` активна, доки не досягнуто нижньої межі (`-10` років). Кнопка «Сьогодні» (`currentMoth()` / `currentMonth()`) відображається завжди, коли переглядається будь-який не поточний місяць (як минулий, так і майбутній).
2. **Швидкий вибір місяця й року (Month/Year Picker)**:
   - Заголовок місяця (`<h2>Грудень 2026</h2>`) стає інтерактивною кнопкою з іконкою стрілки, яка відкриває компактний поповер із селекторами місяця (`01..12`) і року (`currentYear - 10 .. currentYear + 10`) та швидкою кнопкою «Поточний місяць».
3. **Завантаження активних + релевантних закритих записів**:
   - Завантажуються всі `subscriptions` та `incomes` користувача, а `wallos_get_payment_history_map($db, $userId, $rangeStart, $rangeEnd)` підтягує статуси за 1 запит.
   - Для кожної сутності `wallos_get_calendar_occurrences_for_entity()` формує точні дати в діапазоні та обчислює `occurrence_status` (`paid` / `overdue` / `pending`).
4. **Фільтри над календарем**:
   - Додається компактна панель чіпсів:
     - `Всі` (`all`)
     - `Витрати` (`expenses`)
     - `Прихід` (`incomes`, відображається коли є доходи)
     - `Неоплачені` (`unpaid` — показує лише `overdue` та `pending`)
5. **Візуальна розмітка кожної події + 1-клік перемикач**:
   - Кожна подія отримує класи статусу та data-атрибути:
     ```html
     <div class="calendar-event [income-event] is-paid|is-overdue|is-pending [is-archived]"
          data-entity-type="subscription|income"
          data-entity-id="<?= $id ?>"
          data-due-date="<?= $dateKey ?>"
          data-status="<?= $status ?>"
          onClick="showSubscriptionDetails(event, <?= $id ?>, '<?= $dateKey ?>')">
       <span class="calendar-event-title">
         <button type="button" class="calendar-event-status-toggle"
                 onClick="toggleCalendarOccurrenceStatus(event, 'subscription', <?= $id ?>, '<?= $dateKey ?>', '<?= $status ?>')"
                 title="...">
           <!-- ✓ для paid, ! для overdue, ○ для pending -->
         </button>
         <span class="calendar-event-name">...</span>
       </span>
       <span class="calendar-event-price">...</span>
     </div>
     ```
6. **Реальний перерахунок підсумків у блоці `.calendar-monthly-stats`**:
   - **Витрати**:
     - `total_cost` — усього витрат за місяць/період
     - `paid_this_month` («Сплачено») — сума подій зі статусом `paid`
     - `amount_due` («Залишилось до сплати») — сума подій зі статусом `overdue` або `pending` (оплачені наперед більше НЕ завищують «До сплати», а прострочені НЕ зникають із неї!)
   - **Прихід** (якщо є доходи):
     - `total_income` — усього приходу за місяць/період
     - `received_this_month` («Отримано») — сума приходів зі статусом `paid`
     - `expected_income` («Очікується приходу») — сума приходів зі статусом `overdue` або `pending`
     - `net_balance` — чистий баланс за місяць/період

#### [MODIFY] `scripts/calendar.js`
- Додати підтримку:
  - `toggleCalendarMonthPicker()` та перехід на обраний місяць/рік (`goToMonthYear()`).
  - `setCalendarFilter(filter)` із збереженням у `sessionStorage` (`wallos_calendar_filter`) і фільтрацією `.calendar-event` без перезавантаження сторінки (плюс лічильники на чіпсах).
  - `toggleCalendarOccurrenceStatus(event, entityType, id, dueDate, currentStatus)` — викликає відповідний ендпоінт (`mark_paid`/`unmark_paid` або `mark_received`/`unmark_received`) з `{ id, due_date }`, показує toast-повідомлення та оновлює сторінку (щоб точно оновились усі підсумки, лічильники й овербюджет).

---

### 5. Попап деталей: контекст конкретної дати та міні-історія

#### [MODIFY] `includes/subscription_details_popup.php`
- Додати секцію `#details-history-section` (прихована, якщо немає історії) із заголовком «Історія оплат / надходжень» і контейнером `#details-history-list` для останніх 6 циклів.
- Прокинути в `window.subscriptionLookups.i18n` нові локалізовані рядки (`overdue`, `pending`, `payment_history`, `income_history`, `occurrence_date_label`, `paid_on_date` тощо).

#### [MODIFY] `scripts/subscription-details.js`
#### [MODIFY] `scripts/paid-actions.js`
- `showSubscriptionDetails(event, id, dueDate = null)` та `showIncomeDetails(event, id, dueDate = null)` передають `?id=...&due_date=...` у `get.php` (якщо `dueDate` задано).
- `renderSubscriptionDetails(data, isIncome)`:
  - Використовує `data.occurrence_status` і `data.occurrence_date` замість сліпої перевірки `detailsIsPaidThisCycle`.
  - Відображає чіп актуального статусу для обраної дати: `Оплачено` / `Отримано` (`ok`), `Прострочено` (`warn`), `Очікується` (`manual`).
  - Якщо відкрито конкретну дату календаря, яка відрізняється від `next_payment`, підсвічує її в полі дати («Платіж за 15 лис. 2026»).
  - Кнопки `markPaidButton` / `unmarkPaidButton` стають доступними і для `cycle = 5` витрат, і передають `dueDate` у `markAsPaid(e, id, dueDate)` / `unmarkPaid(e, id, dueDate)` / `markIncomeReceived(e, id, dueDate)` / `unmarkIncomeReceived(e, id, dueDate)`.
  - Рендерить `#details-history-list` (6 циклів): кожен цикл — клікабельна кнопка-пігулка зі статусом (`✓` / `!` / `○`) та місяцем/датою; клік перемикає статус конкретного циклу й миттєво перезавантажує попап (`showSubscriptionDetails` / `showIncomeDetails`), а після закриття попапу на календарі оновлює сторінку.

---

### 6. Стилі та локалізація

#### [MODIFY] `styles/styles.css`
#### [MODIFY] `styles/dark-theme.css`
- Стилі для подій календаря:
  - `.calendar .calendar-event.is-paid`: ліва смужка `3px solid var(--success-color)` (або `var(--main-color)` для витрат / `var(--success-color)` для приходу), `opacity: 0.72`, приглушений фон, без `line-through`.
  - `.calendar .calendar-event.is-overdue`: `border: 1px solid rgba(var(--error-color-rgb), 0.55)`, ліва смужка `3px solid var(--error-color)`, червонувато-помаранчевий акцент на іконці `!`.
  - `.calendar .calendar-event.is-pending`: чистий поточний вигляд із акуратною круглою іконкою перемикача `○` (при hover підсвічується як `✓`).
  - `.calendar .calendar-event.is-archived`: пунктирна межа для закритих підписок в історії.
  - `.calendar-event-status-toggle`: компактна інлайн-кнопка (16×16px, адаптивна на мобільних) без зміщення назви.
- Стилі для панелі фільтрів `.calendar-filters` (чіпси з активним станом), поповера вибору місяця/року `.calendar-month-picker`, та міні-історії `.details-history-list` у попапі деталей (у світлій і темній темах).

#### [MODIFY] `includes/i18n/en.php`
#### [MODIFY] `includes/i18n/uk.php`
#### [MODIFY] `scripts/i18n/en.js`
#### [MODIFY] `scripts/i18n/uk.js`
Додавання ключів перекладу для обох мов (`uk` та `en`):
- `paid_this_month` / «Сплачено» / «Paid»
- `received_this_month` / «Отримано» / «Received»
- `overdue` / «Прострочено» / «Overdue»
- `pending` / «Очікується» / «Pending»
- `payment_history` / «Історія оплат» / «Payment History»
- `income_history` / «Історія надходжень» / «Income History»
- `filter_all`, `filter_expenses`, `filter_incomes`, `filter_unpaid`
- `select_month_year`, `go_to_date`, `current_month`
- `click_to_mark_paid`, `click_to_unmark_paid`, `click_to_mark_received`, `click_to_unmark_received`
- `archived_item` / «Архівний запис» / «Archived»

#### [MODIFY] `AGENTS.md`
Оновити номер останньої міграції (`000075.php`) і коротко задокументувати таблицю `payment_history` та хелпер `includes/payment_history.php`.

---

## План верифікації

### Автоматичні тести
1. **Новий набір PHP-тестів [`tests/cases/payment_history_test.php`]**:
   - Міграція `000075.php` створює таблицю `payment_history`, індекси та переносить існуючі `paid_at`.
   - Ізоляція місяців: позначка `2026-12-15` як `paid` **не** робить `2027-01-15` оплаченим і не змінює `2026-11-15`.
   - Правило статусів `auto_renew = 1` vs `auto_renew = 0`: минулі автооплатні — `paid`, явне зняття (`unpaid`) переводить конкретну минулу дату в `overdue`; ручні в минулому — `overdue` до явної позначки `paid`.
   - Підтримка одноразових витрат (`cycle = 5`): успішне `mark_paid` / `unmark_paid`.
   - Каскадне видалення: видалення підписки, доходу, масове видалення та видалення акаунта повністю чистять `payment_history` (перевіряється також існуючим `account_deletion_test.php`).
   - Історичні місяці календаря: `calendar.php` дозволяє параметри `month`/`year` у минулому, показує закриті підписки за підтвердженими датами та коректно перераховує `paidThisMonth` і `amountDueThisMonth`.
2. **Оновлення JS-тестів [`tests/paid_actions.test.js`]**:
   - Перевірка передачі опціонального `due_date` у запитах `markAsPaid`, `unmarkPaid`, `markIncomeReceived`, `unmarkIncomeReceived` та зворотної сумісності без `due_date`.
3. **Повний прогін у Docker**:
   ```powershell
   docker build -t wallos-dev .
   docker run --rm wallos-dev sh -c "printf 'display_errors = Off\nerror_log = /tmp/php-error.log\n' > /usr/local/etc/php/conf.d/zz-test.ini && php tests/run.php && apk add --no-cache nodejs >/dev/null && node --test tests/*.test.js"
   ```

### Ручна / E2E перевірка в браузері
1. Запустити контейнер і відкрити `calendar.php` у світлій та темній темах:
   - Перегорнути календар на 1–2 місяці назад кнопкою `←` та через швидкий вибір місяця/року; повернутись на поточний місяць кнопкою «Сьогодні».
   - Позначити поточний платіж/прихід оплаченим у 1 клік прямо на календарі → переконатись, що на поточному місяці з'явився `✓` і зменшилась сума «Залишилось до сплати», а при перегортанні на наступний місяць цей самий платіж має статус «Заплановано» (`○`).
   - Перевірити відображення простроченої ручної події (`!` + червоно-помаранчева рамка).
   - Перевірити фільтри (`Всі` / `Витрати` / `Прихід` / `Неоплачені`).
   - Клікнути по події в минулому та майбутньому місяці → перевірити, що попап показує дату й статус саме обраного циклу, а також блок міні-історії за 6 циклів із клікабельними пігулками.
   - Перевірити одноразову витрату (`cycle = 5`) — позначку й зняття статусу «Оплачено».
