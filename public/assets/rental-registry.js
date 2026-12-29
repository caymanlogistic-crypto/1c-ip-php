'use strict';
// Presentation-only registry refresh. Filtering and business completion targets come from PHP.
(() => {
  const completionPaths = new Set(['contracts','booking-list','contracts-active','contracts-completed','approvals','templates','invoices','invoice-list','reconciliation','parties','organization','cadastre','objects','operations','errors','journal','summary','document-schedule','upd'].map(page=>'/rental/'+page));
  let pending = null;
  let generation = 0;
  let searchTimer = null;
  let savedFeedback = null;
  let closingRunning = false;
  let startingBatch = false;
  const exchangeChecks = new WeakMap();
  const issuePolls = new WeakSet();
  const issueStatuses = new WeakMap();
  const backgroundActions = new Set(['upd.closing-batch','upd.closing-sample','upd.closing-sample-rollback','upd.closing-batch-rollback']);
  const exchangeLabels = {
    pending:'Не проверен', checking:'Проверяется…', confirmed:'Подтверждён',
    not_connected:'Нет действующего обмена', ambiguous:'Нужно сверить ящик', requisites:'Нужны ИНН и КПП',
    unavailable:'Не удалось проверить',
  };

  function checkExchange(dialog) {
    const container = dialog.querySelector('[data-upd-exchange-url]');
    if (!container || exchangeChecks.has(dialog)) return;
    const rowsByParty = new Map();
    for (const cell of container.querySelectorAll('[data-upd-exchange-party]')) {
      const id = cell.dataset.updExchangeParty;
      if (cell.dataset.exchangeState && cell.dataset.exchangeState !== 'pending') continue;
      const rows = rowsByParty.get(id) || [];
      rows.push(cell);
      rowsByParty.set(id, rows);
    }
    const ids = [...rowsByParty.keys()];
    const batchSize = Number(container.dataset.updExchangeBatch);
    if (!ids.length || !Number.isInteger(batchSize) || batchSize < 1) return;
    const url = localURL(container.dataset.updExchangeUrl);
    const check = {stopped:false, pending:null};
    const setState = (id, status) => {
      for (const cell of rowsByParty.get(id)) {
        cell.dataset.exchangeState = status;
        cell.textContent = exchangeLabels[status];
        cell.classList.toggle('registry-ui-success', status === 'confirmed');
        cell.classList.toggle('registry-ui-error', ['ambiguous','unavailable'].includes(status));
      }
    };
    exchangeChecks.set(dialog, check);
    check.pending = (async () => {
      for (let offset = 0; offset < ids.length && dialog.open && dialog.isConnected && !check.stopped; offset += batchSize) {
        const batch = ids.slice(offset, offset + batchSize);
        url.searchParams.set('parties', batch.join(','));
        batch.forEach(id => setState(id, 'checking'));
        let statuses;
        try {
          const response = await fetch(url, {headers:{Accept:'application/json'},cache:'no-store',signal:AbortSignal.timeout(45000)});
          if (response.status === 409) {
            batch.forEach(id => setState(id, 'pending'));
            break;
          }
          if (response.ok) statuses = (await response.json()).statuses;
        } catch { /* The next group can still be checked. */ }
        for (const id of batch) {
          const status = statuses?.[id];
          setState(id, Object.hasOwn(exchangeLabels, status) ? status : 'unavailable');
        }
      }
    })().finally(() => exchangeChecks.delete(dialog));
  }

  function showBatchError(dialog, message) {
    const alert = dialog.querySelector('[data-upd-batch-error]');
    if (!alert) return;
    alert.hidden = !message;
    alert.querySelector('.alert-body-title').textContent = message;
  }

  function selectedIssues(root) {
    return [...root.querySelectorAll('[data-upd-choice]:checked')].map(choice => choice.value);
  }

  function sampleIds(root, selection = []) {
    const parties = new Map();
    for (const cell of root.querySelectorAll('[data-upd-sample-id]')) {
      if (selection.length && !selection.includes(cell.dataset.updSampleId)) continue;
      if (!['confirmed','not_connected'].includes(cell.dataset.exchangeState)) continue;
      if (cell.closest('tr').querySelector('[data-upd-issue-unavailable="1"]')) continue;
      if (!parties.has(cell.dataset.updExchangeParty)) parties.set(cell.dataset.updExchangeParty, cell.dataset.updSampleId);
    }
    return [...parties.values()].slice(0,Number(root.dataset.updSampleSize));
  }

  function setActionLabel(form, label) {
    const button = form.querySelector('button');
    if (button.textContent.trim() === label) return;
    button.textContent = label;
    form.dataset.confirmLabel = label;
    form.dataset.confirmTitle = label;
  }

  function updateClosingDate(form, value) {
    if (!form.hasAttribute('data-upd-date-prompt')) return;
    form.elements.document_date.value = value;
    const note = form.dataset.updResume === '1' ? ' Очередь продолжится с сохранёнными датами.'
      : (value ? ' Дата УПД · ' + value.split('-').reverse().join('.') + '.' : ' Укажите дату УПД.');
    const selection = form.elements.selected_ids?.value;
    form.dataset.confirm = form.dataset.updDatePrompt + (selection ? ' Выбрано счетов ' + selection.split(',').length + '.' : '') + note;
  }

  document.addEventListener('input', event => {
    const field = event.target;
    if (!field.matches('[data-upd-date-picker]')) return;
    for (const form of field.closest('dialog').querySelectorAll('[data-upd-date-prompt]')) updateClosingDate(form, field.value);
  });

  document.addEventListener('change', event => {
    if (!event.target.matches('[data-upd-choice]')) return;
    const root = event.target.closest('[data-upd-issue-url]');
    updateClosingChoices(root, root.closest('dialog'), issueStatuses.get(root));
  });

  function updateClosingChoices(root, dialog, data) {
    const active = ['starting','running'].includes(data?.batch?.state);
    const locked = active || startingBatch || closingRunning;
    const field = dialog.querySelector('[data-upd-date-picker]');
    const releaseAvailable = data?.releaseAvailable ?? Boolean(field);
    const choices = [...root.querySelectorAll('[data-upd-choice]')];
    let invalidSelection = false;
    for (const choice of choices) {
      const available = !choice.closest('tr').querySelector('[data-upd-issue-unavailable="1"]');
      if (choice.checked && !available) invalidSelection = true;
      choice.disabled = locked || !releaseAvailable || (!available && !choice.checked);
    }
    const selection = selectedIssues(root);
    const trialForm = dialog.querySelector('#upd-closing-trial');
    trialForm.elements.id.value = selection.length === 1 ? selection[0] : '';
    const trialAvailable = data?.trialAvailable ?? (root.dataset.updTrialAvailable === '1');
    trialForm.querySelector('button').disabled = locked || !trialAvailable || selection.length !== 1 || invalidSelection;

    const selectedForm = dialog.querySelector('[data-upd-selected-batch]');
    const batchForm = dialog.querySelector('[data-upd-closing-action="upd.closing-batch"]:not([data-upd-selected-batch])');
    if (batchForm && selectedForm) {
      const pending = data?.pending ?? (batchForm.dataset.updResume === '1');
      const hasReady = choices.some(choice => !choice.disabled);
      batchForm.hidden = selection.length > 0 && !pending;
      batchForm.querySelector('button').disabled = locked || !releaseAvailable || (!pending && !hasReady);
      setActionLabel(batchForm, pending ? batchForm.dataset.updBatchResume : batchForm.dataset.updBatchStart);
      batchForm.dataset.updResume = pending ? '1' : '0';
      updateClosingDate(batchForm, field?.value || '');
      selectedForm.hidden = !batchForm.hidden;
      selectedForm.elements.selected_ids.value = selection.join(',');
      selectedForm.querySelector('button').disabled = locked || pending || !releaseAvailable || invalidSelection
        || !selection.length || selection.length > Number(root.dataset.updSelectionLimit);
      updateClosingDate(selectedForm, field?.value || '');
    }

    const sampleForm = dialog.querySelector('[data-upd-closing-action="upd.closing-sample"]');
    const rollbackForm = dialog.querySelector('[data-upd-closing-action="upd.closing-sample-rollback"]');
    const samplePending = data?.sample.pending ?? (sampleForm.dataset.updResume === '1');
    const sampleStarted = data?.sample.started ?? !rollbackForm.hidden;
    const sampleReady = data?.sample.ready ?? releaseAvailable;
    const sampleSize = Number(root.dataset.updSampleSize);
    const canSample = samplePending || (!sampleStarted && !invalidSelection
      && (!selection.length || selection.length === sampleSize) && sampleIds(root, selection).length === sampleSize);
    sampleForm.querySelector('button').disabled = locked || !sampleReady || !canSample;
    setActionLabel(sampleForm, samplePending ? 'Продолжить пробу на 5 контрагентов' : 'Пробный выпуск на 5 контрагентов');
    sampleForm.dataset.updResume = samplePending ? '1' : '0';
    updateClosingDate(sampleForm, field?.value || '');
    rollbackForm.hidden = !sampleStarted;
    rollbackForm.querySelector('button').disabled = locked || !sampleReady;
    const batchRollbackForm = dialog.querySelector('[data-upd-rollback-prompt]');
    if (batchRollbackForm) {
      const {batchRollback} = data || {};
      if (batchRollback && !document.getElementById('confirm-message')?.closest('dialog')?.open) {
        batchRollbackForm.hidden = !batchRollback.token;
        batchRollbackForm.elements.rollback_token.value = batchRollback.token || '';
        batchRollbackForm.dataset.confirm = batchRollbackForm.dataset.updRollbackPrompt
          + ' Счетов к обработке: ' + batchRollback.count + '.';
      }
      batchRollbackForm.querySelector('button').disabled = locked || !releaseAvailable;
    }
    for (const retry of dialog.querySelectorAll('[data-upd-batch-row] button')) retry.disabled = locked;
  }

  function applyIssueStatus(root, dialog, data) {
    for (const cell of root.querySelectorAll('[data-upd-issue-id],[data-upd-registry-issue]')) {
      const id = cell.dataset.updIssueId || cell.dataset.updRegistryIssue;
      const record = data.rows?.[id];
      if (!record || cell.dataset.updIssueVersion === record.version) continue;
      cell.dataset.updIssueVersion = record.version;
      if (cell.hasAttribute('data-upd-issue-id')) {
        cell.dataset.updIssueUnavailable = record.selectable ? '0' : '1';
        cell.innerHTML = record.html;
        if (typeof record.party === 'string') {
          const row = cell.closest('tr');
          const party = row.querySelector('[data-upd-issue-party]');
          const wasSelected = party.querySelector('[data-upd-choice]:checked');
          party.innerHTML = record.party;
          if (record.selectable && wasSelected) party.querySelector('[data-upd-choice]').checked = true;
          const exchange = row.querySelector('[data-upd-exchange-party]');
          if (record.selectable) exchange.dataset.updSampleId = id;
          else delete exchange.dataset.updSampleId;
        }
      } else cell.innerHTML = record.registry;
    }
    if (!dialog || closingRunning) return;
    issueStatuses.set(root, data);
    const active = ['starting','running'].includes(data.batch?.state);
    const queueFooter = dialog.querySelector('[data-upd-queue-footer]');
    if (queueFooter) {
      const finishedRollback = data.batch?.kind === 'batch-rollback' && data.batch.state === 'finished';
      queueFooter.hidden = !active && !finishedRollback;
      if (active || finishedRollback) {
        const {kind, processed, total, errors} = data.batch;
        const action = finishedRollback ? 'Откат УПД завершён'
          : (kind.endsWith('-rollback') ? 'Откат УПД' : 'Выпуск УПД');
        queueFooter.querySelector('.alert-body-title').textContent =
          action + ' · Обработано ' + processed + ' из ' + total + (errors ? ' · ошибок ' + errors : '');
        queueFooter.querySelector('.alert-body-sub').hidden = finishedRollback;
      }
    }
    if (!startingBatch && active) showBatchError(dialog, '');
    if (!startingBatch && data.batch?.state === 'paused' && data.batch.notice) showBatchError(dialog, data.batch.notice);
    updateClosingChoices(root, dialog, data);
    if (!active && !startingBatch) checkExchange(dialog);
  }

  async function pollIssues(root) {
    if (issuePolls.has(root)) return;
    issuePolls.add(root);
    const dialog = root.closest('dialog');
    const url = localURL(root.dataset.updIssueUrl);
    try {
      while (root.isConnected && (!dialog || dialog.open)) {
        try {
          const response = await fetch(url, {headers:{Accept:'application/json'},cache:'no-store',signal:AbortSignal.timeout(8000)});
          if (response.status === 401 || response.status === 403 || response.redirected) return;
          if (response.ok && root.isConnected) applyIssueStatus(root, dialog, await response.json());
        } catch { /* Refresh the saved status after the connection returns. */ }
        await new Promise(resolve => setTimeout(resolve, 2500));
      }
    } finally {
      issuePolls.delete(root);
    }
  }

  function observeIssues(container) {
    for (const root of container.querySelectorAll('[data-upd-issue-url]')) void pollIssues(root);
  }

  document.addEventListener('rental:dialog-open', event => observeIssues(event.target));
  observeIssues(document);

  async function startBatch(dialog, endpoint, body) {
    if (startingBatch) return;
    startingBatch = true;
    const root = dialog.querySelector('[data-upd-issue-url]');
    const exchange = exchangeChecks.get(dialog);
    if (exchange) exchange.stopped = true;
    const buttons = [...dialog.querySelectorAll('[data-upd-closing-action] button:enabled')];
    buttons.forEach(button => { button.disabled = true; });
    showBatchError(dialog, '');
    if (body.get('action') === 'upd.closing-sample') body.set('sample_ids', sampleIds(root, selectedIssues(root)).join(','));
    body.set('command_key', crypto.randomUUID());
    try {
      const response = await fetch(endpoint, {method:'POST',body,headers:{'X-Upd-Closing':'1',Accept:'application/json'},
        signal:AbortSignal.timeout(12000),keepalive:true});
      const result = await response.json();
      if (!response.ok || result.failed) throw new Error(result.message || 'Не удалось запустить очередь УПД.');
    } catch (error) {
      const message = error instanceof TypeError || error.name === 'TimeoutError' || error instanceof SyntaxError
        ? 'Связь прервалась. ERP проверяет, запустилась ли очередь.' : error.message;
      showBatchError(dialog, message);
    } finally {
      startingBatch = false;
    }
  }

  async function refreshOnec(form, dialog, progressUI) {
    const button = form.querySelector('button');
    if (button.disabled) return;
    const body = new FormData(form);
    const endpoint = localURL(form.getAttribute('action'));
    const view = new URL(endpoint);
    view.searchParams.set('month',body.get('month'));
    if (body.get('flag') !== 'all') view.searchParams.set('flag',body.get('flag'));
    const progress = progressUI.open(dialog, button.textContent.trim(), 'Подключаемся к 1С…');
    button.disabled = true;
    try {
      const response = await fetch(endpoint,{method:'POST',body,headers:{Accept:progressUI.streamType}});
      const type = response.headers.get('Content-Type') || '';
      const result = type.startsWith(progressUI.streamType) ? await progressUI.read(response,progress) : null;
      if (!result) throw new Error('Refresh result unavailable');
      const updated = response.ok && result.status < 400 && !result.failed;
      progress.finish(result.message,!updated);
      if (updated) {
        window.setTimeout(() => {
          dialog.close();
          location.assign(view);
        },700);
        return;
      }
      dialog.addEventListener('close',() => location.assign(view),{once:true});
      return;
    } catch {
      progress.finish('Связь с ERP прервалась. Проверьте результат в журнале загрузок 1С.',true);
    }
    dialog.addEventListener('close',() => { button.disabled = false; },{once:true});
  }

  document.addEventListener('submit', async event => {
    const refresh = event.target.closest('form[data-upd-refresh]');
    if (refresh) {
      refresh.elements.flag.value = new URLSearchParams(location.search).get('flag') || 'all';
      const dialog = document.getElementById('upd-refresh-progress');
      const progressUI = window.PlanexOperationProgress;
      if (!dialog || !progressUI) return;
      event.preventDefault();
      event.stopImmediatePropagation();
      await refreshOnec(refresh,dialog,progressUI);
      return;
    }
    const form = event.target.closest('form[data-upd-closing-action]');
    if (!form) return;
    event.preventDefault();
    event.stopImmediatePropagation();
    if (closingRunning || startingBatch || form.querySelector('button').disabled) return;
    const action = form.dataset.updClosingAction;
    const endpoint = new URL(form.getAttribute('action'), location.href);
    const dialog = form.closest('dialog');
    const dateField = dialog.querySelector('[data-upd-date-picker]');
    const newRelease = form.hasAttribute('data-upd-date-prompt') && form.dataset.updResume !== '1';
    if (newRelease && !dateField.value) {
      const visibleField = dateField.closest('.field').querySelector('.ui-date-field input') || dateField;
      visibleField.reportValidity();
      visibleField.focus();
      return;
    }
    const body = new FormData(form);
    if (newRelease) body.set('document_date', dateField.value);
    else body.delete('document_date');
    if (backgroundActions.has(action)) {
      await startBatch(dialog, endpoint, body);
      return;
    }
    const view = new URL(endpoint);
    view.search = new URLSearchParams({month: body.get('month'), flag: body.get('flag'), view: 'prepare'}).toString();
    if (dateField?.value) view.searchParams.set('document_date', dateField.value);
    const progressDialog = dialog.querySelector('#upd-closing-progress');
    const buttons = [...dialog.querySelectorAll('[data-upd-closing-action] button')];
    const progressUI = window.PlanexOperationProgress;
    const progress = progressUI.open(progressDialog, event.submitter?.textContent.trim(), 'Проверяем состояние выпуска…');
    const connectionLost = 'Связь с ERP прервалась. Откройте журнал и проверьте сохранённый статус.';
    const request = async () => {
      let response;
      let result;
      try {
        response = await fetch(endpoint, {method:'POST', body, headers:{'X-Upd-Closing':'1', Accept:progressUI.streamType}});
        const type = response.headers.get('Content-Type') || '';
        if (type.startsWith(progressUI.streamType)) result = await progressUI.read(response, progress);
        if (type.includes('application/json')) result = await response.json();
      } catch { throw new Error(connectionLost); }
      if (!result) throw new Error(connectionLost);
      if (!response.ok || result.status >= 400) throw new Error(result.message);
      return result;
    };

    closingRunning = true;
    buttons.forEach(button => { button.disabled = true; });
    try {
      const exchange = exchangeChecks.get(dialog);
      if (exchange) {
        exchange.stopped = true;
        await exchange.pending;
      }
      const result = await request();
      progress.finish(result.message, Boolean(result.failed));
      if (!result.failed && progressDialog.open) {
        const autoClose = setTimeout(() => {
          if (progressDialog.isConnected && progressDialog.open) progressDialog.close();
        }, 4000);
        progressDialog.addEventListener('close', () => clearTimeout(autoClose), {once:true});
      }
    } catch (error) {
      progress.finish(error.message, true);
    } finally {
      progressDialog.addEventListener('close', () => location.assign(view), {once:true});
    }
  }, true);

  function localURL(value) {
    const url = new URL(value, location.href);
    if (url.origin !== location.origin) throw new Error('Недоступный адрес.');
    return url;
  }

  function setGroup(button, expanded) {
    if (button.hasAttribute('data-registry-disclosure')) {
      window.PlanexRegistry.setDisclosure(button, expanded);
    }
    button.setAttribute('aria-expanded', String(expanded));
    if (!button.hasAttribute('data-registry-disclosure') && (button.dataset.groupName || ['+','−','–'].includes(button.textContent.trim()))) button.textContent = expanded ? '−' : '+';
    if (!button.hasAttribute('data-registry-disclosure') && button.dataset.groupName) button.setAttribute('aria-label', (expanded ? 'Свернуть ' : 'Развернуть ')+button.dataset.groupName);
    for (const row of document.querySelectorAll('[data-rental-invoice-group]')) {
      if (row.dataset.rentalInvoiceGroup === button.dataset.rentalToggleGroup) row.hidden = !expanded;
    }
  }

  function savedInvoice(value) {
    if (!/^\d+$/.test(String(value))) return;
    if (savedFeedback) {
      clearTimeout(savedFeedback.timer);
      savedFeedback.row.classList.remove('registry-ui-save-flash');
      savedFeedback = null;
    }
    const workspace = document.getElementById('workspace');
    const row = [...workspace.querySelectorAll('tr[data-row-key]')].find(item => item.dataset.rowKey === 'invoice:' + value);
    if (!row) return; // The current server filter may legitimately hide the saved record.
    if (row.dataset.rentalInvoiceGroup) {
      const button = [...workspace.querySelectorAll('[data-rental-toggle-group]')].find(item => item.dataset.rentalToggleGroup === row.dataset.rentalInvoiceGroup);
      if (button) setGroup(button, true);
    }
    const feedback = {row, timer: null};
    savedFeedback = feedback;
    requestAnimationFrame(() => requestAnimationFrame(() => {
      if (savedFeedback !== feedback || !row.isConnected) return;
      row.classList.add('registry-ui-save-flash');
      const rect = row.getBoundingClientRect();
      const bounds = workspace.getBoundingClientRect();
      const heading = row.closest('table').tHead.getBoundingClientRect();
      if (rect.top < Math.max(bounds.top, heading.bottom) || rect.bottom > Math.min(innerHeight, bounds.bottom)) {
        row.scrollIntoView({block: 'nearest', inline: 'nearest', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth'});
      }
      feedback.timer = setTimeout(() => {
        row.classList.remove('registry-ui-save-flash');
        if (savedFeedback === feedback) savedFeedback = null;
      }, 1600);
    }));
  }

  async function load(value, options = {}) {
    const url = localURL(value);
    if (options.completion && !completionPaths.has(url.pathname)) throw new Error('Неизвестный реестр завершения операции.');
    pending?.abort();
    const abort = new AbortController();
    pending = abort;
    const revision = ++generation;
    const workspace = document.getElementById('workspace');
    const groups = new Map([...workspace.querySelectorAll('[data-rental-toggle-group]')].map(button=>[button.dataset.rentalToggleGroup,button.getAttribute('aria-expanded')==='true']));
    const focused = workspace.contains(document.activeElement) ? document.activeElement : null;
    const focus = focused ? {id:focused.id,name:focused.name,tag:focused.tagName,type:focused.type,start:focused.selectionStart,end:focused.selectionEnd} : null;
    const scroll = {top:workspace.scrollTop,left:workspace.scrollLeft};
    const updTableLeft = options.response && workspace.querySelector('[data-upd-list] .table-scroll')?.scrollLeft;
    const headers = {'X-Requested-With':'ERP-Fetch',Accept:'text/html'};
    if (url.pathname==='/rental/objects') headers['X-Rental-Objects-Fragment']='1';
    const response = options.response ?? await fetch(url, {signal:abort.signal,headers});
    const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
    if (!response.ok) throw new Error(doc.querySelector('[role=alert]')?.textContent.trim() || 'Не удалось обновить реестр.');
    const replacement = doc.querySelector('#workspace');
    if (!replacement) throw new Error('Сеанс завершён. Войдите снова.');
    if (revision !== generation) return false;
    for (const root of workspace.querySelectorAll('[data-registry-id]')) window.PlanexRegistry?.unmount(root);
    workspace.replaceChildren(...replacement.childNodes);
    observeIssues(workspace);
    const noticeProjection=doc.querySelector('#rental-notices-bootstrap');
    if(noticeProjection)window.dispatchEvent(new CustomEvent('rental:notices',{detail:JSON.parse(noticeProjection.textContent)}));
    for (const root of workspace.querySelectorAll('[data-registry-id]')) window.PlanexRegistry?.mount(root, {managedMarkup:root.hasAttribute('data-registry-managed-markup')});
    for (const button of workspace.querySelectorAll('[data-rental-toggle-group]')) {
      if (groups.has(button.dataset.rentalToggleGroup)) setGroup(button, groups.get(button.dataset.rentalToggleGroup));
    }
    window.PlanexInterfaceDesign?.mount(workspace);
    history.replaceState(null, '', url.pathname+url.search);
    if (options.preserve) {
      const target = focus && [...workspace.querySelectorAll('input,select,button')].find(node=>focus.id ? node.id===focus.id : node.name===focus.name && node.tagName===focus.tag && node.type===focus.type);
      if (target) {
        target.focus({preventScroll:true});
        if (typeof target.setSelectionRange==='function' && focus.start!==null) {
          try { target.setSelectionRange(focus.start,focus.end); } catch { /* Non-text controls have no caret. */ }
        }
      }
      workspace.scrollTop = scroll.top;
      workspace.scrollLeft = scroll.left;
      if (updTableLeft) {
        const table = workspace.querySelector('[data-upd-list] .table-scroll');
        if (table) table.scrollLeft = updTableLeft;
      }
    }
    if (options.savedInvoice) savedInvoice(options.savedInvoice);
    return true;
  }

  function fromForm(form, submitter = null, latestFilters = null) {
    if (!form.isConnected) return;
    const url = localURL(form.getAttribute('action') || location.href);
    url.search = '';
    const data = new FormData(form, submitter);
    if (latestFilters) {
      // Invoice tabs preserve the values currently typed, before debounce refresh.
      for (const [name,value] of Object.entries(latestFilters)) data.set(name, value);
    }
    if (data.get('reset') === '1' && ['/rental/invoices','/rental/invoice-list','/rental/payments'].includes(url.pathname)) {
      for (const name of ['q','party','issued_month','rental_month','payment_month']) data.delete(name);
    }
    for (const [key,value] of data) if (key!=='_csrf' && typeof value==='string') url.searchParams.append(key,value);
    load(url, {preserve:true}).catch(error=>{
      if (error.name!=='AbortError') window.PlanexNotifications?.show({tone:'danger',message:error.message});
    });
  }

  function filterUpd(form, button) {
    const list = document.querySelector('[data-upd-list]');
    const tbody = list?.querySelector('tbody');
    if (!tbody || button?.name!=='flag') return false;
    const flag = button.value;
    const rows = [...tbody.querySelectorAll('[data-upd-group]')];
    rows.sort((a,b)=>{
      if (flag==='figures') {
        const priority = Number(b.hasAttribute('data-upd-amount-issue'))-Number(a.hasAttribute('data-upd-amount-issue'));
        if (priority) return priority;
      }
      return Number(a.dataset.updPosition)-Number(b.dataset.updPosition);
    });
    let visible = 0;
    const empty = tbody.querySelector('[data-registry-empty]');
    for (const row of rows) {
      const group = row.dataset.updGroup;
      row.hidden = flag!=='all' && group!==flag && !(flag==='review' && ['resolved','ready'].includes(group));
      if (!row.hidden) visible++;
      tbody.insertBefore(row,empty);
    }
    empty.hidden = visible!==0;
    for (const summary of list.querySelectorAll('[data-upd-totals]')) {
      summary.hidden = summary.dataset.updTotals!==flag;
    }
    const prepare = list.querySelector('[data-upd-prepare]');
    if (prepare) {
      prepare.hidden = flag!=='review' && !(flag==='all' && prepare.hasAttribute('data-upd-prepare-all'));
      prepare.querySelector('a').textContent = flag==='review'
        ? prepare.dataset.updPrepareLabelReview : prepare.dataset.updPrepareLabelAll;
      prepare.parentElement.toggleAttribute('data-upd-toolbar-with-draft', !prepare.hidden);
    }
    for (const link of list.querySelectorAll('a[data-rental-open]')) {
      const url = localURL(link.href);
      if (url.pathname!=='/rental/upd') continue;
      if (flag==='all') url.searchParams.delete('flag');
      else url.searchParams.set('flag',flag);
      link.href = link.dataset.rentalOpen = url.pathname + url.search;
    }
    for (const tab of form.querySelectorAll('button[name="flag"]')) {
      tab.classList.toggle('is-active',tab===button);
      tab.setAttribute('aria-pressed',String(tab===button));
    }
    const url = localURL(location.href);
    if (flag==='all') url.searchParams.delete('flag');
    else url.searchParams.set('flag',flag);
    history.replaceState(null,'',url);
    return true;
  }

  function filterEmployee(row) {
    const role = row.dataset.rentalEmployeeFilter;
    if (!['manager','lawyer','accountant','director'].includes(role)) return;
    const form = document.querySelector('form[data-rental-error-filter]');
    const actor = form?.querySelector('select[name="actor"]');
    const flag = form?.querySelector('input[type="hidden"][name="flag"]');
    if (!form || form.closest('dialog') || !actor || !flag
        || ![...actor.options].some(option=>option.value===role)) return;
    actor.value = role;
    flag.value = 'all';
    clearTimeout(searchTimer);
    // Submit the current form, including text entered before debounce fires.
    fromForm(form);
  }

  document.addEventListener('dblclick', event=>{
    const row = event.target.closest('[data-rental-employee-filter]');
    if (row && !event.target.closest('a,button,input,select,textarea')) {
      event.preventDefault();
      filterEmployee(row);
    }
  });
  document.addEventListener('keydown', event=>{
    const form = event.target.closest('form[data-rental-registry-filter]');
    if (event.key==='Enter' && event.target.matches('.registry-ui-search') && form && !form.closest('dialog')) {
      // Enter searches; it must not implicitly activate the first submit button (reset).
      event.preventDefault();
      clearTimeout(searchTimer);
      fromForm(form);
      return;
    }
    const row = event.target.closest('[data-rental-employee-filter]');
    if (row && event.key==='Enter' && event.target===row) {
      event.preventDefault();
      filterEmployee(row);
    }
  });

  const officeShareFormat = new Intl.NumberFormat('ru-RU', {
    minimumFractionDigits:2, maximumFractionDigits:2, useGrouping:false,
  });

  function displayOfficeShare(form,row,refreshValue) {
    const mode = form.elements.namedItem('mode').value;
    const value = row.querySelector('[data-share-value]');
    const manual = row.querySelector('[data-share-manual]');
    const areaMode = mode==='area';
    const override = areaMode && manual.value!=='';
    const source = mode==='direct'?'Весь расход':mode==='excluded'?'Исключение':override?'Вручную':'По площади';
    row.querySelector('[data-share-source]').textContent = source;
    row.querySelector('[data-share-reset-wrap]').hidden = !override;
    value.readOnly = !areaMode;
    manual.disabled = row.hidden || !areaMode;
    if (!refreshValue) return;
    if (!areaMode) {
      value.value = mode==='direct'?'100':'0';
    } else if (override) {
      value.value = manual.value.replace('.',',');
    } else {
      const base = Number(form.elements.namedItem('base').value.replace(',','.'));
      const areaOffice = form.elements.namedItem('area_office').value;
      const proposedArea = form.elements.namedItem('area').value.trim().replace(',','.');
      const area = Number(areaOffice===row.dataset.officeShare
        ? proposedArea || row.dataset.shareDefaultArea
        : row.dataset.shareArea);
      value.value = base>0 && area>0 ? officeShareFormat.format(area/base*100) : '';
    }
  }

  document.querySelectorAll('form[data-variable-expense-rule]').forEach(form=>{
    for (const row of form.querySelectorAll('[data-office-share]')) displayOfficeShare(form,row,false);
  });

  document.addEventListener('click', event=>{
    const button = event.target.closest('button[data-share-reset]');
    if (!button) return;
    const row = button.closest('[data-office-share]');
    row.querySelector('[data-share-manual]').value = '';
    displayOfficeShare(button.form,row,true);
    row.querySelector('[data-share-value]').focus();
  });

  document.addEventListener('input', event=>{
    if (event.target.matches('[data-share-value]')) {
      const row = event.target.closest('[data-office-share]');
      row.querySelector('[data-share-manual]').value = event.target.value.trim();
      displayOfficeShare(event.target.form,row,false);
      return;
    }
    const form = event.target.closest('form[data-rental-registry-filter]');
    if (!form || form.closest('dialog') || !event.target.matches('.registry-ui-search')) return;
    generation++;
    pending?.abort();
    clearTimeout(searchTimer);
    searchTimer = setTimeout(()=>fromForm(form), 220);
  });
  document.addEventListener('change', event=>{
    const ruleForm = event.target.closest('form[data-variable-expense-rule]');
    if (ruleForm && event.target.name==='mode') {
      for (const fields of ruleForm.querySelectorAll('[data-rule-mode]')) {
        fields.hidden = fields.dataset.ruleMode!==event.target.value;
        if (fields instanceof HTMLFieldSetElement) fields.disabled = fields.hidden;
      }
    }
    if (ruleForm && event.target.name==='offices[]') {
      for (const row of ruleForm.querySelectorAll('[data-office-share]')) {
        if (row.dataset.officeShare!==event.target.value) continue;
        row.hidden = !event.target.checked;
        displayOfficeShare(ruleForm,row,true);
        break;
      }
    }
    if (ruleForm && ['mode','base','area_office','area'].includes(event.target.name)) {
      for (const row of ruleForm.querySelectorAll('[data-office-share]')) displayOfficeShare(ruleForm,row,true);
    }
    if (ruleForm && event.target.matches('[data-share-value]') && event.target.value.trim()==='') {
      displayOfficeShare(ruleForm,event.target.closest('[data-office-share]'),true);
    }
    const draft = event.target.closest('form[data-upd-draft-limit]');
    if (draft && event.target.matches('input[type="checkbox"]')) {
      const count = draft.querySelectorAll('input[type="checkbox"]:checked').length;
      const save = [...draft.elements].find(control=>control.hasAttribute('data-upd-draft-save'));
      if (save) save.disabled = count===0 || count>Number(draft.dataset.updDraftLimit);
    }
    const form = event.target.closest('form[data-rental-registry-filter]');
    if (form && !form.closest('dialog') && event.target.matches('select,input[type=checkbox],input[type=month]')) fromForm(form);
  });
  document.addEventListener('submit', event=>{
    const form = event.target;
    if (form.matches('form.registry-ui-tabs') && !form.closest('dialog') && location.pathname==='/rental/upd'
        && filterUpd(form,event.submitter)) {
      event.preventDefault();
      return;
    }
    if (form.matches('form.registry-ui-tabs') && !form.closest('dialog')
        && ['/rental/invoices','/rental/invoice-list','/rental/payments'].includes(location.pathname)) {
      const filters = document.querySelector('[data-rental-invoice-registry] form[data-rental-registry-filter]');
      if (filters) {
        event.preventDefault();
        clearTimeout(searchTimer);
        const latest = {
          q: filters.querySelector('input.registry-ui-search[name="q"]')?.value || '',
          party: filters.querySelector('select[name="party"]')?.value || 'all'
        };
        for (const month of filters.querySelectorAll('input[type="month"][name]')) latest[month.name] = month.value;
        fromForm(form, event.submitter, latest);
        return;
      }
    }
    if (form.matches('form[data-rental-registry-filter]') && !form.closest('dialog')) {
      event.preventDefault();
      clearTimeout(searchTimer);
      fromForm(form, event.submitter);
    }
  });

  window.RentalRegistry = Object.freeze({
    load,
    currentWorkspace() {
      return completionPaths.has(location.pathname) ? location.pathname + location.search : '';
    },
    toggleGroup(button) {setGroup(button,button.getAttribute('aria-expanded')!=='true');}
  });
})();
