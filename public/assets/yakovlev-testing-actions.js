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
  const progressUI = window.PlanexOperationProgress;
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

  async function load(url, body = null, progress = null) {
    try {
      const response = await fetch(url, {
        method: body ? 'POST' : 'GET', body, cache: 'no-store',
        headers: { 'X-Requested-With': 'ERP-Fetch', Accept: progress ? progressUI.streamType : 'text/html' },
      });
      if (progress && response.headers.get('Content-Type')?.startsWith(progressUI.streamType)) {
        const result = await progressUI.read(response, progress);
        if (result?.status === 200) progress.setState('Обновляем таблицу…');
        return result && {...result, streamed: true, error: result.message};
      }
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
    const progress = body && !background ? progressUI.open(dialog, submitter?.textContent.trim(), 'Проверяем состояние прогона…') : null;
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
      if (busy || dialog.open || content.querySelector('dialog[open]') || document.hidden) {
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
