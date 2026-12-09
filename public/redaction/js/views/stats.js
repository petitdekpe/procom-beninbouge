// Affichages, clics et taux de clic : les mêmes chiffres que la page
// « Performance » du back-office.
import { api } from '../api.js';
import { formatNumber, h } from '../dom.js';
import { figures, filterPills, loader, pullToRefresh } from '../ui.js';

const PERIODS = { 7: '7 jours', 30: '30 jours', 90: '90 jours', 0: 'Depuis le début' };

const rate = (ctr) => (ctr === null || ctr === undefined ? '—' : `${formatNumber(ctr)} %`);

function totals(title, data, columns) {
  return h('section', { class: 'card-box' },
    h('h2', { class: 'card-title' }, title),
    figures(Object.entries(columns).map(([key, label]) => [key === 'ctr' ? rate(data[key]) : formatNumber(data[key]), label]), { large: true }));
}

function row(entry, items) {
  return h('div', { class: 'stat-row' },
    h('strong', null, entry.title),
    h('span', { class: 'muted small-text' }, `${entry.advertiser} · ${entry.reference}`),
    figures(items));
}

export function statsView() {
  let days = '30';
  const list = loader({
    load: () => api.get(`/regie/stats?days=${days}`),
    render: (data) => h('div', null,
      totals('Publicités du slider', data.bannerTotals, { impressions: 'affichages', clicks: 'clics', ctr: 'taux de clic' }),
      data.banners.map((b) => row(b, [[formatNumber(b.impressions), 'affichages'], [formatNumber(b.clicks), 'clics'], [formatNumber(b.readers), 'lecteurs'], [rate(b.ctr), 'taux de clic']])),
      totals('Annonces', data.announcementTotals, { impressions: 'affichages', clicks: 'clics', ctr: 'taux de clic', views: 'vues de page', actions: 'contacts' }),
      data.announcements.map((a) => row(a, [[formatNumber(a.impressions), 'affichages'], [formatNumber(a.clicks), 'clics'], [rate(a.ctr), 'taux de clic'], [formatNumber(a.views), 'vues'], [formatNumber(a.actions), 'contacts']]))),
  });
  const scroller = h('div', { class: 'scroll grow' },
    filterPills(PERIODS, days, (value) => {
      days = value;
      list.reload();
    }),
    list.el);
  pullToRefresh(scroller, () => list.reload());

  return { el: h('div', { class: 'pane' }, scroller), reload: () => list.reload(), destroy: () => list.destroy() };
}
