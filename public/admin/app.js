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

function renderRow(employee) {
  const tr = document.createElement('tr');

  const usernameTd = document.createElement('td');
  usernameTd.textContent = employee.username;

  const activeTd = document.createElement('td');
  activeTd.textContent = employee.active ? 'Active' : 'Inactive';

  const rateTd = document.createElement('td');
  rateTd.textContent = employee.current_hourly_rate ?? '—';

  const actionsTd = document.createElement('td');
  const controls = document.createElement('div');
  controls.className = 'row-controls';

  const renameInput = document.createElement('input');
  renameInput.type = 'text';
  renameInput.placeholder = 'new username';

  const renameBtn = document.createElement('button');
  renameBtn.type = 'button';
  renameBtn.textContent = 'Rename';
  renameBtn.addEventListener('click', async () => {
    if (!renameInput.value) {
      return;
    }

    await patchEmployee(employee.id, { username: renameInput.value });
    await loadEmployees();
  });

  const rateInput = document.createElement('input');
  rateInput.type = 'number';
  rateInput.min = '0.01';
  rateInput.step = '0.01';
  rateInput.placeholder = 'new rate';

  const rateBtn = document.createElement('button');
  rateBtn.type = 'button';
  rateBtn.textContent = 'Update rate';
  rateBtn.addEventListener('click', async () => {
    if (!rateInput.value) {
      return;
    }

    await patchEmployee(employee.id, { hourly_rate: parseFloat(rateInput.value) });
    await loadEmployees();
  });

  const toggleBtn = document.createElement('button');
  toggleBtn.type = 'button';
  toggleBtn.className = employee.active ? 'danger' : 'secondary';
  toggleBtn.textContent = employee.active ? 'Deactivate' : 'Activate';
  toggleBtn.addEventListener('click', async () => {
    await patchEmployee(employee.id, { active: !employee.active });
    await loadEmployees();
  });

  controls.append(renameInput, renameBtn, rateInput, rateBtn, toggleBtn);
  actionsTd.append(controls);

  tr.append(usernameTd, activeTd, rateTd, actionsTd);

  return tr;
}

async function patchEmployee(id, body) {
  await fetch(`/api/employee.php?id=${id}`, {
    method: 'PATCH',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(body),
  });
}

async function loadEmployees() {
  const res = await fetch('/api/employees.php');
  const employees = await res.json();

  const tbody = document.getElementById('employees-tbody');
  tbody.innerHTML = '';

  for (const employee of employees) {
    tbody.append(renderRow(employee));
  }
}

function initNewEmployeeForm() {
  const form = document.getElementById('new-employee-form');

  form.addEventListener('submit', async (event) => {
    event.preventDefault();

    const username = document.getElementById('new-username').value;
    const password = document.getElementById('new-password').value;
    const hourlyRate = parseFloat(document.getElementById('new-hourly-rate').value);
    const errorEl = document.getElementById('new-employee-error');
    errorEl.hidden = true;

    const res = await fetch('/api/employees.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ username, password, hourly_rate: hourlyRate }),
    });

    if (!res.ok) {
      const data = await res.json();
      errorEl.textContent = data.error || 'Could not create employee';
      errorEl.hidden = false;
      return;
    }

    form.reset();
    await loadEmployees();
  });
}

function initLogout() {
  document.getElementById('logout-btn').addEventListener('click', async () => {
    await fetch('/api/logout.php', { method: 'POST' });
    window.location.href = '/';
  });
}

function initPayrollLink() {
  document.getElementById('payroll-btn').addEventListener('click', () => {
    window.location.href = 'payroll.html';
  });
}

(async () => {
  if (!(await requireAdmin())) {
    return;
  }

  initNewEmployeeForm();
  initLogout();
  initPayrollLink();
  await loadEmployees();
})();
