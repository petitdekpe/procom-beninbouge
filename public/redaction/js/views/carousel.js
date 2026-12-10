// Un carrousel en plein écran : les images défilent d'un balayage, la légende
// et les actions (publier, partager) en dessous. Toujours sombre, comme les récaps.
import { api, messageOf, MISSING_ON_SITE, isMissingOnSite } from '../api.js';
import { emit } from '../bus.js';
import { absolute } from '../config.js';
import { clear, formatAgo, h } from '../dom.js';
import { back } from '../router.js';
import { session } from '../session.js';
import { button, confirmDialog, copyText, displayTitle, errorState, pill, roundButton, runAction, shareSheet, siteImage, spinner, toast } from '../ui.js';

const RATIOS = { portrait: '4 / 5', square: '1 / 1', landscape: '1.91 / 1' };

export function carouselView({ id }) {
  let carousel = null;
  let error = null;
  let index = 0;
  let destroyed = false;

  const el = h('div', { class: 'page-body cview', 'data-theme': 'dark' });
  const body = h('div', { class: 'cview-body' });

  const track = () => body.querySelector('.cview-track');

  function go(target) {
    const node = track();
    if (!node || !carousel) return;
    index = Math.min(Math.max(target, 0), carousel.images.length - 1);
    node.scrollTo({ left: index * node.clientWidth, behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
    paintCounter();
  }

  function paintCounter() {
    const counter = body.querySelector('.cview-counter');
    if (counter) counter.textContent = `${index + 1} / ${carousel.images.length}`;
    body.querySelectorAll('.cview-dot').forEach((dot, i) => dot.classList.toggle('is-active', i === index));
  }

  async function publish() {
    if (!(await confirmDialog('Publier ce carrousel ?', 'Il apparaîtra sur l’accueil du site.', 'Publier'))) return;
    await runAction(async () => {
      const data = await api.post(`/carousels/${carousel.id}/published`, { published: true });
      carousel = data.carousel;
      emit('changed');
      paint();
    }, { success: 'Carrousel publié.' });
  }

  function paint() {
    clear(body);
    if (error) {
      body.append(h('div', { class: 'center-pad' }, errorState(error, load)));
      return;
    }
    if (!carousel) {
      body.append(h('div', { class: 'center-pad' }, spinner()));
      return;
    }

    const url = carousel.path ? absolute(carousel.path) : null;
    const canPublish = carousel.status !== 'published' && session.can('recaps.manage');
    const count = carousel.images.length;

    const node = h('div', {
      class: 'cview-track', tabindex: '0', role: 'group', 'aria-roledescription': 'carrousel', 'aria-label': carousel.title,
      style: { '--slide-ratio': RATIOS[carousel.format] ?? RATIOS.portrait },
      onScroll: () => {
        const next = Math.round(node.scrollLeft / (node.clientWidth || 1));
        if (next !== index) {
          index = next;
          paintCounter();
        }
      },
    }, carousel.images.map((image, i) => h('figure', { class: 'cview-slide', 'aria-label': `${i + 1} sur ${count}` },
      siteImage(image, { alt: `${carousel.title} (image ${i + 1} sur ${count})` }))));

    body.append(
      h('div', { class: 'cview-stage' },
        node,
        count > 1 ? h('span', { class: 'cview-counter', 'aria-hidden': 'true' }, `${index + 1} / ${count}`) : null,
        count > 1 ? h('div', { class: 'cview-dots' }, carousel.images.map((_, i) => h('button', {
          class: 'cview-dot' + (i === index ? ' is-active' : ''), type: 'button', 'aria-label': `Aller à l’image ${i + 1}`, onClick: () => go(i),
        }))) : null),
      h('div', { class: 'cview-card' },
        h('div', { class: 'cview-meta' },
          carousel.status !== 'published' ? pill('Brouillon', 'var(--paper)', 'var(--black)') : null,
          h('span', { class: 'muted small-text' }, formatAgo(carousel.date))),
        displayTitle(carousel.title, { size: 22, tag: 'h2', lines: 2 }),
        carousel.text && carousel.text !== carousel.title ? h('p', { class: 'clamp', style: { '--lines': '3' } }, carousel.text) : null,
        h('div', { class: 'cview-actions' },
          canPublish ? button('Publier', { small: true, onClick: publish }) : null,
          url ? button('Voir sur le site', { small: true, variant: canPublish ? 'outline' : 'primary', onClick: () => window.open(url, '_blank', 'noopener') }) : null,
          url ? button('Partager', { small: true, variant: 'outline', onClick: () => shareSheet({ heading: 'Partager le carrousel', title: carousel.title, url }) }) : null,
          url ? button('Copier le lien', { small: true, variant: 'text', onClick: async () => {
            await copyText(url);
            toast('Lien copié.');
          } }) : null)));
  }

  async function load() {
    error = null;
    try {
      const data = await api.get(`/carousels/${id}`);
      if (destroyed) return;
      carousel = data.carousel;
    } catch (e) {
      if (destroyed) return;
      error = isMissingOnSite(e) ? MISSING_ON_SITE : messageOf(e);
    }
    paint();
  }

  el.append(
    h('div', { class: 'cview-close' }, roundButton({ icon: 'close', label: 'Fermer', onClick: back, background: 'rgba(0,0,0,.55)' })),
    body);
  paint();
  load();

  return {
    el,
    destroy: () => {
      destroyed = true;
    },
  };
}
