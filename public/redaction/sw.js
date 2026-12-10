/* Service worker de Bénin Bouge.
 *
 * Il ne garde que le « squelette » de l'application (pages, scripts, styles,
 * polices, icônes) pour qu'elle s'ouvre sans réseau. Jamais l'API ni les
 * images du site : les données viennent toujours du serveur.
 *
 * À chaque modification d'un fichier de ce dossier, augmentez VERSION : le
 * téléphone récupère alors tout le squelette d'un bloc.
 */
const VERSION = 'bb-redaction-5';

const SHELL = [
  'index.html',
  'manifest.webmanifest',
  'css/app.css',
  'css/quill.snow.css',
  'fonts/tt-commons-regular.woff2',
  'fonts/tt-commons-medium.woff2',
  'fonts/tt-commons-semibold.woff2',
  'fonts/tt-commons-bold.woff2',
  'fonts/mouzambik-regular.woff2',
  'icons/apple-touch-icon.png',
  'icons/icon-192.png',
  'icons/icon-512.png',
  'icons/logo-benin-bouge-blanc.png',
  'icons/logo-benin-bouge-noir.png',
  'js/theme-boot.js',
  'js/app.js',
  'js/api.js',
  'js/bus.js',
  'js/config.js',
  'js/dom.js',
  'js/icons.js',
  'js/images.js',
  'js/router.js',
  'js/session.js',
  'js/store.js',
  'js/sync.js',
  'js/ui.js',
  'js/vendor/quill.js',
  'js/views/account.js',
  'js/views/announcements.js',
  'js/views/article.js',
  'js/views/articles.js',
  'js/views/banners.js',
  'js/views/carousel-editor.js',
  'js/views/carousel.js',
  'js/views/documents.js',
  'js/views/editor.js',
  'js/views/feed.js',
  'js/views/inbox.js',
  'js/views/install.js',
  'js/views/login.js',
  'js/views/recap-editor.js',
  'js/views/recaps.js',
  'js/views/regie.js',
  'js/views/rich-editor.js',
  'js/views/shell.js',
  'js/views/stats.js',
];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(VERSION).then((cache) =>
      // « reload » : on ne veut pas d'une copie périmée du cache HTTP.
      Promise.all(SHELL.map((path) => cache.add(new Request(path, { cache: 'reload' }))))
    )
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((key) => key !== VERSION).map((key) => caches.delete(key))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('message', (event) => {
  if (event.data === 'skip-waiting') self.skipWaiting();
});

self.addEventListener('fetch', (event) => {
  const request = event.request;
  if (request.method !== 'GET') return;

  const url = new URL(request.url);
  // Seul le dossier de l'application est géré ; l'API et les médias passent directement.
  if (url.origin !== self.location.origin || !url.pathname.startsWith(new URL('./', self.location).pathname)) return;

  event.respondWith(
    caches.match(request, { ignoreSearch: true }).then((cached) => {
      if (cached) return cached;
      // Ouverture de /redaction/ sans « index.html ».
      if (request.mode === 'navigate') return caches.match('index.html').then((page) => page || fetch(request));
      return fetch(request);
    })
  );
});
