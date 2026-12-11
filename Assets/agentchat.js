// AgentChat's own page behaviour, beside the chat kit (vendor-chatparts/assets/chatparts.js):
//  - the room fills the viewport: where it starts, how much the page keeps clear below it and how
//    far Harbor's dock reaches into it, as custom properties for agentchat.css;
//  - Enter in a composer is the chat kit's alone (Harbor's chat kit would send over the open @ list);
//  - the task page's drawer leaves the sidebar, takes focus when it opens, and closes on Escape
//    from its composer (the kit closes it from anywhere else in the drawer).
(() => {
  function fitRoom(shell) {
    const main = shell.querySelector('.agentchat-room__main');
    const measure = () => {
      const top = Math.max(0, Math.round(shell.getBoundingClientRect().top + window.scrollY));
      // The page's bottom padding is what the host keeps clear for its fixed chrome (Harbor's
      // phone tab bar); the room ends above it.
      const reserve = Math.max(12, Math.ceil(parseFloat(getComputedStyle(document.body).paddingBottom) || 0) + 4);
      shell.style.setProperty('--agentchat-top', top + 'px');
      shell.style.setProperty('--agentchat-bottom', reserve + 'px');

      // Harbor's dock floats over the bottom of the page: the thread column ends above it when
      // the two meet, and keeps its full height when the host already keeps the dock clear.
      const dock = document.querySelector('[data-slot="dock"]');
      let lift = 0;
      if (dock && main && dock.getClientRects().length) {
        const dockBox = dock.getBoundingClientRect();
        const mainBox = main.getBoundingClientRect();
        const meets = dockBox.left < mainBox.right && dockBox.right > mainBox.left;
        if (meets) lift = Math.max(0, Math.round(window.innerHeight - reserve - dockBox.top + 8));
      }
      shell.style.setProperty('--agentchat-dock', lift + 'px');
    };
    measure();
    window.addEventListener('resize', measure);
    window.addEventListener('load', measure);
    if (!('ResizeObserver' in window)) return;
    // Whatever sits above the room (the page header, the project header, a flash message) moves it.
    const above = new ResizeObserver(measure);
    for (let el = shell.previousElementSibling; el; el = el.previousElementSibling) above.observe(el);
    const header = document.querySelector('body > header');
    if (header) above.observe(header);
  }

  // The drawer's placeholder renders inside the task sidebar's list item, where the sidebar's
  // hover and link styles would reach into the open drawer.
  function liftDrawer() {
    const drawer = document.getElementById('cp-drawer');
    if (drawer && drawer.closest('.sidebar')) document.body.appendChild(drawer);
  }

  function focusDrawer(drawer) {
    // No keyboard popping up over the thread on touch screens: the drawer itself takes focus.
    const touch = window.matchMedia('(hover: none)').matches;
    const target = (!touch && drawer.querySelector('.cp-box__input')) || drawer.querySelector('[data-action="close"]');
    if (target) target.focus({ preventScroll: true });
  }

  function init() {
    const shell = document.querySelector('.agentchat-shell');
    if (shell) fitRoom(shell);
    liftDrawer();
  }

  document.addEventListener('htmx:afterSettle', event => {
    const opener = document.getElementById('agentchat-drawer-open');
    const drawer = document.getElementById('cp-drawer');
    if (!opener || !drawer || drawer.hidden || event.detail.target?.id !== 'cp-drawer') return;
    focusDrawer(drawer);
  });

  // Harbor's chat kit submits any composer on Enter, from a listener that runs before the chat
  // kit's own: Enter on the open @ list would send the half-typed text instead of picking the
  // name. Marking the key as handled before either listener runs makes Harbor's skip it and
  // leaves Enter to the chat kit (pick a name, or send).
  document.addEventListener('keydown', event => {
    if (event.key !== 'Enter' || event.shiftKey || event.isComposing || event.keyCode === 229) return;
    const input = event.target;
    if (!input.matches?.('.cp-box__input')) return;
    const send = input.form?.querySelector('.cp-send');
    if (send && send.getAttribute('data-state') !== 'ready') return; // an answer is streaming: Enter sends nothing
    event.preventDefault();
  }, true);

  document.addEventListener('keydown', event => {
    if (event.key !== 'Escape' || event.defaultPrevented || event.isComposing) return;
    const input = event.target;
    if (!input.matches?.('.cp-box__input')) return;
    // The kit leaves Escape alone while the composer has focus.
    const popover = input.form?.querySelector('.cp-context__pop:not([hidden])');
    if (popover) {
      input.form.querySelector('.cp-ctl--context')?.click();
      return;
    }
    input.closest('.cp-drawer')?.querySelector('[data-action="close"]')?.click();
  });

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})();
