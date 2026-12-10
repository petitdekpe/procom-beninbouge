// La coquille de l'application : quatre onglets et la barre noire flottante
// avec, au centre, le bouton « + » qui ouvre les formats à publier.
import { api } from '../api.js';
import { emit, on } from '../bus.js';
import { clear, h } from '../dom.js';
import { icon } from '../icons.js';
import { push, tab, TABS } from '../router.js';
import { session } from '../session.js';
import { drafts } from '../store.js';
import { articleOptions, syncQueued } from '../sync.js';
import { displayTitle, initialsAvatar } from '../ui.js';
import { accountView, updateAppBadge } from './account.js';
import { importDocument, documentsView } from './documents.js';
import { openEditor } from './editor.js';
import { feedView } from './feed.js';
import { recapsView } from './recaps.js';

export function createShell() {
  let waiting = 0;
  let current = '/';
  let creating = false;
  const views = new Map();

  const panes = h('div', { class: 'tab-panes' });
  const island = h('nav', { class: 'island', 'aria-label': 'Navigation' });
  const createLayer = h('div', { class: 'create-layer', hidden: true });
  const el = h('div', { class: 'shell' }, panes, createLayer, island);

  const documentsAllowed = () => session.canSeeDocuments;
  const canCreate = () => session.canWrite || session.can('recaps.manage') || documentsAllowed();

  const openInbox = () => {
    closeCreate();
    push('/inbox');
  };

  function build(path) {
    switch (path) {
      case '/': return feedView({ waiting: () => waiting, onInbox: openInbox, onCreate: canCreate() ? toggleCreate : null, onRecaps: () => tab('/recaps') });
      case '/recaps': return recapsView();
      case '/documents': return documentsView();
      default: return accountView({ getWaiting: () => waiting, onInbox: openInbox });
    }
  }

  function setTab(path, resumed = false) {
    if (!TABS.includes(path) || (path === '/documents' && !documentsAllowed())) path = '/';
    closeCreate();
    current = path;
    if (!views.has(path)) {
      const view = build(path);
      view.pane = h('section', { class: 'tab-pane', hidden: true }, view.el);
      views.set(path, view);
      panes.append(view.pane);
    } else if (resumed) {
      views.get(path).refresh?.();
    }
    for (const [key, view] of views) {
      view.pane.hidden = key !== path;
      view.setActive?.(key === path);
    }
    paintIsland();
  }

  function closeCreate() {
    if (!creating) return;
    creating = false;
    createLayer.hidden = true;
    clear(createLayer);
    paintIsland();
  }

  async function toggleCreate() {
    if (creating) return closeCreate();
    const pending = (await drafts.list(session.user.id)).length;
    creating = true;
    clear(createLayer);

    const row = (iconName, tile, color, title, text, onClick) => h('button', { class: 'create-row', type: 'button', onClick },
      h('span', { class: 'create-tile', style: { background: tile, color } }, icon(iconName, 26)),
      h('span', { class: 'create-text' }, h('strong', null, title), h('span', { class: 'muted small-text' }, text)),
      icon('chevron', 22));

    createLayer.append(
      h('div', { class: 'create-backdrop', onClick: closeCreate }),
      h('div', { class: 'create-sheet', role: 'dialog', 'aria-label': 'Publier sur Bénin Bouge' },
        h('div', { class: 'handle' }),
        displayTitle('Publier sur Bénin Bouge', { size: 24, tag: 'h2' }),
        h('p', { class: 'muted small-text' }, 'Choisissez un format, c’est parti.'),
        session.canWrite ? row('article', 'var(--leaf)', 'var(--black)', 'Article', 'Images + texte, publié sur beninbouge.bj', () => {
          closeCreate();
          openEditor();
        }) : null,
        session.can('recaps.manage') ? row('video', 'var(--yellow)', 'var(--black)', 'Recap', 'Vidéo verticale courte, façon réel', () => {
          closeCreate();
          push('/recap-new');
        }) : null,
        session.can('recaps.manage') ? row('image', 'var(--tomato)', 'var(--paper)', 'Carrousel', 'Plusieurs images à faire défiler, façon Instagram', () => {
          closeCreate();
          push('/carousel-new');
        }) : null,
        documentsAllowed() ? row('upload', 'var(--black)', 'var(--paper)', 'Document', 'PDF, Word, Excel… avec lien de partage Bénin Bouge', () => {
          closeCreate();
          importDocument();
        }) : null,
        pending > 0 ? h('button', { class: 'btn btn-text', type: 'button', onClick: () => {
          closeCreate();
          tab('/');
          views.get('/')?.setFilter('drafts');
        } }, pending === 1 ? '1 brouillon en attente' : `${pending} brouillons en attente`) : null));
    createLayer.hidden = false;
    paintIsland();
  }

  function paintIsland() {
    clear(island);
    const item = (path, label, iconName) => {
      const selected = current === path && !creating;

      return h('button', {
        class: 'island-item' + (selected ? ' selected' : ''), type: 'button', 'aria-label': label, title: label, 'aria-current': selected ? 'page' : null,
        onClick: () => {
          if (current === path) views.get(path)?.refresh?.();
          tab(path);
        },
      }, iconName === 'avatar' ? initialsAvatar(session.user?.displayName ?? '', 30) : icon(iconName, 26));
    };

    island.append(
      item('/', 'Accueil', 'home'),
      item('/recaps', 'Recaps', 'recaps'),
      canCreate() ? h('button', { class: 'island-plus' + (creating ? ' open' : ''), type: 'button', 'aria-label': creating ? 'Fermer' : 'Publier', title: creating ? 'Fermer' : 'Publier', onClick: toggleCreate }, icon('plus', 30)) : null,
      documentsAllowed() ? item('/documents', 'Documents', 'document') : null,
      item('/profile', 'Profil', 'avatar'));
  }

  // ---- Ce qui attend la personne, brouillons à renvoyer, reprise --------------------

  async function countWaiting() {
    try {
      const data = await api.get('/inbox');
      waiting = data.sections.reduce((total, section) => total + section.count, 0);
      emit('waiting', waiting);
      updateAppBadge(waiting);
    } catch {
      // Hors connexion : la pastille garde son dernier état.
    }
  }

  const resume = () => {
    if (document.visibilityState !== 'visible' || !session.user) return;
    session.refresh();
    syncQueued();
    countWaiting();
  };

  const timers = [
    // Les brouillons en attente repartent régulièrement tant que l'application est ouverte.
    setInterval(() => syncQueued(), 45_000),
    setInterval(() => document.visibilityState === 'visible' && countWaiting(), 120_000),
  ];
  document.addEventListener('visibilitychange', resume);
  window.addEventListener('online', resume);
  const stops = [on('changed', countWaiting)];

  setTab('/');
  syncQueued();
  countWaiting();
  // Rubriques et mots-clés gardés en mémoire : on peut rédiger sans réseau dès la première fois.
  articleOptions().catch(() => {});

  return {
    el,
    setTab,
    /** Les droits ont pu changer : la barre se redessine. */
    repaint: paintIsland,
    destroy: () => {
      timers.forEach(clearInterval);
      document.removeEventListener('visibilitychange', resume);
      window.removeEventListener('online', resume);
      stops.forEach((stop) => stop());
      for (const view of views.values()) view.destroy?.();
    },
  };
}
