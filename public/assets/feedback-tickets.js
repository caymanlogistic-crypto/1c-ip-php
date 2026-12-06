(() => {
  'use strict';
  const drawer = document.querySelector('#feedback-tickets');
  const admin = document.querySelector('[data-feedback-admin]');
  if (!drawer && !admin) return;
  const endpoint = '/api/tickets';
  const key = () => Array.from(crypto.getRandomValues(new Uint8Array(16)),
    value => value.toString(16).padStart(2, '0')).join('');

  function read(name) {
    try { return JSON.parse(sessionStorage.getItem(name)) || {}; }
    catch { return {}; }
  }

  function store(name, value) {
    try {
      if (value) sessionStorage.setItem(name, JSON.stringify(value));
      else sessionStorage.removeItem(name);
    } catch { /* The form still holds its draft when tab storage is unavailable. */ }
  }

  function node(tag, className = '', text = '') {
    const el = document.createElement(tag);
    el.className = className;
    el.textContent = text;
    return el;
  }

  function button(text, primary = false, type = 'button') {
    const el = node('button', primary ? 'btn btn-primary' : 'btn btn-secondary', text);
    el.type = type;
    return el;
  }

  function badge(ticket) {
    return node('span', 'sub-count is-' + ticket.tone, ticket.label);
  }

  async function request(query = {}, form) {
    const search = new URLSearchParams(query).toString();
    const response = await fetch(endpoint + (search ? '?' + search : ''), {
      method: form ? 'POST' : 'GET', body:form, signal:AbortSignal.timeout(20000), cache:'no-store'
    });
    const data = await response.json().catch(() => { throw new Error('Сервер не подтвердил действие.'); });
    if (!response.ok) throw new Error(data.error || 'Не удалось выполнить действие.');
    return data;
  }

  function report(message, inline) {
    if (inline) inline.textContent = message;
    if (message) window.PlanexNotifications?.show({tone:'danger', message});
  }

  function bindActions(target, editorTarget, model, config, onSaved, inline) {
    target.replaceChildren();
    let submitting = false;
    for (const action of model.actions) {
      const choose = button(action.label, ['take','deliver','reply','accept','reopen'].includes(action.code));
      target.append(choose);
      const draftName = 'ipphp-ticket-action:' + config.feedbackAccount + ':' + model.id + ':' + action.code;
      const save = async input => {
        if (submitting) return;
        const message = input?.value.trim() || '';
        if (input?.required && !message) {
          report('Введите комментарий.', inline);
          input.focus();
          return;
        }
        const draft = read(draftName);
        const requestKey = draft.message === message && draft.key ? draft.key : key();
        store(draftName, {message, key:requestKey});
        const data = new FormData();
        Object.entries({_csrf:config.feedbackCsrf, operation:action.code, ticket:model.id,
          revision:model.revision, message, key:requestKey}).forEach(([name, value]) => data.set(name, value));
        const controls = [...target.querySelectorAll('button'), ...editorTarget.querySelectorAll('.feedback-action-form :is(button,textarea)')];
        submitting = true;
        controls.forEach(control => { control.disabled = true; });
        report('', inline);
        try {
          await request({}, data);
          store(draftName, null);
          onSaved();
        } catch (error) {
          report(error.message, inline);
        } finally {
          submitting = false;
          controls.forEach(control => { control.disabled = false; });
        }
      };
      choose.addEventListener('click', () => {
        if (submitting) return;
        if (!action.prompt) { void save(); return; }
        editorTarget.querySelector('.feedback-action-form')?.remove();
        report('', inline);
        const form = node('form', 'feedback-action-form registry-ui-modal-grid');
        const label = node('label', 'field-label', action.prompt);
        const input = node('textarea', 'field-textarea');
        input.id = 'feedback-action-message';
        label.htmlFor = input.id;
        input.rows = 3;
        input.maxLength = 4000;
        input.required = !action.messageOptional;
        input.value = read(draftName).message || '';
        const controls = node('div', 'inline-actions');
        const cancel = button('Отмена');
        const submit = button(action.submitLabel, true, 'submit');
        const updateSubmitLabel = () => {
          submit.textContent = !input.value.trim() && action.emptySubmitLabel
            ? action.emptySubmitLabel : action.submitLabel;
        };
        updateSubmitLabel();
        controls.append(cancel, submit);
        form.append(label, input, controls);
        editorTarget.append(form);
        input.addEventListener('input', () => {
          store(draftName, {message:input.value});
          updateSubmitLabel();
        });
        cancel.addEventListener('click', () => {
          store(draftName, null);
          form.remove();
          choose.focus();
        });
        form.addEventListener('submit', event => { event.preventDefault(); void save(input); });
        input.focus({preventScroll:true});
        form.scrollIntoView({block:'nearest'});
      });
    }
  }

  if (admin) {
    const error = node('p');
    error.setAttribute('role','alert');
    admin.after(error);
    const editor = node('div');
    error.before(editor);
    bindActions(admin, editor, {
      id:admin.dataset.feedbackId, revision:admin.dataset.feedbackRevision,
      actions:JSON.parse(admin.dataset.feedbackActions)
    }, admin.dataset, () => location.reload(), error);
  }
  if (!drawer) return;

  const select = selector => drawer.querySelector(selector);
  const trigger = document.querySelector('[data-feedback-open]');
  const overview = select('[data-feedback-overview]');
  const detail = select('[data-feedback-detail]');
  const detailActions = select('[data-feedback-detail-actions]');
  const form = select('[data-feedback-create]');
  const description = form.elements.description;
  const picker = select('#feedback-files');
  const fileNames = select('[data-feedback-files]');
  const fileClear = select('[data-feedback-clear]');
  const send = select('[data-feedback-send]');
  const back = select('[data-feedback-back]');
  const errorLine = select('[data-feedback-error]');
  const list = select('[data-feedback-list]');
  const listStatus = select('[data-feedback-list-status]');
  const more = select('[data-feedback-more]');
  const account = drawer.dataset.feedbackAccount;
  const draftName = 'ipphp-feedback:' + account;
  let draft = read(draftName);
  let pageCursor = null;
  let listVersion = 0;
  let detailVersion = 0;
  let countVersion = 0;
  let needsFiles = (draft.files?.length || 0) > 0;
  let selectedFiles = [];
  let sending = false;
  description.value = draft.text || '';

  function updateCounts(counts) {
    const labels = ['Тикеты'];
    for (const counter of trigger.querySelectorAll('[data-feedback-count]')) {
      const status = counter.dataset.feedbackCount;
      const count = Number(counts[status] || 0);
      counter.textContent = count > 99 ? '99+' : String(count);
      counter.hidden = !count;
      if (count) labels.push((status === 'review' ? 'Проверить' : 'Ответить') + ': ' + count);
    }
    trigger.setAttribute('aria-label', labels.join('. '));
  }

  async function refreshCounts() {
    const version = ++countVersion;
    try {
      const {counts} = await request({summary:1});
      if (version === countVersion) updateCounts(counts);
    } catch { /* Reopening the drawer or returning to the tab retries the count. */ }
  }

  async function loadList(append = false) {
    if (append && !pageCursor) return;
    const version = ++listVersion;
    if (!append) {
      list.replaceChildren();
      listStatus.textContent = 'Загрузка…';
      more.hidden = true;
    }
    more.disabled = true;
    try {
      const result = await request(append ? {before:pageCursor} : {});
      if (version !== listVersion) return;
      for (const ticket of result.tickets) {
        const item = node('li');
        const open = button('');
        open.append(node('strong', '', '№' + ticket.id), node('span', '', ticket.preview), badge(ticket));
        open.addEventListener('click', () => { void openDetail(ticket.id); });
        item.append(open);
        list.append(item);
      }
      listStatus.textContent = list.children.length ? '' : 'У вас пока нет тикетов.';
      pageCursor = result.next;
      more.hidden = !pageCursor;
    } catch (error) {
      if (version === listVersion) listStatus.textContent = error.message;
    } finally {
      if (version === listVersion) more.disabled = false;
    }
  }

  function showOverview() {
    ++detailVersion;
    detail.hidden = detailActions.hidden = back.hidden = true;
    overview.hidden = send.hidden = false;
    report('', errorLine);
  }

  async function openDetail(id) {
    const version = ++detailVersion;
    report('', errorLine);
    try {
      const ticket = await request({ticket:id});
      if (version !== detailVersion || !drawer.open) return;
      overview.hidden = send.hidden = true;
      detail.hidden = back.hidden = false;
      detailActions.hidden = ticket.actions.length === 0;
      const title = node('h3', 'section-title', 'Тикет №' + id);
      title.tabIndex = -1;
      detail.replaceChildren(title, badge(ticket));
      if (ticket.description) detail.append(node('p', 'feedback-text', ticket.description));
      if (ticket.files.length) {
        const files = node('ul', 'feedback-files');
        for (const file of ticket.files) {
          const item = node('li');
          const link = node('a', '', file.name);
          link.href = file.url;
          link.target = '_blank';
          link.rel = 'noopener';
          item.append(link);
          files.append(item);
        }
        detail.append(node('h4', 'section-title', 'Вложения'), files);
      }
      if (ticket.events.length) {
        const events = node('ol', 'feedback-history');
        for (const event of ticket.events) {
          const item = node('li');
          item.append(node('strong', '', event.label), node('small', '', event.author + ' · ' + event.time + ' МСК'));
          if (event.message) item.append(node('p', 'feedback-text', event.message));
          events.append(item);
        }
        detail.append(node('h4', 'section-title', 'История'), events);
      }
      bindActions(detailActions, detail, ticket, drawer.dataset, () => {
        void openDetail(id);
        void refreshCounts();
      }, errorLine);
      detail.scrollTop = 0;
      title.focus();
    } catch (error) {
      if (version === detailVersion) report(error.message, errorLine);
    }
  }

  function showFiles() {
    const files = selectedFiles.map(file => file.name);
    fileNames.textContent = needsFiles
      ? 'Выберите вложения заново или уберите их: ' + draft.files.map(file => file.name).join(', ') : files.join(', ');
    fileClear.hidden = !needsFiles && files.length === 0;
  }

  function syncPicker() {
    const selection = new DataTransfer();
    selectedFiles.forEach(file => selection.items.add(file));
    picker.files = selection.files;
  }

  function setFiles(files) {
    if (files.length > 3 || files.reduce((total, file) => total + file.size, 0) > 1800000) {
      syncPicker();
      report('До трёх файлов общим размером не больше 1,8 МБ.', errorLine);
      return;
    }
    selectedFiles = files;
    syncPicker();
    needsFiles = false;
    const fingerprints = files.map(({name,size,lastModified}) => ({name,size,lastModified}));
    if (JSON.stringify(fingerprints) !== JSON.stringify(draft.files || [])) delete draft.key;
    draft.files = fingerprints;
    store(draftName, draft);
    report('', errorLine);
    showFiles();
  }

  trigger.addEventListener('click', () => {
    showOverview();
    if (!draft.source) draft.source = location.pathname;
    showFiles();
    void loadList();
    void refreshCounts();
    description.focus();
  });
  drawer.addEventListener('close', () => { ++detailVersion; ++listVersion; });
  back.addEventListener('click', () => { showOverview(); void loadList(); description.focus(); });
  more.addEventListener('click', () => { void loadList(true); });
  picker.addEventListener('change', () => setFiles([...picker.files]));
  fileClear.addEventListener('click', () => { picker.value = ''; setFiles([]); });
  drawer.addEventListener('paste', event => {
    if (sending || overview.hidden) return;
    const extensions = {'image/png':'png','image/jpeg':'jpg','image/webp':'webp'};
    const images = [...(event.clipboardData?.files || [])].filter(file => extensions[file.type]);
    if (!images.length) return;
    event.preventDefault();
    const files = images.map(file => new File([file], 'Скриншот-' + Date.now() + '.' + extensions[file.type], {type:file.type}));
    setFiles([...selectedFiles, ...files]);
  });
  description.addEventListener('input', () => {
    draft.text = description.value;
    delete draft.key;
    store(draftName, draft);
  });
  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (sending) return;
    if (needsFiles || (!description.value.trim() && !picker.files.length)) {
      report(needsFiles ? 'Выберите вложения заново или уберите их.' : 'Введите описание или прикрепите файл.', errorLine);
      return;
    }
    draft.key ||= key();
    store(draftName, draft);
    const data = new FormData();
    data.set('_csrf', drawer.dataset.feedbackCsrf);
    data.set('description', description.value);
    data.set('source', draft.source || location.pathname);
    data.set('key', draft.key);
    data.set('files_count', picker.files.length);
    for (const file of picker.files) data.append('attachments[]', file, file.name);

    sending = true;
    form.setAttribute('data-submitting', '');
    send.disabled = description.disabled = picker.disabled = fileClear.disabled = true;
    report('', errorLine);
    try {
      const {id} = await request({}, data);
      form.reset();
      selectedFiles = [];
      draft = {};
      store(draftName, null);
      showFiles();
      if (drawer.open) {
        void loadList();
        void openDetail(id);
      }
      window.PlanexNotifications?.show({tone:'success', message:'Тикет №' + id + ' отправлен.'});
    } catch (error) {
      report(error.message, errorLine);
    } finally {
      sending = false;
      form.removeAttribute('data-submitting');
      send.disabled = description.disabled = picker.disabled = fileClear.disabled = false;
    }
  });
  document.addEventListener('visibilitychange', () => { if (!document.hidden) void refreshCounts(); });
  window.setInterval(() => { if (!document.hidden) void refreshCounts(); }, 20000);
  void refreshCounts();
})();
