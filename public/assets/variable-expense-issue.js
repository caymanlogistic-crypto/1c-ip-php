(() => {
    const toolbar = document.querySelector('[data-expense-issue-status]');
    if (!toolbar || toolbar.dataset.watch !== '1') return;

    async function refresh() {
        if (!toolbar.isConnected) return;
        try {
            if (!document.hidden) {
                const response = await fetch(toolbar.dataset.expenseIssueStatus, { cache: 'no-store' });
                if (!response.ok) throw new Error('Status unavailable');
                const { busy, statuses, customerCharges, rowActions, toolbar: actions } = await response.json();
                for (const cell of document.querySelectorAll('[data-expense-contract]')) {
                    const status = statuses[cell.dataset.expenseContract]?.[cell.dataset.expenseOffice];
                    if (status !== undefined) cell.innerHTML = status;
                }
                for (const cell of document.querySelectorAll('[data-expense-charge-contract]')) {
                    const charge = customerCharges?.[cell.dataset.expenseChargeContract]?.[cell.dataset.expenseOffice];
                    if (charge !== undefined) cell.innerHTML = charge;
                }
                for (const cell of document.querySelectorAll('[data-expense-row-action]')) {
                    const action = rowActions?.[cell.dataset.expenseRowAction];
                    if (action !== undefined && cell.innerHTML !== action) cell.innerHTML = action;
                }
                if (!busy) {
                    toolbar.innerHTML = actions;
                    return;
                }
            }
        } catch {
            // The server queue continues if a refresh fails.
        }
        setTimeout(refresh, 3000);
    }

    setTimeout(refresh, 1000);
})();
