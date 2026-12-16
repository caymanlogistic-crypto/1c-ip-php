(() => {
    const statusToolbar = () => document.querySelector('[data-expense-issue-status]');
    const activeQueue = () => document.querySelector('dialog[open] [data-expense-queue]');
    const progressViews = new WeakMap();
    let polling = false;

    function updateRegistry({ busy, statuses, customerCharges, rowActions, toolbar: actions }) {
        const toolbar = statusToolbar();
        if (!toolbar) return;
        toolbar.dataset.watch = busy ? '1' : '0';
        if (actions !== toolbar.innerHTML) toolbar.innerHTML = actions;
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
        if (!root || root.dataset.version === queue.version) return;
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

    function updateProgress(root, snapshot) {
        if (!root || !snapshot || root.dataset.expenseOpenProgress !== snapshot.batch) return;
        const dialog = root.closest('dialog').querySelector(root.hasAttribute('data-expense-upd')
            ? '#variable-expense-upd-progress' : '#variable-expense-progress');
        let view = progressViews.get(dialog);
        if (!view) {
            view = {display: window.PlanexOperationProgress.open(dialog, snapshot.title, snapshot.message, snapshot.elapsedMs,
                    {dismissible: true}),
                events: 0, finished: false};
            progressViews.set(dialog, view);
        }
        if (view.finished) return;
        view.display.syncElapsed(snapshot.elapsedMs);
        for (const event of snapshot.events.slice(view.events)) view.display.receive(event);
        view.events = snapshot.events.length;
        if (snapshot.summary) view.display.setState(snapshot.message);
        if (!snapshot.running) {
            view.display.finish(snapshot.message, snapshot.failed, snapshot.elapsedMs);
            view.finished = true;
        }
    }

    async function refresh() {
        if (polling) return;
        polling = true;
        try {
            while (activeQueue() || statusToolbar()?.dataset.watch === '1') {
                if (!document.hidden) {
                    try {
                        const url = activeQueue()?.dataset.expenseQueue ?? statusToolbar()?.dataset.expenseIssueStatus;
                        if (!url) return;
                        const response = await fetch(url, { cache: 'no-store', signal: AbortSignal.timeout(8000) });
                        if (response.redirected || response.status === 401 || response.status === 403) return;
                        if (response.ok) {
                            const data = await response.json();
                            updateRegistry(data);
                            const root = activeQueue();
                            const upd = root?.hasAttribute('data-expense-upd');
                            updateQueue(root, upd ? data.updQueue : data.queue);
                            updateProgress(root, upd ? data.updProgress : data.progress);
                        }
                    } catch {
                        // The server queue continues if a refresh fails.
                    }
                }
                await new Promise(resolve => setTimeout(resolve, 2000));
            }
        } finally {
            polling = false;
        }
    }
    document.addEventListener('rental:dialog-open', () => void refresh());
    void refresh();
})();
