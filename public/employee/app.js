async function requireEmployee() {
  const res = await fetch('/api/me.php');

  if (!res.ok) {
    window.location.href = '/';
    return null;
  }

  const me = await res.json();

  if (me.role !== 'employee') {
    window.location.href = '/';
    return null;
  }

  return me;
}

async function loadProfile(id) {
  const res = await fetch(`/api/employee.php?id=${id}`);
  const profile = await res.json();

  document.getElementById('profile-username').textContent = profile.username;
  document.getElementById('profile-rate').textContent = profile.current_hourly_rate ?? '—';
  document.getElementById('hours-today').textContent = profile.hours_today.toFixed(2);
  document.getElementById('earnings-today').textContent = profile.earnings_today != null ? profile.earnings_today.toFixed(2) : '—';
  document.getElementById('hours-week').textContent = profile.hours_week.toFixed(2);
  document.getElementById('earnings-week').textContent = profile.earnings_week != null ? profile.earnings_week.toFixed(2) : '—';
  document.getElementById('hours-month').textContent = profile.hours_month.toFixed(2);
  document.getElementById('earnings-month').textContent = profile.earnings_month != null ? profile.earnings_month.toFixed(2) : '—';

  const clockedInSinceEl = document.getElementById('clocked-in-since');
  const startBtn = document.getElementById('start-btn');
  const stopBtn = document.getElementById('stop-btn');

  if (profile.clocked_in_since) {
    clockedInSinceEl.textContent = `Clocked in since ${profile.clocked_in_since.slice(11, 16)}`;
    startBtn.hidden = true;
    stopBtn.hidden = false;
  } else {
    clockedInSinceEl.textContent = '';
    startBtn.hidden = false;
    stopBtn.hidden = true;
  }
}

function initLogout() {
  document.getElementById('logout-btn').addEventListener('click', async () => {
    await fetch('/api/logout.php', { method: 'POST' });
    window.location.href = '/';
  });
}

function initClockControls(id) {
  document.getElementById('start-btn').addEventListener('click', async () => {
    await fetch('/api/clock-in.php', { method: 'POST' });
    await loadProfile(id);
  });

  document.getElementById('stop-btn').addEventListener('click', async () => {
    await fetch('/api/clock-out.php', { method: 'POST' });
    await loadProfile(id);
  });
}

(async () => {
  const me = await requireEmployee();

  if (!me) {
    return;
  }

  initLogout();
  initClockControls(me.id);
  await loadProfile(me.id);
})();
