'use strict';
(() => {
  const streamType = 'text/event-stream';
  function duration(ms) {
    if (ms < 1000) return Math.max(0, Math.round(ms)) + ' мс';
    const tenths = Math.floor(Math.max(0, ms) / 100);
    const seconds = Math.floor(tenths / 10);
    const minutes = Math.floor(seconds / 60);
    return (minutes ? minutes + ' мин ' : '') + (seconds % 60) + ',' + (tenths % 10) + ' с';
  }

  function openProgress(dialog, label, initialMessage, recordedElapsedMs = null, {dismissible = false} = {}) {
    const phase = dialog.querySelector('[data-progress-state]');
    const total = dialog.querySelector('[data-progress-total]');
    const summary = dialog.querySelector('[data-progress-summary]');
    const tableScroll = dialog.querySelector('.table-scroll');
    const steps = dialog.querySelector('tbody');
    const closeProgress = dialog.querySelector('[data-dialog-close]');
    let started = performance.now() - (recordedElapsedMs ?? 0);
    let current = null;
    dialog.querySelector('h2').textContent = label || 'Ход операции';
    closeProgress.disabled = !dismissible;
    dialog.oncancel = event => { if (closeProgress.disabled) event.preventDefault(); };
    phase.className = '';
    phase.textContent = initialMessage;
    if (summary) summary.textContent = '';
    steps.replaceChildren();
    tableScroll.scrollTop = 0;
    function tick() {
      const now = performance.now();
      total.textContent = duration(now - started);
      if (current) {
        const stepStart = current.elapsed === null ? current.started : started + current.elapsed;
        current.time.textContent = duration(now - stepStart);
      }
    }
    tick();
    dialog.showModal();
    const timer = setInterval(() => {
      if (dialog.open && dialog.isConnected) tick();
      else clearInterval(timer);
    }, 100);
    return {
      receive(event) {
        if (event.type === 'step' || event.type === 'note') {
          const row = steps.insertRow();
          const name = document.createElement('th');
          name.scope = 'row';
          name.textContent = event.label;
          row.append(name);
          const state = row.insertCell();
          const time = row.insertCell();
          if (event.type === 'note') {
            state.textContent = event.result;
            state.className = event.failed ? 'registry-ui-error' : (event.attention ? '' : 'registry-ui-success');
            time.textContent = '—';
          } else {
            state.textContent = 'Выполняется';
            current = {state, time, started: performance.now(),
              elapsed: recordedElapsedMs === null ? null : event.elapsedMs};
            phase.textContent = 'Текущий шаг — ' + event.label;
            tick();
          }
          if (dialog.open) tableScroll.scrollTop = tableScroll.scrollHeight;
        } else if (event.type === 'step-end' && current) {
          current.time.textContent = duration(event.durationMs);
          current.state.textContent = event.failed ? 'Ошибка' : 'Завершён';
          current.state.className = event.failed ? 'registry-ui-error' : 'registry-ui-success';
          current = null;
        }
      },
      syncElapsed(ms) {
        started = performance.now() - ms;
        tick();
      },
      setState(text) { phase.textContent = text; },
      setSummary(text) { if (summary) summary.textContent = text; },
      finish(text, error, elapsedMs = null, attention = false) {
        clearInterval(timer);
        tick();
        if (elapsedMs !== null) total.textContent = duration(elapsedMs);
        if (current) current.state.textContent = 'Результат не подтверждён';
        phase.textContent = text;
        phase.className = error ? 'registry-ui-error' : (attention ? '' : 'registry-ui-success');
        closeProgress.disabled = false;
        if (dialog.open) closeProgress.focus({preventScroll: true});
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
          result = event;
        } else {
          progress.receive(event);
        }
      }
      if (done) return result;
    }
  }

  window.PlanexOperationProgress = {open: openProgress, read: readProgress, streamType};
})();
