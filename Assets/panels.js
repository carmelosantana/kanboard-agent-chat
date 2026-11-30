(() => {
  const root = document.querySelector('[data-agentchat-panels]');
  if (!root) return;

  const toggle = root.querySelector('[data-panel-toggle]');
  const shell = root.querySelector('[data-panel-drawer]');
  const drawer = shell.querySelector('.cp-drawer');
  const close = drawer.querySelector('[data-action="close"]');
  const header = drawer.querySelector('.cp-drawer__header');
  const tabs = [...drawer.querySelectorAll('[role="tab"]')];
  const panelFor = tab => document.getElementById(tab.getAttribute('aria-controls'));
  const storageKey = root.dataset.agentchatPanels;
  let saved;
  let active;
  let pending;

  try {
    saved = JSON.parse(localStorage.getItem(storageKey));
  } catch {
    // The drawer still works if storage is unavailable or the saved state is invalid.
  }

  function remember() {
    try {
      localStorage.setItem(storageKey, JSON.stringify({ open: !shell.hidden, tab: active.id }));
    } catch {
      // Storage is optional.
    }
  }

  async function load() {
    pending?.abort();
    const controller = new AbortController();
    pending = controller;
    const panel = panelFor(active);
    panel.setAttribute('aria-busy', 'true');
    panel.textContent = root.dataset.loading;
    try {
      const response = await fetch(active.dataset.url, { signal: controller.signal });
      if (!response.ok || response.redirected) throw new Error('Panel request failed');
      const html = await response.text();
      if (!controller.signal.aborted) panel.innerHTML = html;
    } catch {
      if (!controller.signal.aborted) panel.textContent = root.dataset.error;
    } finally {
      if (pending === controller) {
        pending = null;
        panel.removeAttribute('aria-busy');
      }
    }
  }

  function select(tab) {
    active = tab;
    for (const item of tabs) {
      const selected = item === tab;
      item.setAttribute('aria-selected', String(selected));
      item.tabIndex = selected ? 0 : -1;
      item.classList.toggle('btn-primary', selected);
      panelFor(item).hidden = !selected;
    }
  }

  function setOpen(open) {
    shell.hidden = !open;
    toggle.setAttribute('aria-expanded', String(open));
    if (open) {
      load();
    } else {
      pending?.abort();
    }
  }

  function dismiss(event) {
    event.stopPropagation(); // The shared drawer handler also handles this event.
    setOpen(false);
    remember();
    toggle.focus();
  }

  toggle.addEventListener('click', () => {
    setOpen(shell.hidden);
    remember();
    if (!shell.hidden) active.focus();
  });
  close.addEventListener('click', dismiss);
  drawer.addEventListener('keydown', event => {
    if (event.key === 'Escape') dismiss(event);
  });

  function activate(tab) {
    select(tab);
    remember();
    load();
  }

  for (const [index, tab] of tabs.entries()) {
    tab.addEventListener('click', () => activate(tab));
    tab.addEventListener('keydown', event => {
      let next;
      if (event.key === 'ArrowLeft') next = (index + tabs.length - 1) % tabs.length;
      else if (event.key === 'ArrowRight') next = (index + 1) % tabs.length;
      else if (event.key === 'Home') next = 0;
      else if (event.key === 'End') next = tabs.length - 1;
      else return;
      event.preventDefault();
      activate(tabs[next]);
      tabs[next].focus();
    });
  }

  drawer.style.backgroundColor = 'var(--card, var(--cp-surface))';
  drawer.style.color = 'var(--card-foreground, var(--cp-text))';
  drawer.style.borderColor = 'var(--border, var(--cp-border))';
  header.style.backgroundColor = 'var(--card, var(--cp-panel))';
  header.style.borderColor = 'var(--border, var(--cp-border))';
  close.style.color = 'var(--muted-foreground, var(--cp-muted))';

  const phone = matchMedia('(max-width: 768px)');
  function positionDrawer() {
    drawer.style.top = phone.matches ? 'auto' : '';
    drawer.style.width = phone.matches ? '100%' : '';
    drawer.style.maxHeight = phone.matches ? '70dvh' : '';
    drawer.style.borderTop = phone.matches ? '1px solid var(--border, var(--cp-border))' : '';
  }

  phone.addEventListener('change', positionDrawer);
  positionDrawer();
  select(tabs.find(tab => tab.id === saved?.tab) ?? tabs[0]);
  setOpen(saved?.open === true);
  toggle.hidden = false;
})();
