// La régie : chaque onglet n'apparaît que si le rôle y donne droit.
import { back } from '../router.js';
import { session } from '../session.js';
import { clear, h } from '../dom.js';
import { pageHeader, tabBar } from '../ui.js';
import { announcementList } from './announcements.js';
import { bannerList } from './banners.js';
import { statsView } from './stats.js';

export function regieView() {
  const tabs = [
    session.can('ads.manage') ? ['banners', 'Publicités', bannerList] : null,
    session.can('announcements.manage') ? ['announcements', 'Annonces', announcementList] : null,
    session.can('stats.view') ? ['stats', 'Performances', statsView] : null,
  ].filter(Boolean);

  const body = h('div', { class: 'pane-host' });
  const panes = new Map();
  let current = tabs[0][0];

  const show = (key) => {
    current = key;
    if (!panes.has(key)) panes.set(key, tabs.find(([k]) => k === key)[2]());
    clear(body);
    body.append(panes.get(key).el);
  };
  show(current);

  return {
    el: h('div', { class: 'page-body' }, pageHeader('Régie', { back, bottom: tabBar(tabs.map(([k, label]) => [k, label]), current, show) }), body),
    onResume: () => panes.get(current)?.reload?.(),
    destroy: () => panes.forEach((pane) => pane.destroy?.()),
  };
}
