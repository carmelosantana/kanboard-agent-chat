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

  drawer.addEventListener('submit', async event => {
    const form = event.target;
    if (!form.matches('[data-session-action]')) return;
    event.preventDefault();
    const action = event.submitter;
    if (!action || action.disabled) return;
    const buttons = [...form.querySelectorAll('button')];
    const status = form.querySelector('[role="status"]');
    status.textContent = '';
    buttons.forEach(button => { button.disabled = true; });
    try {
      const response = await fetch(action.formAction, { method: 'POST', body: new FormData(form) });
      if (!response.ok || response.redirected || !(await response.json()).ok) throw new Error('Session update failed');
      if (!shell.hidden && active.id === 'agentchat-tab-presence') {
        active.focus();
        load();
      }
    } catch {
      status.textContent = root.dataset.actionError;
    } finally {
      buttons.forEach(button => { button.disabled = false; });
    }
  });

  const composer = document.querySelector('.agentchat-room #cp-message');
  if (composer) setupSkills(composer, root.dataset.skillsUrl, root.dataset.skillsLabel);
})();

function setupSkills(composer, endpoint, label) {
  const list = document.createElement('ul');
  list.id = 'agentchat-skills';
  list.className = 'cp-mention';
  list.setAttribute('role', 'listbox');
  list.setAttribute('aria-label', label);
  list.hidden = true;
  composer.after(list);

  let request;
  let selection;

  function close() {
    request?.abort();
    list.hidden = true;
    composer.removeAttribute('aria-activedescendant');
    composer.removeAttribute('aria-controls');
    composer.removeAttribute('aria-autocomplete');
    composer.removeAttribute('aria-expanded');
    composer.removeAttribute('role');
  }

  function select(index) {
    selection = index;
    [...list.children].forEach((option, position) => {
      option.setAttribute('aria-selected', String(position === index));
    });
    composer.setAttribute('aria-activedescendant', list.children[index].id);
  }

  function query() {
    const before = composer.value.slice(0, composer.selectionStart);
    const command = before.match(/(?:^|\s)\/([\w.:-]*)$/);
    if (!command) return null;
    const start = before.length - command[1].length - 1;
    const mentions = [...before.slice(0, start).matchAll(/(?:^|\s)@([\w.-]+)/g)];
    const agent = mentions.at(-1)?.[1]?.replace(/\.+$/, '');
    return agent ? { agent, start, prefix: command[1].toLowerCase() } : null;
  }

  function insert(name) {
    const current = query();
    if (!current) return;
    const rest = composer.value.slice(composer.selectionStart);
    const end = composer.selectionStart + (rest.match(/^[\w.:-]*/)?.[0].length ?? 0);
    composer.setRangeText('/' + name + (/^\s/.test(composer.value.slice(end)) ? '' : ' '),
      current.start, end, 'end');
    composer.dispatchEvent(new Event('input', { bubbles: true }));
    close();
  }

  composer.addEventListener('input', async event => {
    close();
    const current = query();
    if (event.isComposing || !current) return;
    const pending = new AbortController();
    request = pending;
    try {
      const url = new URL(endpoint, location.href);
      url.searchParams.set('agent', current.agent);
      const response = await fetch(url, { signal: pending.signal });
      if (!response.ok || response.redirected) return;
      const { skills } = await response.json();
      if (pending.signal.aborted || JSON.stringify(query()) !== JSON.stringify(current)) return;

      const matches = skills.filter(name => name.toLowerCase().startsWith(current.prefix)).slice(0, 8);
      if (!matches.length) return;
      list.replaceChildren(...matches.map((name, index) => {
        const option = document.createElement('li');
        option.className = 'cp-mention__item';
        option.id = list.id + '-' + index;
        option.setAttribute('role', 'option');
        option.textContent = '/' + name;
        option.addEventListener('pointerdown', event => event.preventDefault());
        option.addEventListener('click', () => insert(name));
        return option;
      }));
      list.hidden = false;
      composer.setAttribute('role', 'combobox');
      composer.setAttribute('aria-autocomplete', 'list');
      composer.setAttribute('aria-controls', list.id);
      composer.setAttribute('aria-expanded', 'true');
      select(0);
    } catch {
      // The composer remains available if the autocomplete request fails.
    }
  });

  composer.addEventListener('blur', close);
  composer.addEventListener('keydown', event => {
    if (list.hidden || event.isComposing || event.ctrlKey || event.metaKey) return;
    if (event.key === 'Escape') close();
    else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      const direction = event.key === 'ArrowDown' ? 1 : -1;
      select((selection + direction + list.children.length) % list.children.length);
    } else if (!event.shiftKey && (event.key === 'Enter' || event.key === 'Tab')) {
      insert(list.children[selection].textContent.slice(1));
    } else {
      if (['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) close();
      return;
    }
    event.preventDefault();
    event.stopPropagation();
  });
}
