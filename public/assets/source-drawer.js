(() => {
  'use strict';
  function open(dialog, trigger) {
    if (!(dialog instanceof HTMLDialogElement) || dialog.open) return;
    if (trigger) dialog.addEventListener('close', () => trigger.focus({preventScroll:true}), {once:true});
    dialog.showModal();
  }

  document.addEventListener('click', event => {
    const trigger = event.target.closest('[data-drawer-open]');
    if (trigger) {
      const dialog = document.getElementById(trigger.getAttribute('aria-controls'));
      open(dialog, trigger);
    }
    const closer = event.target.closest('[data-drawer-close]');
    if (closer) closer.closest('dialog')?.close();
  });
  document.addEventListener('invalid', event => {
    const dialog = event.target.closest('dialog[data-drawer-reveal-invalid]');
    if (!dialog || document.querySelector('dialog[open]')) return;
    const trigger = document.querySelector('[data-drawer-open][aria-controls="'+CSS.escape(dialog.id)+'"]');
    open(dialog, trigger);
  }, true);
})();
