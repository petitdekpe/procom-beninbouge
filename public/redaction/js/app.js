// Point d'entrée : service worker, session, écrans.
import { on } from './bus.js';
import { clear, h } from './dom.js';
import { reset, route, start } from './router.js';
import { session } from './session.js';
import { toast } from './ui.js';
import { announcementDetailView, announcementFormView } from './views/announcements.js';
import { articleView } from './views/article.js';
import { articlesView } from './views/articles.js';
import { bannerFormView } from './views/banners.js';
import { carouselEditorView } from './views/carousel-editor.js';
import { carouselView } from './views/carousel.js';
import { documentsView } from './views/documents.js';
import { editorView } from './views/editor.js';
import { inboxView } from './views/inbox.js';
import { loginView } from './views/login.js';
import { recapEditorView } from './views/recap-editor.js';
import { recapsView } from './views/recaps.js';
import { regieView } from './views/regie.js';
import { createShell } from './views/shell.js';

const root = document.getElementById('app');

route('/inbox', () => inboxView());
route('/articles', () => articlesView());
route('/article/:id', ({ id }) => articleView({ id }));
route('/edit/:draftId', ({ draftId }) => editorView({ draftId }));
route('/recap/:id', ({ id }) => recapsView({ startId: Number(id) }));
route('/recap-new', () => recapEditorView());
route('/carousel/:id', ({ id }) => carouselView({ id }));
route('/carousel-new', () => carouselEditorView());
route('/documents/pick', () => documentsView({ picking: true }));
route('/regie', () => regieView());
route('/banner/:id', ({ id }) => bannerFormView({ id }));
route('/announcement/new', () => announcementFormView());
route('/announcement/:id', ({ id }) => announcementDetailView({ id }));

let shell = null;
let signedIn = null; // identifiant de la personne dont les écrans sont affichés

function render() {
  const user = session.user;
  if (user && signedIn === user.id) {
    shell?.repaint();
    return;
  }

  if (shell) {
    shell.destroy();
    shell = null;
    reset();
  }
  clear(root);
  signedIn = user?.id ?? null;

  if (!user) {
    root.append(loginView());
    return;
  }
  const stack = h('div', { class: 'stack-layer' });
  shell = createShell();
  root.append(shell.el, stack);
  start(stack, (path, resumed) => shell.setTab(path, resumed));
}

on('session', render);

// ---- Service worker : l'application s'ouvre sans réseau --------------------------

async function registerWorker() {
  if (!('serviceWorker' in navigator)) return;
  try {
    const registration = await navigator.serviceWorker.register('sw.js', { scope: './' });
    const offer = (worker) => toast('Une nouvelle version est prête.', {
      duration: 60_000,
      action: {
        label: 'Mettre à jour',
        onClick: () => {
          worker.postMessage('skip-waiting');
          navigator.serviceWorker.addEventListener('controllerchange', () => location.reload(), { once: true });
        },
      },
    });
    if (registration.waiting && navigator.serviceWorker.controller) offer(registration.waiting);
    registration.addEventListener('updatefound', () => {
      const worker = registration.installing;
      worker?.addEventListener('statechange', () => {
        if (worker.state === 'installed' && navigator.serviceWorker.controller) offer(worker);
      });
    });
    document.addEventListener('visibilitychange', () => {
      if (document.visibilityState === 'visible') registration.update().catch(() => {});
    });
  } catch {
    // Sans service worker, l'application fonctionne, simplement pas hors connexion.
  }
}

registerWorker();
session.restore();
