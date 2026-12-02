async function requireAdmin() {
  const res = await fetch('/api/me.php');

  if (!res.ok) {
    window.location.href = '/';
    return false;
  }

  const me = await res.json();

  if (me.role !== 'admin') {
    window.location.href = '/';
    return false;
  }

  return true;
}

function renderOverviewRow(employee) {
  const tr = document.createElement('tr');
  tr.tabIndex = 0;
  tr.style.cursor = 'pointer';
  tr.addEventListener('click', () => selectEmployee(employee));
  tr.addEventListener('keydown', (event) => {
    if (event.key === 'Enter' || event.key === ' ') {
      event.preventDefault();
      selectEmployee(employee);
    }
  });

  const usernameTd = document.createElement('td');
  usernameTd.textContent = employee.username;

  const activeTd = document.createElement('td');
  activeTd.textContent = employee.active ? 'Active' : 'Inactive';

  const rateTd = document.createElement('td');
  rateTd.textContent = employee.current_hourly_rate ?? '—';

  const hoursTodayTd = document.createElement('td');
  hoursTodayTd.textContent = employee.hours_today.toFixed(2);

  const earningsTodayTd = document.createElement('td');
  earningsTodayTd.textContent = employee.earnings_today != null ? employee.earnings_today.toFixed(2) : '—';

  const hoursWeekTd = document.createElement('td');
  hoursWeekTd.textContent = employee.hours_week.toFixed(2);

  const earningsWeekTd = document.createElement('td');
  earningsWeekTd.textContent = employee.earnings_week != null ? employee.earnings_week.toFixed(2) : '—';

  const hoursMonthTd = document.createElement('td');
  hoursMonthTd.textContent = employee.hours_month.toFixed(2);

  const earningsMonthTd = document.createElement('td');
  earningsMonthTd.textContent = employee.earnings_month != null ? employee.earnings_month.toFixed(2) : '—';

  tr.append(
    usernameTd,
    activeTd,
    rateTd,
    hoursTodayTd,
    earningsTodayTd,
    hoursWeekTd,
    earningsWeekTd,
    hoursMonthTd,
    earningsMonthTd,
  );

  return tr;
}

async function loadOverview() {
  const res = await fetch('/api/payroll-overview.php');
  const employees = await res.json();

  const tbody = document.getElementById('overview-tbody');
  tbody.innerHTML = '';

  for (const employee of employees) {
    tbody.append(renderOverviewRow(employee));
  }
}

function renderDailyLogRow(day) {
  const tr = document.createElement('tr');

  const dateTd = document.createElement('td');
  dateTd.textContent = day.date;

  const hoursTd = document.createElement('td');
  hoursTd.textContent = day.hours.toFixed(2);

  const earningsTd = document.createElement('td');
  earningsTd.textContent = day.earnings != null ? day.earnings.toFixed(2) : '—';

  tr.append(dateTd, hoursTd, earningsTd);

  return tr;
}

async function selectEmployee(employee) {
  const heading = document.getElementById('daily-log-heading');
  const placeholder = document.getElementById('daily-log-placeholder');
  const table = document.getElementById('daily-log-table');
  const tbody = document.getElementById('daily-log-tbody');

  heading.textContent = `Daily log — ${employee.username}`;
  placeholder.hidden = true;
  table.hidden = false;
  tbody.innerHTML = '';

  const res = await fetch(`/api/payroll-log.php?id=${employee.id}`);
  const data = await res.json();

  if (!data.days || data.days.length === 0) {
    const tr = document.createElement('tr');
    const td = document.createElement('td');
    td.colSpan = 3;
    td.textContent = 'No sessions this month';
    tr.append(td);
    tbody.append(tr);
    return;
  }

  for (const day of data.days) {
    tbody.append(renderDailyLogRow(day));
  }
}

function initLogout() {
  document.getElementById('logout-btn').addEventListener('click', async () => {
    await fetch('/api/logout.php', { method: 'POST' });
    window.location.href = '/';
  });
}

(async () => {
  if (!(await requireAdmin())) {
    return;
  }

  initLogout();
  await loadOverview();
})();
