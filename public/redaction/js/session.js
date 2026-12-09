import { api, ApiException, OfflineException } from './api.js';
import { emit } from './bus.js';

const TOKEN_KEY = 'bb.token';
const USER_KEY = 'bb.user';

function read(key) {
  try {
    return localStorage.getItem(key);
  } catch {
    return null;
  }
}

function write(key, value) {
  try {
    if (value === null) localStorage.removeItem(key);
    else localStorage.setItem(key, value);
  } catch {
    // Stockage refusé (navigation privée) : la session ne survivra pas à la fermeture.
  }
}

/** Nom de l'appareil, pour reconnaître un téléphone perdu dans la liste des appareils connectés. */
export function deviceName() {
  const ua = navigator.userAgent;
  const ios = /OS (\d+)[_.]/.exec(ua);
  const kind = /iPad/.test(ua) ? 'iPad' : /iPhone|iPod/.test(ua) ? 'iPhone' : null;
  const mode = isStandalone() ? 'application' : 'navigateur';
  if (kind) return `${kind} (iOS ${ios ? ios[1] : '?'}, ${mode})`;
  const android = /Android (\d+)/.exec(ua);
  if (android) return `Téléphone Android ${android[1]} (${mode})`;
  return `Ordinateur (${mode})`;
}

export function isStandalone() {
  return window.navigator.standalone === true || window.matchMedia('(display-mode: standalone)').matches;
}

/**
 * Session de la personne connectée. Seuls le jeton et le profil sont
 * conservés sur l'appareil, jamais le mot de passe. Les droits affichés ici
 * ne servent qu'à l'interface : le serveur vérifie chaque action.
 */
class Session {
  user = null;
  notice = null;

  constructor() {
    api.onUnauthorized = () => this.#clear('Votre session a expiré. Reconnectez-vous. Vos brouillons sont conservés.');
  }

  can(permission) {
    return this.user?.permissions.includes(permission) ?? false;
  }

  get canWrite() {
    return this.can('articles.write');
  }

  get canBrowseArticles() {
    return this.canWrite || this.can('workflow.review') || this.can('workflow.proofread');
  }

  get canSeeRegie() {
    return this.can('ads.manage') || this.can('announcements.manage') || this.can('stats.view');
  }

  get canSeeDocuments() {
    return this.can('media.manage') || this.canWrite;
  }

  /** Reprend la session au démarrage, même sans réseau. */
  async restore() {
    const token = read(TOKEN_KEY);
    const profile = read(USER_KEY);
    if (token && profile) {
      try {
        this.user = JSON.parse(profile);
        api.token = token;
      } catch {
        write(TOKEN_KEY, null);
        write(USER_KEY, null);
      }
    }
    emit('session');
    if (this.user) await this.refresh();
  }

  /** Relit les droits, qui peuvent avoir changé dans /admin/roles. */
  async refresh() {
    if (!this.user) return;
    try {
      const data = await api.get('/me');
      this.#store(data.user);
    } catch (e) {
      if (e instanceof OfflineException) return; // on garde le dernier profil connu
      if (e instanceof ApiException && e.status === 403) this.#clear('Ce compte n’a plus accès à la rédaction.');
    }
  }

  async login(email, password, code) {
    const body = { email, password, device: deviceName() };
    if (code) body.code = code;
    const data = await api.post('/login', body);
    api.token = data.token;
    this.notice = null;
    write(TOKEN_KEY, data.token);
    this.#store(data.user);
  }

  async logout() {
    try {
      await api.post('/logout');
    } catch {
      // Hors connexion ou session déjà fermée : l'accès reste révocable depuis un autre appareil.
    }
    this.#clear(null);
  }

  #store(user) {
    this.user = user;
    write(USER_KEY, JSON.stringify(user));
    emit('session');
  }

  #clear(message) {
    if (!this.user && !api.token) return;
    api.token = null;
    this.user = null;
    this.notice = message;
    write(TOKEN_KEY, null);
    write(USER_KEY, null);
    emit('session');
  }
}

export const session = new Session();
