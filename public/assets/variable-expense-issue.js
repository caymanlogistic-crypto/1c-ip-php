(() => {
    const statusToolbar = () => document.querySelector('[data-expense-issue-status]');
    const activeQueue = () => document.querySelector('dialog[open] [data-expense-queue]');
    const progressViews = new WeakMap();
    let polling = false;

    function updateRegistry({ busy, invoiceReady, statuses, customerCharges, rowActions, toolbar: actions }) {
        const toolbar = statusToolbar();
        if (!toolbar) return;
        toolbar.dataset.watch = busy ? '1' : '0';
        if (actions !== toolbar.innerHTML) toolbar.innerHTML = actions;
        const ready = document.querySelector('[data-expense-invoice-ready]');
        if (ready && Number.isInteger(invoiceReady)) ready.textContent = String(invoiceReady);
        for (const cell of document.querySelectorAll('[data-expense-contract]')) {
            const status = statuses[cell.dataset.expenseContract]?.[cell.dataset.expenseOffice];
            if (status !== undefined && cell.innerHTML !== status) cell.innerHTML = status;
        }
        for (const cell of document.querySelectorAll('[data-expense-charge-contract]')) {
            const charge = customerCharges[cell.dataset.expenseChargeContract]?.[cell.dataset.expenseOffice];
            if (charge !== undefined && cell.innerHTML !== charge) cell.innerHTML = charge;
        }
        for (const cell of document.querySelectorAll('[data-expense-row-action]')) {
            const action = rowActions[cell.dataset.expenseRowAction];
            if (action !== undefined && cell.innerHTML !== action) cell.innerHTML = action;
        }
    }

    function updateQueue(root, queue) {
        if (!root || !queue || root.dataset.version === queue.version) return;
        const dialog = root.closest('dialog');
        if (dialog.querySelector('form[data-submitting="true"]')) return;
        const selected = root.querySelector('input[name="party"]:checked')?.value;
        root.innerHTML = queue.body;
        const choice = [...root.querySelectorAll('input[name="party"]:enabled')].find(input => input.value === selected);
        if (choice) choice.checked = true;
        dialog.querySelector('[data-expense-queue-controls]').innerHTML = queue.actions;
        dialog.querySelector('[data-expense-queue-footer]').innerHTML = queue.footer;
        root.dataset.version = queue.version;
    }

    function progressDialog(root) {
        return root?.closest('dialog')?.querySelector(root.hasAttribute('data-expense-upd')
            ? '#variable-expense-upd-progress' : '#variable-expense-progress');
    }

    function updateProgress(root, snapshot) {
        const dialog = progressDialog(root);
        const batch = root?.dataset.expenseOpenProgress;
        if (!dialog || !batch) return;
        let view = progressViews.get(dialog);
        if (batch !== snapshot?.batch) {
            if (view && !view.finished) {
                view.display.finish('Очередь уже изменилась. В списке показано её текущее состояние.', true, view.elapsedMs);
                view.finished = true;
            }
            return;
        }
        if (view?.batch !== batch) {
            if (dialog.open) dialog.close();
            view = {batch, display: window.PlanexOperationProgress.open(dialog, snapshot.title, snapshot.message,
                snapshot.elapsedMs, {dismissible: true}), events: 0, elapsedMs: 0, finished: false};
            progressViews.set(dialog, view);
        }
        if (view.finished) return;
        view.elapsedMs = snapshot.elapsedMs;
        view.display.syncElapsed(snapshot.elapsedMs);
        for (const event of snapshot.events.slice(view.events)) view.display.receive(event);
        view.events = snapshot.events.length;
        view.display.setState(snapshot.message);
        view.display.setSummary(snapshot.summary);
        if (!snapshot.running) {
            view.display.finish(snapshot.message, snapshot.failed, snapshot.elapsedMs, snapshot.attention);
            view.finished = true;
            if (!snapshot.failed && !snapshot.attention && dialog.open) {
                const autoClose = setTimeout(() => {
                    if (dialog.isConnected && dialog.open && progressViews.get(dialog) === view) dialog.close();
                }, 4000);
                dialog.addEventListener('close', () => clearTimeout(autoClose), {once: true});
            }
        }
    }

    async function refresh() {
        if (polling) return;
        polling = true;
        try {
            while (activeQueue() || statusToolbar()?.dataset.watch === '1') {
                if (!document.hidden) {
                    try {
                        const queueRoot = activeQueue();
                        const toolbar = statusToolbar();
                        const url = queueRoot?.dataset.expenseQueue ?? toolbar?.dataset.expenseIssueStatus;
                        if (!url) return;
                        const response = await fetch(url, { cache: 'no-store', signal: AbortSignal.timeout(8000) });
                        if (response.redirected || response.status === 401 || response.status === 403) return;
                        if (!response.ok) throw new Error('ERP status request failed');
                        const data = await response.json();
                        if (toolbar === statusToolbar() && toolbar?.dataset.expenseIssueStatus === url) {
                            const finished=data.reloadRegistry && toolbar.dataset.watch==='1' && !data.busy;
                            if (!data.reloadRegistry) updateRegistry(data);
                            else toolbar.dataset.watch=data.busy?'1':'0';
                            if (finished) await window.RentalRegistry.load(window.RentalRegistry.currentWorkspace(),{completion:true,preserve:true});
                        }
                        if (queueRoot === activeQueue()) {
                            const upd = queueRoot?.hasAttribute('data-expense-upd');
                            updateQueue(queueRoot, upd ? data.updQueue : data.queue);
                            updateProgress(queueRoot, upd ? data.updProgress : data.progress);
                        }
                    } catch {
                        const view = progressViews.get(progressDialog(activeQueue()));
                        if (view && !view.finished) {
                            view.display.setState('Связь с ERP прервалась. Ниже последний полученный результат.');
                        }
                    }
                }
                await new Promise(resolve => setTimeout(resolve, 2000));
            }
        } finally {
            polling = false;
        }
    }
    document.addEventListener('rental:dialog-open', () => {
        const toolbar = statusToolbar();
        const queue = activeQueue();
        if (queue?.dataset.expenseOpenProgress && toolbar?.dataset.expenseIssueStatus === queue.dataset.expenseQueue) {
            toolbar.dataset.watch = '1';
        }
        void refresh();
    });
    void refresh();
})();
