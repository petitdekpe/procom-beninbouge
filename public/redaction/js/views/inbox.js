// Ce qui attend la personne connectée. Complète la pastille de l'accueil.
import { api } from '../api.js';
import { h } from '../dom.js';
import { icon } from '../icons.js';
import { back, push } from '../router.js';
import { emptyState, loader, pageHeader, roundButton, sectionTitle } from '../ui.js';

function item(entry) {
  const urgent = entry.urgent === true;
  const open = () => push(entry.type === 'article' ? `/article/${entry.id}` : `/announcement/${entry.id}`);

  return h('button', { class: 'inbox-item' + (urgent ? ' urgent' : ''), type: 'button', onClick: open },
    h('span', { class: 'inbox-icon' }, icon(entry.type === 'article' ? 'article' : 'campaign', 24), urgent ? h('span', { class: 'sr-only' }, 'Urgent') : null),
    h('span', { class: 'inbox-text' },
      h('strong', { class: 'clamp', style: { '--lines': '2' } }, entry.title),
      entry.subtitle ? h('span', { class: 'small-text clamp', style: { '--lines': '2' } }, entry.subtitle) : null),
    icon('chevron', 22));
}

export function inboxView() {
  const list = loader({
    load: () => api.get('/inbox'),
    render: (data) => {
      const sections = data.sections.filter((s) => s.count !== 0);
      if (sections.length === 0) return emptyState('Rien ne vous attend pour le moment.', 'task');

      return h('div', null, sections.map((section) => h('div', null,
        sectionTitle(`${section.title} (${section.count})`),
        section.items.map(item))));
    },
  });
  const scroller = h('div', { class: 'scroll nav-space-small' }, list.el);

  return {
    el: h('div', { class: 'page-body' },
      pageHeader('À traiter', { back, actions: [roundButton({ icon: 'refresh', label: 'Actualiser', onClick: () => list.reload() })] }),
      scroller),
    onResume: () => list.reload(),
    destroy: () => list.destroy(),
  };
}
