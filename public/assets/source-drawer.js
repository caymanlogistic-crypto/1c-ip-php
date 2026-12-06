(() => {
  'use strict';
  document.addEventListener('click', event => {
    const trigger = event.target.closest('[data-drawer-open]');
    if (trigger) {
      const dialog = document.getElementById(trigger.getAttribute('aria-controls'));
      if (!(dialog instanceof HTMLDialogElement) || dialog.open) return;
      dialog.addEventListener('close', () => trigger.focus(), {once:true});
      dialog.showModal();
    }
    const closer = event.target.closest('[data-drawer-close]');
    if (closer) closer.closest('dialog')?.close();
  });
})();
