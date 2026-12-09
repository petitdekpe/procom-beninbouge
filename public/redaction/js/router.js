// Routeur par ancre (#/article/12) : aucun réglage du serveur nécessaire, et le
// geste « glisser depuis le bord » de l'iPhone revient à l'écran précédent.
//
// Les quatre onglets (accueil, récaps, documents, profil) vivent dans la
// coquille ; tout le reste s'empile au-dessus, comme les écrans d'une
// application native. Chaque écran est un objet { el, destroy?, onShow? }.

export const TABS = ['/', '/recaps', '/documents', '/profile'];

const routes = [];
const stack = [];
let container = null;
let onTab = () => {};

/** Valeurs passées d'un écran à l'autre (ce qu'une adresse ne peut pas porter). */
export const memo = new Map();

/** Déclare un écran : route('/article/:id', ({ id }) => page). */
export function route(pattern, build) {
  const keys = [];
  const source = pattern.replace(/:([a-zA-Z]+)/g, (_, key) => {
    keys.push(key);
    return '([^/]+)';
  });
  routes.push({ regex: new RegExp(`^${source}$`), keys, build });
}

const known = (path) => routes.some(({ regex }) => regex.test(path));

const currentPath = () => decodeURIComponent(location.hash.slice(1)) || '/';

function build(path) {
  for (const { regex, keys, build: make } of routes) {
    const match = regex.exec(path);
    if (match) {
      const params = Object.fromEntries(keys.map((key, i) => [key, decodeURIComponent(match[i + 1])]));
      return make(params);
    }
  }

  return null;
}

function mount(path) {
  const page = build(path);
  if (!page) return false;
  page.path = path;
  page.el.classList.add('page', 'page-enter');
  container.append(page.el);
  stack.push(page);
  page.onShow?.();

  return true;
}

function unmount() {
  const page = stack.pop();
  if (!page) return;
  page.destroy?.();
  page.el.remove();
}

/** L'écran qui réapparaît relit ses données (retour de l'éditeur, d'une action…). */
function resume() {
  if (stack.length > 0) stack[stack.length - 1].onResume?.();
}

/** Ouvre un écran au-dessus des autres. */
export function push(path) {
  history.pushState({ d: stack.length + 1 }, '', `#${path}`);
  if (!mount(path)) history.back();
}

/** Remplace l'écran du dessus (après avoir créé un article, par exemple). */
export function replace(path) {
  if (stack.length === 0) return tab(path);
  unmount();
  history.replaceState({ d: stack.length + 1 }, '', `#${path}`);
  mount(path);
}

/** Revient à l'écran précédent ; à défaut, à l'accueil. */
export function back() {
  if (stack.length > 0 && (history.state?.d ?? 0) > 0) history.back();
  else if (stack.length > 0) {
    unmount();
    history.replaceState({ d: 0 }, '', '#/');
    onTab('/', true);
  }
}

/** Change d'onglet (seulement quand aucun écran n'est empilé). */
export function tab(path) {
  while (stack.length > 0) unmount();
  history.replaceState({ d: 0 }, '', `#${path}`);
  onTab(path);
}

export const depth = () => stack.length;

/** Adresse saisie ou collée à la main : l'accueil dessous, l'écran demandé au-dessus. */
function openDeep(path) {
  while (stack.length > 0) unmount();
  history.replaceState({ d: 0 }, '', '#/');
  onTab('/');
  history.pushState({ d: 1 }, '', `#${path}`);
  mount(path);
}

function sync() {
  if (history.state === null) {
    const typed = currentPath();
    if (!TABS.includes(typed) && known(typed)) return openDeep(typed);
  }
  const wanted = history.state?.d ?? 0;
  const popped = stack.length > wanted;
  while (stack.length > wanted) unmount();
  const path = currentPath();
  if (stack.length < wanted) {
    if (!mount(path)) back();
  } else if (wanted === 0) {
    onTab(TABS.includes(path) ? path : '/', popped);
  } else if (popped) {
    resume();
  }
}

/** Démarre le routeur ; [tabHandler] affiche l'onglet demandé. */
export function start(root, tabHandler) {
  container = root;
  onTab = tabHandler;
  window.removeEventListener('popstate', sync);
  window.addEventListener('popstate', sync);

  const path = currentPath();
  if (TABS.includes(path) || !known(path)) {
    history.replaceState({ d: 0 }, '', `#${TABS.includes(path) ? path : '/'}`);
    onTab(TABS.includes(path) ? path : '/');
    return;
  }
  // Adresse profonde (rechargement, lien).
  openDeep(path);
}

/** Retire de la pile tous les écrans (déconnexion). */
export function reset() {
  while (stack.length > 0) unmount();
  history.replaceState({ d: 0 }, '', '#/');
}
