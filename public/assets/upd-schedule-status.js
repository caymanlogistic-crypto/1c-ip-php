(() => {
  const status = document.querySelector('[data-upd-schedule-status]');
  if (!status) return;

  let timer;
  let loading = false;

  function schedule() {
    clearTimeout(timer);
    if (!document.hidden && status.dataset.updScheduleWatch === '1') {
      timer = setTimeout(refresh, 15000);
    }
  }

  async function refresh() {
    if (document.hidden || loading) return;
    loading = true;
    try {
      const response = await fetch(status.dataset.updScheduleStatus, {headers: {Accept: 'application/json'}});
      if (response.redirected || response.status === 401 || response.status === 403) {
        status.dataset.updScheduleWatch = '0';
        return;
      }
      if (!response.ok) return;
      const result = await response.json();
      if (typeof result.html !== 'string' || typeof result.watch !== 'boolean') return;
      if (status.innerHTML !== result.html) status.innerHTML = result.html;
      status.dataset.updScheduleWatch = result.watch ? '1' : '0';
    } catch { /* Leave the last confirmed summary visible. */ }
    finally {
      loading = false;
      schedule();
    }
  }

  document.addEventListener('visibilitychange', refresh);
  window.addEventListener('pageshow', event => { if (event.persisted) refresh(); });
  schedule();
})();
