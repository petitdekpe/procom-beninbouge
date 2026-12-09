// Création d'éléments, formats français et nettoyage du HTML des articles.
// Jamais d'innerHTML avec du contenu venant du site : on construit des nœuds.

const PROPERTIES = new Set(['value', 'checked', 'selected', 'indeterminate']);

/**
 * h('div', { class: 'carte', onClick: fn }, 'texte', autreElement)
 * Les enfants null, undefined ou false sont ignorés ; les tableaux sont aplatis.
 */
export function h(tag, props, ...children) {
  const el = document.createElement(tag);
  if (props) {
    for (const [key, value] of Object.entries(props)) {
      if (value === null || value === undefined || value === false) continue;
      if (key === 'class') {
        el.className = value;
      } else if (key === 'style' && typeof value === 'object') {
        for (const [name, v] of Object.entries(value)) {
          if (name.startsWith('--')) el.style.setProperty(name, v);
          else el.style[name] = v;
        }
      } else if (key.startsWith('on') && typeof value === 'function') {
        el.addEventListener(key.slice(2).toLowerCase(), value);
      } else if (PROPERTIES.has(key)) {
        el[key] = value;
      } else {
        el.setAttribute(key, value === true ? '' : String(value));
      }
    }
  }
  append(el, children);
  return el;
}

export function append(parent, children) {
  for (const child of children) {
    if (child === null || child === undefined || child === false) continue;
    if (Array.isArray(child)) append(parent, child);
    else if (child instanceof Node) parent.append(child);
    else parent.append(document.createTextNode(String(child)));
  }
  return parent;
}

export function clear(el) {
  while (el.firstChild) el.removeChild(el.firstChild);
  return el;
}

export function replaceChildren(el, ...children) {
  clear(el);
  return append(el, children);
}

// ---- Identifiants --------------------------------------------------------

/** Identifiant aléatoire : brouillons locaux et protection contre les doublons. */
export function newClientId() {
  const bytes = new Uint8Array(16);
  crypto.getRandomValues(bytes);
  return [...bytes].map((b) => b.toString(16).padStart(2, '0')).join('');
}

// ---- Formats français ----------------------------------------------------

const dateFormat = new Intl.DateTimeFormat('fr-FR', { day: 'numeric', month: 'short', year: 'numeric' });
const timeFormat = new Intl.DateTimeFormat('fr-FR', { hour: '2-digit', minute: '2-digit' });
const numberFormat = new Intl.NumberFormat('fr-FR');

function parseDate(value) {
  if (typeof value !== 'string' || value === '') return null;
  // « 2026-12-09 » seul est une date du calendrier, pas un instant.
  const date = /^\d{4}-\d{2}-\d{2}$/.test(value) ? new Date(`${value}T00:00:00`) : new Date(value);
  return Number.isNaN(date.getTime()) ? null : date;
}

export function formatDate(iso, { time = true } = {}) {
  const date = parseDate(iso);
  if (!date) return '—';
  return time ? `${dateFormat.format(date)} à ${timeFormat.format(date)}` : dateFormat.format(date);
}

/** « il y a 3 h » pour le récent, la date au-delà d'une semaine ou dans le futur. */
export function formatAgo(iso) {
  const date = parseDate(iso);
  if (!date) return '—';
  const seconds = (Date.now() - date.getTime()) / 1000;
  if (seconds < 0 || seconds >= 7 * 86400) return formatDate(iso, { time: false });
  const minutes = Math.floor(seconds / 60);
  if (minutes < 1) return 'à l’instant';
  if (minutes < 60) return `il y a ${minutes} min`;
  const hours = Math.floor(minutes / 60);
  if (hours < 24) return `il y a ${hours} h`;
  return `il y a ${Math.floor(hours / 24)} j`;
}

export function formatNumber(value) {
  return numberFormat.format(Number(value ?? 0));
}

/** « 12,4 k » pour les grands chiffres des compteurs. */
export function formatCompact(value) {
  const n = Number(value ?? 0);
  if (n < 1000) return String(n);
  const [divisor, unit] = n < 1_000_000 ? [1000, 'k'] : [1_000_000, 'M'];
  return `${new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 1 }).format(Math.floor((n * 10) / divisor) / 10)} ${unit}`;
}

export function formatSize(bytes) {
  if (typeof bytes !== 'number') return '';
  if (bytes < 1024 * 1024) return `${Math.ceil(bytes / 1024)} Ko`;
  return `${new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 1 }).format(bytes / (1024 * 1024))} Mo`;
}

/** Valeur d'un <input type="datetime-local"> pour un instant donné (heure locale). */
export function toLocalInput(date) {
  const pad = (n) => String(n).padStart(2, '0');
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

export const ARTICLE_STATUS = {
  draft: 'Brouillon',
  in_review: 'En relecture',
  in_correction: 'En correction',
  scheduled: 'Programmé',
  published: 'Publié',
  archived: 'Archivé',
};

/** Couleurs de la pastille d'une rubrique (variables CSS de la charte). */
export function categoryColors(name) {
  const key = String(name ?? '').toLowerCase();
  if (key.startsWith('bâtir') || key.startsWith('batir')) return ['var(--leaf)', 'var(--black)'];
  if (key.startsWith('vibrer')) return ['var(--yellow)', 'var(--black)'];
  if (key.startsWith('entreprendre')) return ['var(--tomato)', '#fff'];
  return ['var(--petrol)', 'var(--paper)'];
}

export function initials(name) {
  const words = String(name ?? '').trim().split(/\s+/).filter(Boolean);
  if (words.length === 0) return '?';
  const first = [...words[0]][0];
  return (words.length === 1 ? first : first + [...words[words.length - 1]][0]).toUpperCase();
}

// ---- HTML des articles ---------------------------------------------------

// Les mêmes éléments que App\Service\Mobile\HtmlContentPolicy accepte.
const ALLOWED_TAGS = new Set(['p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'h2', 'h3', 'blockquote', 'ul', 'ol', 'li', 'a', 'img', 'span']);
const DROPPED_WITH_CONTENT = new Set(['script', 'style', 'iframe', 'object', 'embed', 'template', 'noscript', 'svg', 'math', 'form', 'input', 'textarea', 'select', 'button']);

function safeUrl(value, schemes) {
  const url = String(value).replace(/[\u0000- ]+/g, '');
  const match = /^([a-z][a-z0-9+.-]*):/i.exec(url);
  return !match || schemes.includes(match[1].toLowerCase());
}

/**
 * Copie du HTML [html] réduite à ce que l'éditeur sait produire. [allowData]
 * laisse passer les images d'un brouillon (data:image/…) pour l'aperçu.
 */
export function sanitizeHtml(html, { allowData = false } = {}) {
  const parsed = new DOMParser().parseFromString(`<body>${html ?? ''}</body>`, 'text/html');
  const out = document.createDocumentFragment();

  const copy = (node, target) => {
    for (const child of node.childNodes) {
      if (child.nodeType === Node.TEXT_NODE) {
        target.append(document.createTextNode(child.nodeValue));
        continue;
      }
      if (child.nodeType !== Node.ELEMENT_NODE) continue;

      const tag = child.nodeName.toLowerCase();
      if (DROPPED_WITH_CONTENT.has(tag)) continue;
      if (!ALLOWED_TAGS.has(tag)) {
        copy(child, target); // on garde le texte, pas l'élément
        continue;
      }

      const el = document.createElement(tag);
      const className = child.getAttribute('class');
      if (className && /^ql-[a-z0-9-]+(\s+ql-[a-z0-9-]+)*$/.test(className.trim())) el.className = className.trim();

      if (tag === 'a') {
        const href = child.getAttribute('href');
        if (href && safeUrl(href, ['http', 'https', 'mailto', 'tel'])) {
          el.setAttribute('href', href);
          el.setAttribute('target', '_blank');
          el.setAttribute('rel', 'noopener noreferrer');
        }
      } else if (tag === 'img') {
        const src = child.getAttribute('src') ?? '';
        const dataImage = allowData && /^data:image\/(jpeg|png|gif|webp);base64,/i.test(src);
        if (!dataImage && !(src && safeUrl(src, ['http', 'https']))) continue;
        el.setAttribute('src', dataImage ? src : src.startsWith('/') ? location.origin + src : src);
        el.setAttribute('alt', child.getAttribute('alt') ?? '');
        el.setAttribute('loading', 'lazy');
      } else if (tag === 'li' && child.getAttribute('data-list')) {
        el.setAttribute('data-list', child.getAttribute('data-list'));
      }

      copy(child, el);
      target.append(el);
    }
  };

  copy(parsed.body, out);

  return out;
}

/** Les adresses des images d'un texte HTML. */
export function imagesIn(html) {
  return [...String(html ?? '').matchAll(/<img[^>]+src="([^"]+)"/g)].map((m) => m[1].replaceAll('&amp;', '&'));
}

/** Texte brut d'un HTML (extraits, comptage de caractères). */
export function textOf(html) {
  return new DOMParser().parseFromString(String(html ?? ''), 'text/html').body.textContent ?? '';
}

/** Le dépôt public envoie du texte brut, la rédaction du HTML. */
export function asHtml(text) {
  const value = String(text ?? '');
  if (value.trimStart().startsWith('<')) return value;
  const div = document.createElement('div');
  div.textContent = value;
  return div.innerHTML.replaceAll('\n', '<br>');
}

/** Corps d'article en lecture. */
export function articleBody(html, options) {
  const el = h('div', { class: 'article-body' });
  el.append(sanitizeHtml(html, options));
  return el;
}

/** Appel de la fonction [fn] au plus une fois tous les [wait] ms (le dernier appel gagne). */
export function debounce(fn, wait) {
  let timer = null;
  const debounced = (...args) => {
    clearTimeout(timer);
    timer = setTimeout(() => fn(...args), wait);
  };
  debounced.cancel = () => clearTimeout(timer);
  debounced.flush = (...args) => {
    clearTimeout(timer);
    return fn(...args);
  };
  return debounced;
}
