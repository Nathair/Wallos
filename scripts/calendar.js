function nextMonth(currentMonth, currentYear) {
  let nextMonth = currentMonth + 1;
  let nextYear = currentYear;
  if (nextMonth > 12) {
    nextMonth = 1;
    nextYear += 1;
  }
  window.location.href = `calendar.php?month=${nextMonth}&year=${nextYear}`;
}

function prevMonth(currentMonth, currentYear) {
  let prevMonth = currentMonth - 1;
  let prevYear = currentYear;
  if (prevMonth < 1) {
    prevMonth = 12;
    prevYear -= 1;
  }
  window.location.href = `calendar.php?month=${prevMonth}&year=${prevYear}`;
}

// The period view walks by offset from the current pay period; the month view
// keeps its own month/year navigation below.
function nextPeriod(currentOffset) {
  window.location.href = `calendar.php?period=${currentOffset + 1}`;
}

function prevPeriod(currentOffset) {
  window.location.href = `calendar.php?period=${currentOffset - 1}`;
}

function currentPeriod() {
  window.location.href = `calendar.php`;
}

function currentMoth() {
  window.location.href = `calendar.php`;
}

function toggleCalendarMonthPicker(event) {
  if (event) {
    event.stopPropagation();
  }
  const picker = document.getElementById('calendar-month-picker');
  const btn = document.getElementById('calendar-month-picker-btn');
  if (!picker || !btn) {
    return;
  }
  const isOpen = picker.classList.toggle('is-open');
  btn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
}

function closeCalendarMonthPicker() {
  const picker = document.getElementById('calendar-month-picker');
  const btn = document.getElementById('calendar-month-picker-btn');
  if (picker) {
    picker.classList.remove('is-open');
  }
  if (btn) {
    btn.setAttribute('aria-expanded', 'false');
  }
}

function goToSelectedMonthYear() {
  const monthEl = document.getElementById('picker-month');
  const yearEl = document.getElementById('picker-year');
  if (!monthEl || !yearEl) {
    return;
  }
  window.location.href = `calendar.php?month=${encodeURIComponent(monthEl.value)}&year=${encodeURIComponent(yearEl.value)}`;
}

const CALENDAR_FILTER_KEY = 'wallos_calendar_filter';

function setCalendarFilter(filter) {
  const allowed = ['all', 'expenses', 'incomes', 'unpaid'];
  const activeFilter = allowed.includes(filter) ? filter : 'all';

  try {
    sessionStorage.setItem(CALENDAR_FILTER_KEY, activeFilter);
  } catch (e) { /* storage unavailable */ }

  document.querySelectorAll('#calendar-filters .calendar-filter-chip').forEach((chip) => {
    chip.classList.toggle('active', chip.dataset.filter === activeFilter);
  });

  document.querySelectorAll('.calendar .calendar-event').forEach((el) => {
    const type = el.dataset.entityType;
    const status = el.dataset.status;
    let visible = true;

    if (activeFilter === 'expenses') {
      visible = type === 'subscription';
    } else if (activeFilter === 'incomes') {
      visible = type === 'income';
    } else if (activeFilter === 'unpaid') {
      visible = status !== 'paid';
    }

    el.classList.toggle('calendar-event-hidden', !visible);
  });
}

function toggleCalendarOccurrenceStatus(event, entityType, id, dueDate, currentStatus) {
  if (event) {
    event.stopPropagation();
    event.preventDefault();
  }

  const isPaid = currentStatus === 'paid';
  if (entityType === 'income') {
    if (isPaid) {
      unmarkIncomeReceived(event, id, dueDate);
    } else {
      markIncomeReceived(event, id, dueDate);
    }
  } else {
    if (isPaid) {
      unmarkPaid(event, id, dueDate);
    } else {
      markAsPaid(event, id, dueDate);
    }
  }
}

document.addEventListener('DOMContentLoaded', () => {
  try {
    const savedFilter = sessionStorage.getItem(CALENDAR_FILTER_KEY);
    if (savedFilter) {
      const chip = document.querySelector(`#calendar-filters .calendar-filter-chip[data-filter="${savedFilter}"]`);
      if (chip) {
        setCalendarFilter(savedFilter);
      }
    }
  } catch (e) { /* storage unavailable */ }

  document.addEventListener('click', (event) => {
    const wrap = document.querySelector('.calendar-month-picker-wrap');
    if (wrap && !wrap.contains(event.target)) {
      closeCalendarMonthPicker();
    }
  });

  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
      closeCalendarMonthPicker();
    }
  });
});

function showExportPopup() {
  const host = window.location.href;
  const apiPath = "api/subscriptions/get_ical_feed.php";
  const apiKey = document.getElementById('apiKey').value;
  const queryParams = `?api_key=${apiKey}`;
  const fullUrl = host.replace('calendar.php', apiPath) + queryParams;
  document.getElementById('iCalendarUrl').value = fullUrl;
  document.getElementById('subscriptions_calendar').classList.add('is-open');
}

function closePopup() {
  document.getElementById('subscriptions_calendar').classList.remove('is-open');
}

function copyToClipboard() {
  const urlField = document.getElementById('iCalendarUrl');
  urlField.select();
  urlField.setSelectionRange(0, 99999); // For mobile devices
  navigator.clipboard.writeText(urlField.value)
    .then(() => {
      showSuccessMessage(translate('copied_to_clipboard'));
    })
    .catch(() => {
      showErrorMessage(translate('unknown_error'));
    });
}
