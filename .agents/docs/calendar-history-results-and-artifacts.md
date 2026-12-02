# Результати реалізації: Історичні місяці календаря та поцикловий облік оплат (`payment_history`)

Цей документ фіксує повний реєстр створених/змінених файлів, архітектурні рішення, результати автотестів та E2E-перевірки функціоналу історичних місяців календаря і поциклових статусів оплат/надходжень.

---

## 1. Еталонний скріншот

![Календар із фільтрами, візуальними статусами та міні-історією циклів у попапі](screenshots/calendar_history_dark.png)

---

## 2. Реєстр створених та змінених файлів

### База даних та міграція
- **`migrations/000075.php`** *(NEW)* — автономна ідемпотентна міграція: створює таблицю `payment_history` (`id`, `user_id`, `entity_type`, `entity_id`, `due_date`, `status`, `paid_at`, `created_at`, `updated_at`, `UNIQUE(user_id, entity_type, entity_id, due_date)`), індекси `idx_payment_history_lookup` та `idx_payment_history_entity`, і безпечно переносить активні поточні `paid_at` із `subscriptions` та `incomes` (без підняття застарілих `paid_at` із попередніх циклів).
- **`endpoints/subscription/delete.php`**, **`endpoints/income/delete.php`**, **`endpoints/subscriptions/bulkedit.php`**, **`endpoints/incomes/bulkedit.php`** *(MODIFIED)* — каскадне видалення прив'язаних записів `payment_history` при одиничному та масовому видаленні підписок/доходів.
- **`endpoints/settings/deleteaccount.php`**, **`endpoints/admin/deleteuser.php`** *(MODIFIED)* — видалення `payment_history WHERE user_id = :id` в обох шляхах видалення акаунта (інваріант `tests/cases/account_deletion_test.php`).

### Спільна бізнес-логіка поциклових статусів
- **`includes/payment_history.php`** *(NEW)* — єдиний хелпер для роботи з `payment_history`:
  - `wallos_get_payment_history_map()` — пакетна вибірка історії за діапазон одним SQL-запитом.
  - `wallos_get_entity_payment_history()` — історія однієї сутності для попапу деталей.
  - `wallos_set_occurrence_status()` — UPSERT статусу `paid`/`unpaid` для конкретної дати `due_date`.
  - `wallos_resolve_occurrence_status()` — обчислення стану `paid | overdue | pending` (`auto_renew = 1`: минулі `<= today` автоматично `paid`, доки не знято вручну; `auto_renew = 0`: `overdue`/`pending` до явного підтвердження).
  - `wallos_is_entity_paid_for_next_payment()` — перевірка поточного циклу для списків і дашборду.
  - `wallos_get_calendar_occurrences_for_entity()` — обчислення дат у діапазоні з підтримкою історії ручних оплат і закритих (`inactive = 1`) записів за підтвердженими датами або до `cancellation_date`.
  - `wallos_get_recent_cycles()` — генерація до 6 сусідніх циклів для міні-історії в попапі.
- **`includes/upcoming_payments.php`**, **`includes/upcoming_incomes.php`**, **`includes/list_subscriptions.php`**, **`subscriptions.php`**, **`income.php`**, **`index.php`**, **`endpoints/subscriptions/get.php`**, **`endpoints/incomes/get.php`** *(MODIFIED)* — узгоджене читання статусів через `payment_history` і підтримка позначки оплати для одноразових витрат (`cycle = 5`).

### AJAX-ендпоінти
- **`endpoints/subscription/mark_paid.php`**, **`endpoints/subscription/unmark_paid.php`**, **`endpoints/income/mark_received.php`**, **`endpoints/income/unmark_received.php`** *(MODIFIED)* — приймають опціональний `due_date` (`YYYY-MM-DD`), пишуть у `payment_history`, оновлюють батьківський `paid_at` лише для поточного `next_payment` (щоб не зачіпати інші місяці), підтримують одноразові витрати (`cycle = 5`).
- **`endpoints/subscription/get.php`**, **`endpoints/income/get.php`** *(MODIFIED)* — приймають `?due_date=YYYY-MM-DD` і повертають `occurrence_date`, `occurrence_status`, `occurrence_paid_at`, `recent_history`.

### Календар, попап деталей, стилі та локалізація
- **`calendar.php`**, **`scripts/calendar.js`** *(MODIFIED)* — знято блокування минулих місяців (±10 років), додано швидкий вибір місяця/року, чіпси фільтрів (`Всі` / `Витрати` / `Прихід` / `Неоплачені`), візуальні статуси (`is-paid`, `is-overdue`, `is-pending`, `is-archived`) з 1-клік перемикачем прямо на події, та реальний перерахунок підсумків (`Сплачено`, `До сплати`, `Отримано`, `Очікується отримати`).
- **`includes/subscription_details_popup.php`**, **`scripts/subscription-details.js`**, **`scripts/paid-actions.js`** *(MODIFIED)* — контекст обраної дати з календаря, інтерактивна міні-історія за 6 циклів, передача `due_date` і фонове оновлення після закриття попапу.
- **`styles/styles.css`**, **`styles/dark-theme.css`** *(MODIFIED)* — оформлення статусів календаря, 1-клік перемикача, поповера вибору місяця/року, фільтрів та міні-історії у світлій і темній темах.
- **`includes/i18n/en.php`**, **`includes/i18n/uk.php`** *(MODIFIED)* — додано всі нові ключі перекладу англійською та українською мовами.

### Тести та документація
- **`tests/cases/payment_history_test.php`** *(NEW)* — 6 тест-кейсів: міграція та унікальність ключів, ізоляція місяців, правила `auto_renew = 1` vs `0`, одноразові витрати (`cycle = 5`), історичні/архівні записи, побудова 6 циклів міні-історії та структура `calendar.php`.
- **`tests/paid_actions.test.js`** *(MODIFIED)* — додано 2 тести на передачу `due_date` та роботу колбека `onSuccess` без перезавантаження сторінки.
- **`AGENTS.md`** *(MODIFIED)* — оновлено версію міграцій (`000075.php`), кількість автотестів і посилання на артефакти.

---

## 3. Результати верифікації

- **PHP автотести (`php tests/run.php` у Docker)**: **317 / 317 пройдено** (`4076` перевірок), 0 помилок.
- **Node.js автотести (`node --test tests/*.test.js` у Docker)**: **40 / 40 пройдено**, 0 помилок.
- **E2E-перевірка у браузері (`http://localhost:18283`)**:
  - 1-клік оплата на грудні змінила статус на `✓` і миттєво перерахувала `Сплачено` / `Сума до оплати цього місяця`.
  - Січень залишився у статусі `pending` (`○`) — статус не протікає між місяцями.
  - Одноразова витрата (`cycle = 5`) успішно позначена оплаченою.
  - Листопад (історичний місяць) відкрився без блокування, показав оплачені автоплатежі та архівну закриту підписку (`is-archived`).
  - Відкрито вибір місяця/року, перевірено фільтр `Неоплачені` та перемикання окремого циклу прямо в міні-історії попапу деталей (`0` помилок у консолі).
