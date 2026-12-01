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
}

function initLogout() {
  document.getElementById('logout-btn').addEventListener('click', async () => {
    await fetch('/api/logout.php', { method: 'POST' });
    window.location.href = '/';
  });
}

(async () => {
  const me = await requireEmployee();

  if (!me) {
    return;
  }

  initLogout();
  await loadProfile(me.id);
})();
