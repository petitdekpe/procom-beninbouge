import { emit } from './bus.js';
import { newClientId } from './dom.js';

// ---- Brouillons d'articles -------------------------------------------------
//
// Un travail sur un article est gardé sur l'iPhone (IndexedDB) tant que le
// site ne l'a pas reçu. Les photos insérées dans le texte y sont incluses
// (data:…) et la couverture est un fichier à côté (coverBlob).

/**
 * États d'un brouillon :
 * - editing : en cours d'écriture, jamais envoyé sans qu'on le demande ;
 * - queued : envoi demandé, repartira dès que le réseau revient ;
 * - conflict : l'article a changé sur le site, à arbitrer ;
 * - rejected : le site a refusé l'envoi (voir message).
 */
export function createDraft(overrides = {}) {
  return {
    id: newClientId(),
    userId: null,
    serverId: null,
    baseVersion: null,
    title: '',
    content: '',
    categoryId: null,
    tagIds: [],
    coverImage: null,
    coverBlob: null,
    featured: false,
    pinned: false,
    contentDirty: false,
    coverDirty: false,
    bodyEditable: true,
    documents: [],
    documentsDirty: false,
    status: 'draft',
    state: 'editing',
    message: null,
    updatedAt: new Date().toISOString(),
    ...overrides,
  };
}

export function draftFromServer(article) {
  return createDraft({
    serverId: article.id,
    baseVersion: article.version,
    title: article.title ?? '',
    content: article.content ?? '',
    categoryId: article.categoryId ?? null,
    tagIds: [...(article.tagIds ?? [])],
    coverImage: article.coverImage ?? null,
    featured: article.featured,
    pinned: article.pinned,
    bodyEditable: article.canEditBody,
    documents: (article.documents ?? []).map((d) => ({ id: d.id, name: d.name })),
    status: article.status ?? 'draft',
  });
}

export const isBlank = (draft) =>
  draft.title.trim() === '' && draft.content === '' && !draft.coverBlob && !draft.coverImage;

const DB_NAME = 'bb-redaction';
const STORE = 'drafts';
let dbPromise = null;
const memory = new Map(); // repli si IndexedDB est indisponible

function openDb() {
  dbPromise ??= new Promise((resolve) => {
    if (!('indexedDB' in window)) return resolve(null);
    const request = indexedDB.open(DB_NAME, 1);
    request.onupgradeneeded = () => {
      const store = request.result.createObjectStore(STORE, { keyPath: 'id' });
      store.createIndex('userId', 'userId');
    };
    request.onsuccess = () => resolve(request.result);
    request.onerror = () => resolve(null);
    request.onblocked = () => resolve(null);
  });

  return dbPromise;
}

async function run(mode, action) {
  const db = await openDb();
  if (!db) return null;
  return new Promise((resolve, reject) => {
    const transaction = db.transaction(STORE, mode);
    const result = action(transaction.objectStore(STORE));
    transaction.oncomplete = () => resolve(result.result);
    transaction.onerror = () => reject(transaction.error);
    transaction.onabort = () => reject(transaction.error ?? new Error('Enregistrement annulé.'));
  });
}

export const drafts = {
  async list(userId) {
    const db = await openDb();
    const found = db ? ((await run('readonly', (s) => s.index('userId').getAll(userId))) ?? []) : [...memory.values()].filter((d) => d.userId === userId);

    return found.sort((a, b) => b.updatedAt.localeCompare(a.updatedAt));
  },

  async load(userId, id) {
    const db = await openDb();
    const draft = db ? await run('readonly', (s) => s.get(id)) : memory.get(id);

    return draft && draft.userId === userId ? draft : null;
  },

  /** Le brouillon local d'un article du site, s'il y en a un. */
  async forArticle(userId, serverId) {
    return (await this.list(userId)).find((d) => d.serverId === serverId) ?? null;
  },

  async save(draft) {
    draft.updatedAt = new Date().toISOString();
    const db = await openDb();
    if (db) await run('readwrite', (s) => s.put(draft));
    else memory.set(draft.id, structuredClone(draft));
    emit('drafts');
  },

  async remove(draft) {
    const db = await openDb();
    if (db) await run('readwrite', (s) => s.delete(draft.id));
    else memory.delete(draft.id);
    emit('drafts');
  },
};

// ---- Rubriques et mots-clés, gardés pour l'écriture hors connexion -----------

const OPTIONS_KEY = 'bb.options';

export function readOptions() {
  try {
    return JSON.parse(localStorage.getItem(OPTIONS_KEY) ?? 'null');
  } catch {
    return null;
  }
}

export function writeOptions(options) {
  try {
    localStorage.setItem(OPTIONS_KEY, JSON.stringify(options));
  } catch {
    // Stockage plein ou refusé : tant pis pour le hors connexion.
  }
}
