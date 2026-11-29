(() => {
  'use strict';

  const panel = document.querySelector('[data-yakovlev-testing]');
  if (!panel) return;
  const content = panel.querySelector('[data-yakovlev-content]');
  const feedback = panel.querySelector('[data-yakovlev-feedback]');
  const alert = feedback.querySelector('.form-alert');
  const mark = alert.querySelector('.alert-mark');
  const message = feedback.querySelector('.alert-body-title');
  const refresh = feedback.querySelector('[data-yakovlev-refresh]');
  const dialog = panel.querySelector('#yakovlev-progress');
  const phase = dialog.querySelector('[data-progress-state]');
  const total = dialog.querySelector('[data-progress-total]');
  const steps = dialog.querySelector('tbody');
  const closeProgress = dialog.querySelector('[data-dialog-close]');
  const streamType = 'text/event-stream';
  let busy = false;
  let needsRefresh = false;
  let statusTimer;
  const checked = new Set();

  function announce(text, error = false) {
    feedback.hidden = !text;
    alert.classList.toggle('alert-error', error);
    alert.classList.toggle('alert-info', !error);
    mark.textContent = error ? '×' : 'i';
    message.textContent = text;
    refresh.parentElement.hidden = !needsRefresh;
  }

  function duration(ms) {
    if (ms < 1000) return Math.max(0, Math.round(ms)) + ' мс';
    const tenths = Math.floor(Math.max(0, ms) / 100);
    const seconds = Math.floor(tenths / 10);
    const minutes = Math.floor(seconds / 60);
    return (minutes ? minutes + ' мин ' : '') + (seconds % 60) + ',' + (tenths % 10) + ' с';
  }

  function openProgress(label) {
    const started = performance.now();
    let current = null;
    dialog.querySelector('h2').textContent = label || 'Ход операции';
    closeProgress.disabled = true;
    phase.className = '';
    phase.textContent = 'Проверяем состояние прогона…';
    steps.replaceChildren();
    function tick() {
      total.textContent = duration(performance.now() - started);
      if (current) current.time.textContent = duration(performance.now() - current.started);
    }
    tick();
    dialog.showModal();
    const timer = setInterval(tick, 100);
    return {
      receive(event) {
        if (event.type === 'step') {
          const row = steps.insertRow();
          const name = document.createElement('th');
          name.scope = 'row';
          name.textContent = event.label;
          row.append(name);
          const state = row.insertCell();
          state.textContent = 'Выполняется';
          current = {state, time: row.insertCell(), started: performance.now()};
          phase.textContent = 'Текущий шаг — ' + event.label;
          tick();
          row.scrollIntoView({block: 'nearest'});
        } else if (event.type === 'step-end' && current) {
          current.time.textContent = duration(event.durationMs);
          current.state.textContent = event.failed ? 'Ошибка' : 'Завершён';
          current.state.className = event.failed ? 'registry-ui-error' : 'registry-ui-success';
          current = null;
        }
      },
      finish(text, error) {
        clearInterval(timer);
        tick();
        if (current) current.state.textContent = 'Результат не подтверждён';
        phase.textContent = text;
        phase.className = error ? 'registry-ui-error' : 'registry-ui-success';
        closeProgress.disabled = false;
        closeProgress.focus({preventScroll: true});
      },
    };
  }

  async function readProgress(response, progress) {
    const reader = response.body.getReader();
    const decoder = new TextDecoder();
    let pending = '';
    let result = null;
    for (;;) {
      const {done, value} = await reader.read();
      pending += decoder.decode(value, {stream: !done});
      const lines = pending.split('\n');
      pending = lines.pop();
      for (const line of lines) {
        if (!line.startsWith('data: ')) continue;
        const event = JSON.parse(line.slice(6));
        if (event.type === 'finish') {
          result = {streamed: true, status: event.status, error: event.message, failed: event.failed};
          if (event.status === 200) phase.textContent = 'Обновляем таблицу…';
        } else {
          progress.receive(event);
        }
      }
      if (done) return result;
    }
  }

  async function load(url, body = null, progress = null) {
    try {
      const response = await fetch(url, {
        method: body ? 'POST' : 'GET', body, cache: 'no-store',
        headers: { 'X-Requested-With': 'ERP-Fetch', Accept: progress ? streamType : 'text/html' },
      });
      if (progress && response.headers.get('Content-Type')?.startsWith(streamType)) return await readProgress(response, progress);
      const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
      return {
        status: response.status,
        content: response.ok ? doc.querySelector('[data-yakovlev-content]') : null,
        error: doc.querySelector('[role="alert"]')?.textContent.trim(),
        signIn: response.redirected && new URL(response.url).pathname === '/login',
      };
    } catch {
      return null;
    }
  }

  function render(next, rowIndex, chooseBase) {
    const restoreFocus = panel.contains(document.activeElement) || document.activeElement === document.body;
    const scrollLeft = content.querySelector('.table-scroll')?.scrollLeft || 0;
    content.replaceChildren(...next.childNodes);
    window.PlanexRegistry?.textRoles(content);
    const scroll = content.querySelector('.table-scroll');
    if (scroll) scroll.scrollLeft = scrollLeft;
    if (restoreFocus) {
      const target = chooseBase ? content.querySelector('[data-yakovlev-environment] select')
        : content.querySelector('table')?.rows[rowIndex]?.querySelector('button:enabled');
      (target || content.querySelector('#yakovlev-test-results'))?.focus({ preventScroll: true });
    }
  }

  async function request(url, { body = null, submitter = null, chooseBase = false, background = false } = {}) {
    if (busy) return;
    busy = true;
    const rowIndex = submitter?.closest('tr')?.rowIndex;
    submitter?.closest('dialog[open]')?.close();
    const progress = body && !background ? openProgress(submitter?.textContent.trim()) : null;
    let conclusion = 'Действие завершено. Результат в таблице.';
    let failed = false;
    const report = (text, error = false) => {
      conclusion = text;
      failed = error;
      announce(text, error);
    };
    const controls = [...content.querySelectorAll('button:enabled, select:enabled')];
    controls.forEach(control => { control.disabled = true; });
    refresh.disabled = true;
    content.setAttribute('aria-busy', 'true');
    announce(background ? 'Проверяем результат в 1С…' : (body ? 'Выполняем действие…' : 'Обновляем данные…'));
    try {
      const result = await load(url, body, progress);
      if (result?.streamed && result.status === 200) {
        const fresh = await load(url);
        needsRefresh = !fresh?.content;
        if (fresh?.content) render(fresh.content, rowIndex, false);
        conclusion = result.error;
        failed = result.failed || needsRefresh;
        if (needsRefresh) report(conclusion + ' Не удалось обновить таблицу. Обновите данные.', true);
        else announce('');
        return;
      }
      if (result?.content) {
        needsRefresh = false;
        render(result.content, rowIndex, chooseBase);
        if (chooseBase) history.replaceState(history.state, '', url);
        announce('');
        return;
      }
      if (result?.signIn) {
        needsRefresh = true;
        report('Сеанс закончился. Войдите в ERP и обновите данные прогона.', true);
        return;
      }
      if (body && (!result || result.status >= 500 || [403, 409].includes(result.status))) {
        const fresh = await load(url);
        needsRefresh = !fresh?.content;
        if (fresh?.content) render(fresh.content, rowIndex, false);
        if (result?.status === 409) {
          const changed = !result.error || result.error.includes('Обновите страницу');
          report(changed
            ? (needsRefresh ? 'Состояние прогона изменилось. Обновите данные.' : 'Состояние прогона изменилось. Данные в таблице обновлены.')
            : result.error, true);
        } else if (result?.status === 403) {
          report(result.error?.includes('Сессия формы')
            ? 'Сессия формы истекла. Проверьте актуальные данные прогона.' : (result.error || 'Недостаточно прав для действия.'), true);
        } else {
          report('Подтверждение действия не получено. Проверьте состояние прогона перед следующим действием.', true);
        }
        return;
      }
      report(result?.error || 'Не удалось обновить данные. Повторите загрузку.', true);
    } finally {
      content.removeAttribute('aria-busy');
      controls.forEach(control => {
        control.disabled = needsRefresh && !!control.closest('[data-yakovlev-actions]');
      });
      refresh.disabled = false;
      busy = false;
      progress?.finish(conclusion, failed);
      scheduleStatusCheck();
    }
  }

  function scheduleStatusCheck() {
    clearTimeout(statusTimer);
    const pending = content.querySelector('[data-yakovlev-pending]');
    const key = pending?.dataset.yakovlevPending;
    if (!key || checked.has(key) || needsRefresh) return;
    statusTimer = setTimeout(() => {
      if (busy || dialog.open || content.querySelector('#yakovlev-upd-retry[open]') || document.hidden) {
        scheduleStatusCheck();
        return;
      }
      const form = pending.closest('form');
      if (!form?.isConnected) return;
      checked.add(key);
      const body = new FormData(form);
      body.set('test_action', 'reconcile');
      void request(new URL(form.action, location.href), { body, background: true });
    }, 30000);
  }

  panel.addEventListener('submit', event => {
    const form = event.target;
    const chooseBase = form.matches('[data-yakovlev-environment]');
    if (!chooseBase && !form.matches('[data-yakovlev-actions]')) return;
    event.preventDefault();
    if (busy || (!chooseBase && needsRefresh)) return;
    const url = new URL(form.action, location.href);
    const data = new FormData(form);
    if (chooseBase) {
      url.search = new URLSearchParams(data);
      void request(url, { chooseBase });
    } else if (event.submitter?.name === 'test_action') {
      data.set('test_action', event.submitter.value);
      void request(url, { body: data, submitter: event.submitter });
    }
  });
  refresh.addEventListener('click', () => {
    const url = new URL(content.querySelector('[data-yakovlev-actions]').action, location.href);
    void request(url);
  });
  dialog.addEventListener('cancel', event => {
    if (busy) event.preventDefault();
  });
  scheduleStatusCheck();
})();
