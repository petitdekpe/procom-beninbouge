// L'accueil : quatre compteurs, puis le fil des publications.
import { api, isMissingOnSite, messageOf, MISSING_ON_SITE } from '../api.js';
import { on } from '../bus.js';
import { absolute } from '../config.js';
import { ARTICLE_STATUS, clear, formatAgo, formatCompact, formatNumber, h } from '../dom.js';
import { icon } from '../icons.js';
import { push } from '../router.js';
import { session } from '../session.js';
import { categoryPill, displayTitle, emptyState, filterPills, menuSheet, notice, pill, placeholderBox, pullToRefresh, roundButton, shareSheet, siteImage, spinner, button, badge } from '../ui.js';
import { localDraftsBlock } from './articles.js';

/** Tant que le site n'a pas l'accueil complet : les articles seuls. */
async function articlesOnly(filter) {
  if (filter === 'recaps' || filter === 'carousels' || !session.canBrowseArticles) return [];
  const data = await api.get(`/articles?scope=${filter === 'drafts' ? 'mine' : 'all'}`);

  return data.items
    .filter((a) => filter !== 'drafts' || a.status === 'draft')
    .map((a) => ({ ...a, type: 'article', date: a.publishedAt ?? a.updatedAt }));
}

function post(item) {
  const recap = item.type === 'recap';
  const carousel = item.type === 'carousel';
  const open = () => push(recap ? `/recap/${item.id}` : carousel ? `/carousel/${item.id}` : `/article/${item.id}`);
  const author = (item.author ?? '').split(' ')[0];
  const share = () => shareSheet({ heading: 'Partager avec le lien Bénin Bouge', title: item.title, url: absolute(item.path) });

  const figure = (iconName, text, label) => h('span', { class: 'figure-inline', 'aria-label': label }, icon(iconName, 21), h('strong', null, text));

  return h('article', { class: 'post' },
    h('div', { class: 'post-head' },
      // Tout vient de Bénin Bouge : la date suffit, sans nom de compte.
      h('span', { class: 'muted small-text' }, formatAgo(item.date)),
      roundButton({
        icon: 'more', label: 'Options', background: 'transparent', size: 40,
        onClick: () => menuSheet([{ label: 'Ouvrir', onClick: open }, item.path ? { label: 'Partager', onClick: share } : null]),
      })),
    h('button', { class: 'post-cover', type: 'button', 'aria-label': `Ouvrir : ${item.title}`, onClick: open },
      item.coverImage ? siteImage(item.coverImage) : placeholderBox(recap ? 'video' : 'image'),
      carousel && item.imageCount > 1 ? h('span', { class: 'post-count' }, icon('image', 16), String(item.imageCount)) : null,
      item.category ? h('span', { class: 'post-category' }, categoryPill(item.category)) : null,
      recap && item.coverImage ? h('span', { class: 'post-play' }, icon('play', 56)) : null),
    h('div', { class: 'post-body' },
      item.views != null || item.comments != null || item.path
        ? h('div', { class: 'post-figures' },
          item.views != null ? figure('eye', `${formatNumber(item.views)} lectures`, `${item.views} lectures`) : null,
          item.comments != null ? figure('comment', formatNumber(item.comments), `${item.comments} commentaires`) : null,
          item.path ? h('button', { class: 'icon-button', type: 'button', 'aria-label': 'Partager', onClick: share }, icon('share', 21)) : null)
        : null,
      h('p', { class: 'post-status' }, [ARTICLE_STATUS[item.status] ?? item.status, author ? `par ${author}` : null].filter(Boolean).join(' · ').toUpperCase()),
      h('button', { class: 'post-title', type: 'button', onClick: open }, displayTitle(item.title, { size: 25, tag: 'span', lines: 3 })),
      item.excerpt ? h('p', { class: 'muted post-excerpt clamp', style: { '--lines': '2' } }, item.excerpt) : null,
      item.pendingApproval ? badge('À valider par un admin') : null));
}

export function feedView({ waiting, onInbox, onCreate, onRecaps }) {
  let filter = 'all';
  let stats = null;
  let items = [];
  let error = null;
  let loading = true;
  let request = 0;
  let loaded = false;

  const root = h('div', { class: 'scroll nav-space' });
  const headerSlot = h('div');
  const ringsSlot = h('div');
  const pillsSlot = h('div');
  const draftsSlot = h('div');
  const listSlot = h('div', { class: 'post-list' });
  const footerSlot = h('div');
  root.append(headerSlot, ringsSlot, pillsSlot, draftsSlot, listSlot, footerSlot);

  const drafts = localDraftsBlock({ onSent: () => load() });
  const dot = h('span', { class: 'dot', 'aria-hidden': 'true', hidden: true });
  const inboxButton = h('button', { class: 'round-button', type: 'button', 'aria-label': 'Notifications', title: 'Notifications', onClick: onInbox }, icon('heart', 22), dot);

  const paintHeader = () => {
    clear(headerSlot);
    headerSlot.append(h('div', { class: 'feed-header' },
      onCreate ? roundButton({ icon: 'plus', label: 'Publier', onClick: onCreate }) : h('span', { class: 'spacer-44' }),
      h('div', { class: 'feed-title' }, displayTitle('Bénin Bouge', { size: 28, tag: 'h1' }), session.user?.admin ? pill('Admin', 'var(--leaf)', 'var(--black)') : null),
      inboxButton));
  };

  const ring = (label, value, color, onClick) => h(onClick ? 'button' : 'div', { class: 'ring', type: onClick ? 'button' : null, 'aria-label': `${label} : ${value}`, onClick },
    h('span', { class: 'ring-circle', style: { borderColor: color } }, displayTitle(formatCompact(value), { size: 22, tag: 'span' })),
    h('span', { class: 'ring-label' }, label));

  const paintRings = () => {
    clear(ringsSlot);
    if (!stats) return;
    ringsSlot.append(h('div', { class: 'rings' },
      ring(stats.ownViewsOnly ? 'Mes lectures' : 'Lectures', stats.views, 'var(--yellow)'),
      ring('Articles', stats.articles, 'var(--leaf)', session.canBrowseArticles ? () => push('/articles') : null),
      ring('Recaps', stats.recaps, 'var(--tomato)', onRecaps),
      ring('Brouillons', stats.drafts, 'var(--line)', session.canWrite ? () => setFilter('drafts') : null)));
  };

  const paintPills = () => {
    clear(pillsSlot);
    pillsSlot.append(filterPills({ all: 'Tous', articles: 'Articles', recaps: 'Recaps', carousels: 'Carrousels', ...(session.canWrite ? { drafts: 'Brouillons' } : {}) }, filter, setFilter));
  };

  const paintList = () => {
    clear(listSlot);
    clear(footerSlot);
    clear(draftsSlot);
    if (filter === 'all' || filter === 'drafts') draftsSlot.append(drafts.el);
    for (const item of items) listSlot.append(post(item));

    if (error) {
      footerSlot.append(h('div', { class: 'pad-x' }, notice(error, { error: true, iconName: 'cloudOff' }), button('Réessayer', { variant: 'text', onClick: () => load() })));
    } else if (loading && items.length === 0) {
      footerSlot.append(h('div', { class: 'center-pad' }, spinner()));
    } else if (!loading && items.length === 0) {
      footerSlot.append(emptyState(!stats && (filter === 'recaps' || filter === 'carousels') ? MISSING_ON_SITE : 'Rien à afficher ici.', 'article'));
    } else if (filter === 'articles' && session.canBrowseArticles && items.length > 0) {
      footerSlot.append(h('div', { class: 'center' }, button('Tous les articles', { variant: 'text', onClick: () => push('/articles') })));
    }
  };

  async function load() {
    const mine = ++request;
    loading = true;
    paintList();
    try {
      let nextStats = null;
      let nextItems;
      try {
        const data = await api.get(`/home?filter=${filter}`);
        nextStats = data.stats;
        nextItems = data.items;
      } catch (e) {
        if (!isMissingOnSite(e)) throw e;
        nextItems = await articlesOnly(filter);
      }
      if (mine !== request) return;
      stats = nextStats;
      items = nextItems;
      error = null;
    } catch (e) {
      if (mine !== request) return;
      error = messageOf(e);
    }
    loading = false;
    loaded = true;
    paintRings();
    paintList();
  }

  function setFilter(value) {
    filter = value;
    items = [];
    paintPills();
    load();
  }

  paintHeader();
  paintPills();
  pullToRefresh(root, load);
  load();

  const stops = [
    on('changed', load),
    on('waiting', (count) => {
      dot.hidden = count === 0;
      inboxButton.setAttribute('aria-label', count === 0 ? 'Notifications' : `Notifications : ${count} à traiter`);
    }),
    on('session', () => {
      if (session.user) {
        paintHeader();
        paintPills();
      }
    }),
  ];
  dot.hidden = (waiting?.() ?? 0) === 0;

  return {
    el: root,
    setFilter,
    refresh: () => (loaded ? load() : undefined),
    destroy: () => {
      stops.forEach((stop) => stop());
      drafts.destroy();
    },
  };
}
