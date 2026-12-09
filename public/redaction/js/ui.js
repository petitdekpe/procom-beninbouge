// Composants partagés par les écrans : boutons, pastilles, fenêtres, listes.
import { MISSING_ON_SITE, messageOf } from './api.js';
import { absolute } from './config.js';
import { append, categoryColors, clear, h, initials, ARTICLE_STATUS } from './dom.js';
import { emit } from './bus.js';
import { icon } from './icons.js';

// ---- Petits éléments ----------------------------------------------------------

/** Grand titre en capitales (la police d'affichage n'a pas de vraies minuscules). */
export function displayTitle(text, { size = 32, color, tag = 'h1', lines } = {}) {
  return h(tag, {
    class: 'display' + (lines ? ' clamp' : ''),
    style: { fontSize: `${size}px`, ...(color ? { color } : {}), ...(lines ? { '--lines': String(lines) } : {}) },
  }, text);
}

export function pill(label, background, foreground, { caps = true } = {}) {
  return h('span', { class: 'pill' + (caps ? ' caps' : ''), style: { background, color: foreground } }, label);
}

export function categoryPill(name) {
  const [background, foreground] = categoryColors(name);
  return pill(name, background, foreground);
}

/** Statut d'un article ou d'un récap : « Publié » en vert plein. */
export function statusBadge(status) {
  const [background, foreground] = {
    published: ['var(--leaf)', 'var(--black)'],
    in_review: ['var(--yellow)', 'var(--black)'],
    in_correction: ['var(--yellow)', 'var(--black)'],
    scheduled: ['var(--petrol)', 'var(--paper)'],
  }[status] ?? ['var(--surface)', 'var(--muted)'];

  return h('span', { class: 'pill small caps', style: { background, color: foreground } }, ARTICLE_STATUS[status] ?? status);
}

/** Petit badge teinté (compteur, état). */
export function badge(label, color = 'var(--muted)') {
  return h('span', { class: 'badge', style: { '--tint': color } }, label);
}

export function initialsAvatar(name, size = 44) {
  return h('span', {
    class: 'avatar', 'aria-hidden': 'true',
    style: { width: `${size}px`, height: `${size}px`, fontSize: `${Math.round(size * 0.4)}px` },
  }, initials(name));
}

/** Bouton rond : en-têtes, couvertures. */
export function roundButton({ icon: name, label, onClick, dot = false, background, size = 44, disabled = false }) {
  return h('button', {
    class: 'round-button', type: 'button', 'aria-label': label, title: label, disabled, onClick,
    style: { width: `${size}px`, height: `${size}px`, ...(background ? { background } : {}) },
  }, icon(name, 22), dot ? h('span', { class: 'dot', 'aria-hidden': 'true' }) : null);
}

export function button(label, { variant = 'primary', onClick, disabled = false, type = 'button', small = false, iconName } = {}) {
  return h('button', { class: `btn btn-${variant}${small ? ' small' : ''}`, type, disabled, onClick }, iconName ? icon(iconName, 20) : null, label);
}

export function spinner(small = false) {
  return h('span', { class: 'spinner' + (small ? ' small' : ''), role: 'progressbar', 'aria-label': 'Chargement' });
}

/** Encadré d'information (ou d'erreur). */
export function notice(text, { error = false, iconName = 'info', onClick } = {}) {
  return h(onClick ? 'button' : 'div', { class: 'notice' + (error ? ' error' : ''), type: onClick ? 'button' : null, role: error ? 'alert' : null, onClick },
    icon(iconName, 22), h('span', null, text));
}

export function emptyState(message, iconName = 'article') {
  return h('div', { class: 'empty' }, h('div', { class: 'empty-icon' }, icon(iconName, 32)), h('p', null, message));
}

export function errorState(message, onRetry) {
  return h('div', { class: 'empty' },
    h('div', { class: 'empty-icon' }, icon('cloudOff', 32)),
    h('p', null, message),
    button('Réessayer', { onClick: onRetry }));
}

export function sectionTitle(title, hint) {
  return h('div', { class: 'section-title' }, h('h2', null, title), hint ? h('p', { class: 'muted small-text' }, hint) : null);
}

let fieldCount = 0;

/** Libellé au-dessus du champ, avec astérisque quand il est obligatoire. */
export function labeledField(label, child, { required = false, help, error } = {}) {
  const control = child.matches?.('input, textarea, select') ? child : null;
  if (control && !control.id) control.id = `field-${++fieldCount}`;

  return h('div', { class: 'field' },
    h(control ? 'label' : 'div', { class: 'field-label', for: control?.id ?? null },
      label, required ? h('span', { class: 'required', 'aria-hidden': 'true' }, ' *') : null),
    child,
    help ? h('p', { class: 'field-help' }, help) : null,
    error ? h('p', { class: 'field-error', role: 'alert' }, error) : null);
}

/** Image du site (chemin relatif ou adresse complète) avec repli si elle est introuvable. */
export function siteImage(url, { alt = '', className = '' } = {}) {
  const img = h('img', { class: className, src: absolute(url), alt, loading: 'lazy', decoding: 'async' });
  img.addEventListener('error', () => {
    img.replaceWith(h('div', { class: `image-missing ${className}` }, icon('image', 28)));
  }, { once: true });

  return img;
}

export function placeholderBox(iconName, className = '') {
  return h('div', { class: `image-missing ${className}` }, icon(iconName, 40));
}

/** Filtres en pilule sur une ligne qui défile ; [selected] est une valeur de [options]. */
export function filterPills(options, selected, onSelect) {
  const el = h('div', { class: 'pills', role: 'tablist' });
  const paint = (value) => {
    clear(el);
    for (const [key, label] of Object.entries(options)) {
      el.append(h('button', {
        class: 'chip' + (key === value ? ' selected' : ''), type: 'button', role: 'tab', 'aria-selected': String(key === value),
        onClick: () => {
          paint(key);
          onSelect(key);
        },
      }, label));
    }
  };
  paint(selected);
  el.setSelected = paint;

  return el;
}

/** Onglets soulignés (en-tête des écrans à plusieurs listes). */
export function tabBar(tabs, selected, onSelect) {
  const el = h('div', { class: 'tabbar', role: 'tablist' });
  const paint = (value) => {
    clear(el);
    for (const [key, label] of tabs) {
      el.append(h('button', {
        class: 'tab' + (key === value ? ' selected' : ''), type: 'button', role: 'tab', 'aria-selected': String(key === value),
        onClick: () => {
          paint(key);
          onSelect(key);
        },
      }, label));
    }
  };
  paint(selected);

  return el;
}

/** Les chiffres clés : « 1 240 affichages ». [large] pour les totaux. */
export function figures(items, { large = false } = {}) {
  return h('div', { class: 'figures' + (large ? ' large' : '') },
    items.map(([value, label]) => h('div', { class: 'figure' }, h('strong', null, value), h('span', null, label))));
}

/** Le lien public dans un champ, avec le bouton jaune « Copier ». */
export function linkField(url) {
  const copy = h('button', { class: 'btn btn-primary small', type: 'button' }, 'Copier');
  copy.addEventListener('click', async () => {
    await copyText(url);
    copy.textContent = 'Copié';
  });

  return h('div', { class: 'link-field' }, h('span', { class: 'link-url' }, url), copy);
}

export async function copyText(text) {
  try {
    await navigator.clipboard.writeText(text);
  } catch {
    const area = h('textarea', { style: { position: 'fixed', opacity: '0' } });
    area.value = text;
    document.body.append(area);
    area.select();
    document.execCommand('copy');
    area.remove();
  }
}

// ---- En-tête d'écran -------------------------------------------------------------

/**
 * En-tête : grand titre à gauche, actions à droite. [back] ajoute la flèche
 * de retour ; [bottom] un élément sous le titre (onglets).
 */
export function pageHeader(title, { back, actions = [], bottom } = {}) {
  return h('header', { class: 'page-header' },
    h('div', { class: 'page-header-row' },
      back ? roundButton({ icon: 'back', label: 'Retour', onClick: back }) : null,
      h('div', { class: 'page-header-title' }, displayTitle(title, { size: 32 })),
      h('div', { class: 'page-header-actions' }, actions)),
    bottom ?? null);
}

// ---- Fenêtres --------------------------------------------------------------------

let layer = null;

function overlayRoot() {
  layer ??= h('div', { class: 'overlay-root' });
  if (!layer.isConnected) document.body.append(layer);

  return layer;
}

/** Message bref en bas de l'écran. */
export function toast(message, { duration = 5000, action } = {}) {
  const root = overlayRoot();
  root.querySelectorAll('.toast').forEach((t) => t.remove());
  const el = h('div', { class: 'toast', role: 'status' }, h('span', null, message), action ? h('button', { class: 'toast-action', type: 'button', onClick: action.onClick }, action.label) : null);
  root.append(el);
  // Une barre d'actions en bas de page ne doit pas être masquée.
  const bars = [...document.querySelectorAll('.action-bar')].filter((b) => b.offsetParent !== null);
  const bar = bars[bars.length - 1];
  if (bar) el.style.bottom = `${Math.round(window.innerHeight - bar.getBoundingClientRect().top + 10)}px`;
  setTimeout(() => el.classList.add('leaving'), duration - 250);
  setTimeout(() => el.remove(), duration);

  return el;
}

/** Message d'une erreur, sans jamais laisser passer le « 404 » d'une route absente. */
export function toastError(error) {
  toast(error?.status === 404 ? MISSING_ON_SITE : messageOf(error));
}

function modal(kind, build, { dismissable = true } = {}) {
  const root = overlayRoot();
  const previousFocus = document.activeElement;
  const backdrop = h('div', { class: 'backdrop' });
  const box = h('div', { class: kind, role: 'dialog', 'aria-modal': 'true' });
  const wrapper = h('div', { class: `modal modal-${kind}` }, backdrop, box);
  document.body.classList.add('modal-open');

  let closed = false;
  const close = () => {
    if (closed) return;
    closed = true;
    document.removeEventListener('keydown', onKey);
    wrapper.classList.add('leaving');
    setTimeout(() => {
      wrapper.remove();
      if (!root.querySelector('.modal')) document.body.classList.remove('modal-open');
      previousFocus?.focus?.();
    }, 180);
    onClose?.();
  };
  let onClose = null;
  const onKey = (event) => {
    if (event.key === 'Escape' && dismissable) close();
  };
  document.addEventListener('keydown', onKey);
  if (dismissable) backdrop.addEventListener('click', close);

  append(box, [build(close, (fn) => { onClose = fn; })]);
  root.append(wrapper);
  box.querySelector('input, textarea, button.btn-primary, button')?.focus?.({ preventScroll: true });

  return { close, el: box };
}

/** Feuille qui monte du bas de l'écran. */
export function sheet(build) {
  return modal('sheet', (close, setOnClose) => h('div', { class: 'sheet-content' }, h('div', { class: 'handle' }), build(close, setOnClose)));
}

/** Confirmation ; renvoie true si la personne confirme. */
export function confirmDialog(title, message, action = 'Confirmer', { danger = false } = {}) {
  return new Promise((resolve) => {
    let answered = false;
    const answer = (value, close) => {
      answered = true;
      resolve(value);
      close();
    };
    modal('dialog', (close, setOnClose) => {
      setOnClose(() => {
        if (!answered) resolve(false);
      });

      return h('div', null,
        h('h2', { class: 'dialog-title' }, title),
        message ? h('p', { class: 'dialog-text' }, message) : null,
        h('div', { class: 'dialog-actions' },
          button('Annuler', { variant: 'text', onClick: () => answer(false, close) }),
          button(action, { variant: danger ? 'danger' : 'primary', onClick: () => answer(true, close) })));
    });
  });
}

/** Demande un motif obligatoire ; null si la personne renonce. */
export function askReason(title, hint) {
  return new Promise((resolve) => {
    let answered = false;
    modal('dialog', (close, setOnClose) => {
      setOnClose(() => {
        if (!answered) resolve(null);
      });
      const area = h('textarea', { rows: '4', maxlength: '1000', placeholder: hint, 'aria-label': hint, autocapitalize: 'sentences' });
      const ok = button('Valider', { disabled: true, onClick: () => {
        answered = true;
        resolve(area.value.trim());
        close();
      } });
      area.addEventListener('input', () => {
        ok.disabled = area.value.trim() === '';
      });

      return h('div', null,
        h('h2', { class: 'dialog-title' }, title),
        area,
        h('div', { class: 'dialog-actions' }, button('Annuler', { variant: 'text', onClick: close }), ok));
    });
  });
}

/** Date et heure (sélecteur natif de l'iPhone) ; renvoie une Date ou null. */
export function askDateTime(title, initial, { min } = {}) {
  return new Promise((resolve) => {
    let answered = false;
    modal('dialog', (close, setOnClose) => {
      setOnClose(() => {
        if (!answered) resolve(null);
      });
      const input = h('input', { type: 'datetime-local', min: min ?? null, value: initial, 'aria-label': title });

      return h('div', null,
        h('h2', { class: 'dialog-title' }, title),
        input,
        h('div', { class: 'dialog-actions' },
          button('Annuler', { variant: 'text', onClick: close }),
          button('Valider', { onClick: () => {
            if (!input.value) return;
            answered = true;
            resolve(new Date(input.value));
            close();
          } })));
    });
  });
}

/** Feuille de partage d'un lien Bénin Bouge. [extra] ajoute une action propre à l'élément. */
export function shareSheet({ heading, title, url, extra }) {
  const open = (target) => window.open(target, '_blank', 'noopener');
  const text = `${title}\n${url}`;

  return sheet((close) => h('div', { class: 'share' },
    displayTitle(heading, { size: 22, tag: 'h2' }),
    h('p', { class: 'muted small-text clamp', style: { '--lines': '2' } }, title),
    linkField(url),
    h('div', { class: 'chips' },
      navigator.share
        ? h('button', { class: 'chip', type: 'button', onClick: () => navigator.share({ title, text: title, url }).catch(() => {}) }, 'Partager…')
        : null,
      h('button', { class: 'chip', type: 'button', onClick: () => open(`https://wa.me/?text=${encodeURIComponent(text)}`) }, 'WhatsApp'),
      h('button', { class: 'chip', type: 'button', onClick: () => open(`https://www.facebook.com/sharer/sharer.php?u=${encodeURIComponent(url)}`) }, 'Facebook'),
      h('a', { class: 'chip', href: `mailto:?subject=${encodeURIComponent(title)}&body=${encodeURIComponent(text)}` }, 'E-mail')),
    extra ? extra(close) : null));
}

/** Menu d'options (le « … » d'un article) sous forme de feuille. */
export function menuSheet(entries) {
  return sheet((close) => h('div', { class: 'menu' },
    entries.filter(Boolean).map(({ label, onClick, danger }) => h('button', {
      class: 'menu-item' + (danger ? ' danger' : ''), type: 'button',
      onClick: () => {
        close();
        onClick();
      },
    }, label))));
}

// ---- Chargement de données -------------------------------------------------------

/**
 * Charge des données du serveur : attente, erreur avec « Réessayer », puis
 * contenu. render(data, reload) renvoie le contenu à afficher.
 */
export function loader({ load, render }) {
  const el = h('div', { class: 'loader' }, h('div', { class: 'center-pad' }, spinner()));
  let data = null;
  let request = 0;
  let destroyed = false;

  const reload = async () => {
    const mine = ++request;
    try {
      const fresh = await load();
      if (destroyed || mine !== request) return;
      data = fresh;
      clear(el);
      append(el, [render(data, reload)]);
    } catch (e) {
      if (destroyed || mine !== request) return;
      if (data) {
        toastError(e);
        return;
      }
      clear(el);
      el.append(errorState(messageOf(e), () => {
        clear(el);
        el.append(h('div', { class: 'center-pad' }, spinner()));
        reload();
      }));
    }
  };
  reload();

  return { el, reload, destroy: () => { destroyed = true; } };
}

/** Exécute une action serveur et affiche son éventuel échec. Vrai si réussie. */
export async function runAction(action, { success } = {}) {
  try {
    await action();
    if (success) toast(success);

    return true;
  } catch (e) {
    toastError(e);

    return false;
  }
}

/**
 * Tirer vers le bas pour actualiser, sur un conteneur défilant. L'iPhone
 * n'offre pas ce geste aux applications installées.
 */
export function pullToRefresh(scroller, onRefresh) {
  const indicator = h('div', { class: 'ptr', 'aria-hidden': 'true' }, icon('refresh', 22));
  scroller.prepend(indicator);
  let startY = null;
  let pull = 0;
  let busy = false;

  scroller.addEventListener('touchstart', (event) => {
    startY = scroller.scrollTop <= 0 && !busy ? event.touches[0].clientY : null;
    pull = 0;
  }, { passive: true });

  scroller.addEventListener('touchmove', (event) => {
    if (startY === null) return;
    pull = Math.max(0, Math.min(110, (event.touches[0].clientY - startY) * 0.5));
    if (scroller.scrollTop > 0) pull = 0;
    indicator.style.height = `${pull}px`;
    indicator.style.opacity = String(Math.min(1, pull / 50));
    indicator.classList.toggle('ready', pull >= 60);
  }, { passive: true });

  const end = async () => {
    if (startY === null) return;
    startY = null;
    if (pull >= 60 && !busy) {
      busy = true;
      indicator.classList.add('spinning');
      indicator.style.height = '48px';
      try {
        await onRefresh();
      } finally {
        busy = false;
      }
    }
    indicator.classList.remove('spinning', 'ready');
    indicator.style.height = '0px';
    indicator.style.opacity = '0';
  };
  scroller.addEventListener('touchend', end, { passive: true });
  scroller.addEventListener('touchcancel', end, { passive: true });
}

/**
 * Liste paginée avec « Voir la suite ». fetch(page) renvoie { items, hasMore } ;
 * renderItem(item) renvoie un élément.
 */
export function pagedList({ fetch, renderItem, emptyMessage = 'Rien à afficher ici.', emptyIcon = 'article' }) {
  const list = h('div', { class: 'paged-list' });
  const footer = h('div', { class: 'paged-footer' });
  const el = h('div', { class: 'paged' }, list, footer);
  let page = 0;
  let request = 0;
  let loading = true;
  let hasMore = false;
  let error = null;
  let count = 0;
  let destroyed = false;

  const paintFooter = () => {
    clear(footer);
    if (loading) footer.append(h('div', { class: 'center-pad' }, spinner()));
    else if (error) footer.append(notice(error, { error: true, iconName: 'cloudOff' }), button('Réessayer', { variant: 'text', onClick: () => load(count === 0) }));
    else if (count === 0) footer.append(emptyState(emptyMessage, emptyIcon));
    else if (hasMore) footer.append(button('Voir la suite', { variant: 'text', onClick: () => load(false) }));
  };

  async function load(reset) {
    const mine = ++request;
    const next = reset ? 1 : page + 1;
    loading = true;
    error = null;
    paintFooter();
    try {
      const data = await fetch(next);
      if (destroyed || mine !== request) return;
      if (reset) {
        clear(list);
        count = 0;
      }
      for (const item of data.items) list.append(renderItem(item, count++));
      hasMore = data.hasMore;
      page = next;
    } catch (e) {
      if (destroyed || mine !== request) return;
      error = messageOf(e);
    }
    loading = false;
    paintFooter();
  }
  load(true);

  return {
    el,
    /** Relit depuis le début ; [empty] vide d'abord la liste (changement de filtre). */
    reload: ({ empty = false } = {}) => {
      if (empty) {
        clear(list);
        count = 0;
      }
      return load(true);
    },
    destroy: () => { destroyed = true; },
  };
}

/** Champ de recherche ; onChange est appelé 500 ms après la dernière frappe. */
export function searchBox(placeholder, onChange) {
  const input = h('input', { type: 'search', placeholder, 'aria-label': placeholder, enterkeyhint: 'search', autocomplete: 'off', autocapitalize: 'none' });
  let timer = null;
  input.addEventListener('input', () => {
    clearTimeout(timer);
    timer = setTimeout(() => onChange(input.value.trim()), 500);
  });

  return { el: h('div', { class: 'search' }, icon('search', 20), input), input };
}

/** Pastille d'état du dessous d'un écran : barre d'actions fixe. */
export function actionBar(...buttons) {
  return h('div', { class: 'action-bar' }, buttons.filter(Boolean));
}

/** Demande une ligne de texte (adresse d'un lien) ; null si la personne renonce. */
export function askText(title, { placeholder = '', type = 'text', action = 'Valider' } = {}) {
  return new Promise((resolve) => {
    let answered = false;
    modal('dialog', (close, setOnClose) => {
      setOnClose(() => {
        if (!answered) resolve(null);
      });
      const input = h('input', { type, placeholder, autocapitalize: 'none', autocorrect: 'off', spellcheck: 'false', 'aria-label': title });
      const submit = () => {
        answered = true;
        resolve(input.value.trim());
        close();
      };
      input.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') submit();
      });

      return h('div', null,
        h('h2', { class: 'dialog-title' }, title),
        input,
        h('div', { class: 'dialog-actions' }, button('Annuler', { variant: 'text', onClick: close }), button(action, { onClick: submit })));
    });
  });
}

/**
 * Sur iPhone, le clavier ne réduit pas la page : il la recouvre. Cette
 * fonction cale un écran plein cadre sur la zone réellement visible, pour que
 * sa barre du bas reste au-dessus du clavier.
 */
export function fitToVisualViewport(el) {
  const viewport = window.visualViewport;
  if (!viewport) return () => {};
  const fit = () => {
    el.style.height = `${viewport.height}px`;
    el.style.top = `${viewport.offsetTop}px`;
    el.style.bottom = 'auto';
    // Clavier ouvert : plus de zone de sécurité à réserver en bas.
    el.classList.toggle('keyboard', window.innerHeight - viewport.height > 120);
  };
  viewport.addEventListener('resize', fit);
  viewport.addEventListener('scroll', fit);
  fit();

  return () => {
    viewport.removeEventListener('resize', fit);
    viewport.removeEventListener('scroll', fit);
  };
}

/** Fenêtre d'attente qu'on ne peut pas fermer (envoi d'un fichier). Renvoie sa fonction de fermeture. */
export function busyDialog(message) {
  const { close } = modal('dialog', () => h('div', { class: 'busy' }, spinner(), h('span', null, message)), { dismissable: false });

  return close;
}

/** Rubrique à choisir : pilule neutre, aux couleurs de la rubrique quand elle est choisie. */
export function categoryChip(name, selected, onClick) {
  const [background, foreground] = categoryColors(name);

  return h('button', {
    class: 'chip caps' + (selected ? ' selected' : ''), type: 'button', 'aria-pressed': String(selected),
    style: selected ? { background, color: foreground } : {}, onClick,
  }, name);
}

// ---- Apparence --------------------------------------------------------------------

export const isDark = () => document.documentElement.dataset.theme === 'dark';

/** Bascule clair/sombre ; le choix est gardé sur l'appareil. */
export function toggleTheme() {
  const dark = !isDark();
  document.documentElement.dataset.theme = dark ? 'dark' : 'light';
  try {
    localStorage.setItem('bb.theme', dark ? 'dark' : 'light');
  } catch {
    // Choix non mémorisé : il durera jusqu'à la fermeture.
  }
  document.querySelectorAll('meta[name="theme-color"]').forEach((meta) => meta.setAttribute('content', dark ? '#111B14' : '#ffffff'));
  emit('theme');

  return dark;
}
