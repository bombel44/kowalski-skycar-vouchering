function redirectForRole(role) {
  window.location.href = role === 'admin' ? '/admin/' : '/employee/';
}

async function checkSession() {
  const res = await fetch('/api/me.php');

  if (res.ok) {
    const me = await res.json();
    redirectForRole(me.role);
  }
}

function showError(message) {
  const errorEl = document.getElementById('login-error');
  errorEl.textContent = message;
  errorEl.hidden = false;
}

function initLoginForm() {
  const form = document.getElementById('login-form');

  form.addEventListener('submit', async (event) => {
    event.preventDefault();

    const username = document.getElementById('username').value;
    const password = document.getElementById('password').value;

    const res = await fetch('/api/login.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ username, password }),
    });

    if (res.ok) {
      const data = await res.json();
      redirectForRole(data.role);
      return;
    }

    showError('Invalid credentials');
  });
}

(async () => {
  await checkSession();
  initLoginForm();
})();
