// Liste des articles (mes articles, à relire, à corriger, tous) et brouillons
// gardés sur l'iPhone.
import { api } from '../api.js';
import { on } from '../bus.js';
import { append, clear, formatAgo, h } from '../dom.js';
import { icon } from '../icons.js';
import { back, push } from '../router.js';
import { session } from '../session.js';
import { drafts } from '../store.js';
import { isSending, send } from '../sync.js';
import { badge, pagedList, pageHeader, placeholderBox, searchBox, siteImage, statusBadge, tabBar, toast } from '../ui.js';
import { openEditor } from './editor.js';

/** Un article de la liste : grande photo en tête, vignette ensuite. */
function articleTile(article, large) {
  const a = article;
  const details = h('div', { class: 'tile-details' },
    h('div', { class: 'tile-meta' },
      h('span', { class: 'muted small-text ellipsis' }, a.category ?? 'Sans catégorie'),
      statusBadge(a.status)),
    h('h3', { class: 'tile-title' + (large ? ' large' : '') }, a.title),
    h('p', { class: 'muted small-text' }, [a.author, formatAgo(a.updatedAt)].filter(Boolean).join(' · ')),
    a.pendingApproval || (a.status === 'draft' && a.rejectionReason)
      ? h('div', { class: 'badges' },
        a.pendingApproval ? badge('À valider par un admin') : null,
        a.status === 'draft' && a.rejectionReason ? badge('Renvoyé', 'var(--tomato)') : null)
      : null);

  const thumb = a.coverImage ? siteImage(a.coverImage, { className: large ? 'tile-cover' : 'tile-thumb' }) : placeholderBox('article', large ? 'tile-cover' : 'tile-thumb');

  return h('button', { class: 'tile' + (large ? ' tile-large' : ''), type: 'button', onClick: () => push(`/article/${a.id}`) }, thumb, details);
}

/** Le travail gardé sur cet iPhone et pas encore reçu par le site. */
export function localDraftsBlock({ onSent } = {}) {
  const el = h('div');

  const paint = async () => {
    const userId = session.user?.id;
    const found = userId ? await drafts.list(userId) : [];
    clear(el);
    if (found.length === 0) return;

    append(el, [h('div', { class: 'local-drafts' },
      h('div', { class: 'local-drafts-head' }, icon('phone', 22), h('strong', null, 'Sur cet iPhone, pas encore sur le site')),
      found.map((draft) => {
        const sending = isSending(draft.id);
        const subtitle = sending ? 'Envoi en cours…' : {
          editing: 'Brouillon local',
          queued: 'En attente de réseau',
          conflict: 'Modifié aussi sur le site : à vérifier',
          rejected: `Refusé : ${draft.message ?? ''}`,
        }[draft.state];

        return h('div', { class: 'local-draft' },
          h('button', { class: 'local-draft-main', type: 'button', disabled: sending, onClick: () => openEditor(draft) },
            h('strong', { class: 'clamp', style: { '--lines': '2' } }, draft.title.trim() === '' ? 'Sans titre' : draft.title),
            h('span', { class: 'muted small-text' }, subtitle)),
          draft.state === 'queued' && !sending
            ? h('button', {
              class: 'round-button', type: 'button', 'aria-label': 'Envoyer maintenant', title: 'Envoyer maintenant',
              onClick: async () => {
                const result = await send(draft.id);
                toast(result.message ?? 'Article envoyé au site.');
                if (result.article) onSent?.();
              },
            }, icon('upload', 20))
            : null);
      }))]);
  };
  paint();
  const stops = [on('drafts', paint)];

  return { el, destroy: () => stops.forEach((stop) => stop()) };
}

function articleList(scope) {
  let query = '';
  const search = searchBox('Rechercher un titre', (value) => {
    query = value;
    list.reload({ empty: true });
  });
  const list = pagedList({
    fetch: (page) => api.get(`/articles?${new URLSearchParams({ scope, page: String(page), q: query })}`),
    renderItem: (a, index) => articleTile(a, query === '' && index === 0 && Boolean(a.coverImage)),
    emptyMessage: 'Aucun article ici.',
  });
  const local = scope === 'mine' ? localDraftsBlock({ onSent: () => list.reload() }) : null;

  return {
    el: h('div', { class: 'tab-content' }, h('div', { class: 'pad-x' }, search.el), local?.el, list.el),
    reload: () => list.reload(),
    destroy: () => {
      list.destroy();
      local?.destroy();
    },
  };
}

export function articlesView() {
  const tabs = [
    session.canWrite ? ['mine', 'Mes articles'] : null,
    session.can('workflow.review') ? ['review', 'À relire'] : null,
    session.can('workflow.proofread') ? ['correction', 'À corriger'] : null,
    ['all', 'Tous'],
  ].filter(Boolean);

  const panes = new Map();
  const body = h('div', { class: 'scroll nav-space-small' });
  let current = tabs[0][0];

  const show = (key) => {
    current = key;
    if (!panes.has(key)) panes.set(key, articleList(key));
    clear(body);
    body.append(panes.get(key).el);
  };
  const stopChanged = on('changed', () => panes.get(current)?.reload());
  show(current);

  const fab = session.canWrite
    ? h('button', { class: 'fab', type: 'button', onClick: () => openEditor() }, icon('edit', 22), 'Écrire')
    : null;

  const el = h('div', { class: 'page-body' },
    pageHeader('Articles', { back, bottom: tabBar(tabs, current, show) }),
    body, fab);

  return {
    el,
    onResume: () => panes.get(current)?.reload(),
    destroy: () => {
      stopChanged();
      panes.forEach((pane) => pane.destroy());
    },
  };
}
