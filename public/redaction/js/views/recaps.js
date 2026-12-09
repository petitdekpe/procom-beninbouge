// Les récaps en plein écran, l'un après l'autre. Toujours sombre, comme une
// vidéo. En onglet, ou ouvert sur un récap précis (écran empilé).
import { api, messageOf, MISSING_ON_SITE, isMissingOnSite } from '../api.js';
import { on } from '../bus.js';
import { absolute } from '../config.js';
import { clear, formatAgo, h } from '../dom.js';
import { icon } from '../icons.js';
import { back } from '../router.js';
import { session } from '../session.js';
import { button, confirmDialog, copyText, displayTitle, emptyState, errorState, pill, roundButton, runAction, shareSheet, siteImage, spinner, toast } from '../ui.js';

export function recapsView({ startId = null } = {}) {
  const embedded = startId === null;
  const items = [];
  let page = 0;
  let hasMore = false;
  let loading = true;
  let error = null;
  let active = embedded ? false : true;
  let current = 0;
  let request = 0;
  let destroyed = false;
  let sound = false;

  const root = h('div', { class: 'reels-root', 'data-theme': 'dark' });
  const feed = h('div', { class: 'reels' });
  const reelEls = [];

  // Une seule balise vidéo, déplacée d'un récap à l'autre : une fois le son
  // activé par un geste, il le reste pour les suivants (règle de l'iPhone).
  const video = h('video', { class: 'reel-video', playsinline: '', 'webkit-playsinline': '', loop: '', muted: '', preload: 'metadata' });
  video.muted = true;
  let failed = false;
  let paused = false;

  const bar = () => reelEls[current]?.querySelector('.reel-progress-bar');
  video.addEventListener('timeupdate', () => {
    const el = bar();
    if (el && video.duration) el.style.width = `${(video.currentTime / video.duration) * 100}%`;
  });
  video.addEventListener('playing', () => {
    reelEls[current]?.classList.remove('loading');
    reelEls[current]?.classList.add('playing');
  });
  video.addEventListener('error', () => {
    failed = true;
    reelEls[current]?.classList.remove('loading');
    reelEls[current]?.classList.add('failed');
  });

  function attach(index) {
    const recap = items[index];
    const el = reelEls[index];
    if (!recap || !el) return;
    el.classList.remove('playing', 'failed', 'paused');
    el.classList.toggle('loading', Boolean(recap.videoUrl));
    const reset = el.querySelector('.reel-progress-bar');
    if (reset) reset.style.width = '0%';
    failed = false;
    paused = false;
    if (!recap.videoUrl) {
      video.removeAttribute('src');
      return;
    }
    el.querySelector('.reel-media').append(video);
    video.src = absolute(recap.videoUrl);
    video.muted = !sound;
    if (active) video.play().catch(() => {});
  }

  function setCurrent(index) {
    if (index === current && video.isConnected && reelEls[index]?.contains(video)) return;
    current = index;
    attach(index);
    if (hasMore && !loading && index >= items.length - 2) load();
  }

  const observer = new IntersectionObserver((entries) => {
    for (const entry of entries) {
      if (entry.isIntersecting && entry.intersectionRatio >= 0.6) setCurrent(reelEls.indexOf(entry.target));
    }
  }, { root: feed, threshold: [0.6] });

  function togglePlay() {
    if (!video.isConnected || failed) return;
    if (video.paused) {
      paused = false;
      video.play().catch(() => {});
    } else {
      paused = true;
      video.pause();
    }
    reelEls[current]?.classList.toggle('paused', paused);
  }

  const share = (recap) => shareSheet({ heading: 'Partager le récap', title: recap.title, url: absolute(recap.path) });

  async function publish(index) {
    const recap = items[index];
    if (!(await confirmDialog('Publier ce récap ?', 'Il apparaîtra sur l’accueil du site.', 'Publier'))) return;
    await runAction(async () => {
      const data = await api.post(`/recaps/${recap.id}/published`, { published: true });
      items[index] = data.recap;
      const fresh = reel(data.recap, index);
      reelEls[index].replaceWith(fresh);
      observer.unobserve(reelEls[index]);
      reelEls[index] = fresh;
      observer.observe(fresh);
      if (index === current) attach(index);
    }, { success: 'Récap publié.' });
  }

  function reel(recap, index) {
    const canPublish = recap.status !== 'published' && session.can('recaps.manage');
    const text = recap.text ?? '';
    const sideAction = (iconName, label, onClick) => h('div', { class: 'reel-action' },
      roundButton({ icon: iconName, label, onClick, background: 'rgba(0,0,0,.55)', size: 50 }),
      h('span', { 'aria-hidden': 'true' }, label));

    return h('section', { class: 'reel', 'aria-label': recap.title },
      h('div', { class: 'reel-media', onClick: togglePlay },
        recap.coverImage ? siteImage(recap.coverImage, { className: 'reel-cover' }) : h('div', { class: 'reel-cover reel-blank' }),
        h('div', { class: 'reel-shade' }),
        h('div', { class: 'reel-spinner' }, spinner()),
        h('div', { class: 'reel-pause' }, icon('play', 80)),
        h('div', { class: 'reel-error' }, 'Vidéo illisible pour le moment.'),
        recap.youtubeId ? h('div', { class: 'reel-youtube' }, button('Lire sur YouTube', { iconName: 'play', onClick: (e) => {
          e.stopPropagation();
          window.open(`https://youtu.be/${recap.youtubeId}`, '_blank', 'noopener');
        } })) : null),
      h('div', { class: 'reel-top' }, h('div', { class: 'reel-progress' }, h('div', { class: 'reel-progress-bar' })), h('span', { class: 'reel-date' }, formatAgo(recap.date))),
      h('div', { class: 'reel-bottom' },
        h('div', { class: 'reel-actions' },
          recap.videoUrl ? sideAction('volume', 'Son', (e) => {
            sound = !sound;
            video.muted = !sound;
            e.currentTarget.closest('.reel-action').classList.toggle('on', sound);
          }) : null,
          recap.path ? sideAction('share', 'Partager', () => share(recap)) : null,
          recap.path ? sideAction('link', 'Copier', async () => {
            await copyText(absolute(recap.path));
            toast('Lien copié.');
          }) : null),
        h('div', { class: 'reel-card' },
          recap.status !== 'published' ? pill('Brouillon', 'var(--paper)', 'var(--black)') : null,
          displayTitle(recap.title, { size: 22, tag: 'h2', lines: 2 }),
          text && text !== recap.title ? h('p', { class: 'clamp', style: { '--lines': '2' } }, text) : null,
          canPublish || recap.path
            ? button(canPublish ? 'Publier' : 'Voir sur le site', {
              small: true,
              onClick: () => (canPublish ? publish(index) : window.open(absolute(recap.path), '_blank', 'noopener')),
            })
            : null)));
  }

  function paint() {
    observer.disconnect();
    reelEls.length = 0;
    clear(feed);
    if (items.length === 0) {
      feed.append(h('div', { class: 'reels-empty' }, loading ? spinner() : error ? errorState(error, () => reload()) : emptyState('Aucun récap pour le moment.', 'video')));
      return;
    }
    items.forEach((recap, i) => {
      const el = reel(recap, i);
      reelEls.push(el);
      feed.append(el);
      observer.observe(el);
    });
  }

  async function load(reset = false) {
    const mine = ++request;
    loading = true;
    try {
      let next = reset ? 1 : page + 1;
      const found = [];
      let more = true;
      // Pour ouvrir un récap précis, on feuillette jusqu'à lui.
      while (more) {
        const data = await api.get(`/recaps?page=${next}`);
        found.push(...data.items);
        more = data.hasMore;
        if (!reset || startId === null || found.some((r) => r.id === startId) || !more) break;
        next++;
      }
      if (destroyed || mine !== request) return;
      if (reset) items.length = 0;
      const before = items.length;
      items.push(...found);
      hasMore = more;
      page = next;
      error = null;
      loading = false;
      if (reset) {
        const start = startId === null ? -1 : items.findIndex((r) => r.id === startId);
        current = Math.max(0, start);
        paint();
        requestAnimationFrame(() => {
          reelEls[current]?.scrollIntoView({ block: 'start' });
          attach(current);
        });
      } else {
        found.forEach((recap, i) => {
          const el = reel(recap, before + i);
          reelEls.push(el);
          feed.append(el);
          observer.observe(el);
        });
      }
    } catch (e) {
      if (destroyed || mine !== request) return;
      error = isMissingOnSite(e) ? MISSING_ON_SITE : messageOf(e);
      loading = false;
      if (items.length === 0) paint();
      else toast(error);
    }
  }

  const reload = () => load(true);

  root.append(feed);
  if (!embedded) {
    root.append(h('div', { class: 'reels-close' }, roundButton({ icon: 'close', label: 'Fermer', onClick: back, background: 'rgba(0,0,0,.55)' })));
  }
  paint();
  load(true);
  const stop = on('changed', reload);

  return {
    el: root,
    refresh: reload,
    /** Faux quand un autre onglet est affiché : la vidéo se met en pause. */
    setActive(value) {
      active = value;
      if (!value) video.pause();
      else if (!paused && video.isConnected) video.play().catch(() => {});
    },
    destroy: () => {
      destroyed = true;
      stop();
      observer.disconnect();
      video.pause();
      video.removeAttribute('src');
      video.load();
    },
  };
}
