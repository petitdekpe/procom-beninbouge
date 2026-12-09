import { api, ApiException, OfflineException, messageOf } from './api.js';
import { emit } from './bus.js';
import { dataUrlToBlob } from './images.js';
import { session } from './session.js';
import { drafts, readOptions, writeOptions } from './store.js';

const INLINE_IMAGE = /data:(image\/(?:jpeg|png|gif|webp));base64,([A-Za-z0-9+/=]+)/;
const sending = new Set();

export const isSending = (draftId) => sending.has(draftId);

/** Catégories et mots-clés ; la dernière liste reçue sert hors connexion. */
export async function articleOptions() {
  try {
    const data = await api.get('/articles/options');
    writeOptions(data);
    return data;
  } catch (e) {
    const saved = readOptions();
    if (e instanceof OfflineException && saved) return saved;
    throw e;
  }
}

/** Renvoie les brouillons en attente (retour au premier plan, minuterie). */
export async function syncQueued() {
  const userId = session.user?.id;
  if (!userId) return;
  for (const draft of await drafts.list(userId)) {
    if (draft.state !== 'queued' || isSending(draft.id)) continue;
    const result = await send(draft.id, { onlyIfQueued: true });
    // Toujours hors connexion : inutile d'essayer les suivants.
    if (!result.article && (await drafts.load(userId, draft.id))?.state === 'queued') break;
  }
}

async function uploadImage(blob) {
  const extension = blob.type.split('/')[1] ?? 'jpeg';
  const response = await api.send('POST', '/uploads/images', {
    file: { field: 'image', blob, filename: `image.${extension === 'jpeg' ? 'jpg' : extension}` },
  });

  return response.data.url;
}

/**
 * Envoie un brouillon au site. Rien n'est retiré de l'appareil avant que le
 * serveur ait confirmé, et chaque photo envoyée est notée aussitôt pour ne
 * pas repartir de zéro après une coupure.
 * [onlyIfQueued] : envoi automatique, qui renonce si la personne a repris le
 * brouillon entre-temps. Renvoie { article } ou { message }.
 */
export async function send(draftId, { onlyIfQueued = false } = {}) {
  const userId = session.user?.id;
  if (!userId) return { message: 'Reconnectez-vous pour envoyer ce brouillon.' };
  if (sending.has(draftId)) return { message: 'Envoi déjà en cours.' };
  sending.add(draftId);
  emit('drafts');

  let draft = null;
  try {
    draft = await drafts.load(userId, draftId);
    if (!draft) return { message: 'Ce brouillon n’existe plus.' };
    if (onlyIfQueued && draft.state !== 'queued') return {};
    draft.state = 'queued';
    draft.message = null;
    await drafts.save(draft);

    await uploadImages(draft);
    const article = await push(draft);
    await drafts.remove(draft);

    return { article };
  } catch (e) {
    if (e instanceof OfflineException) {
      return { message: 'Pas de connexion : le brouillon est gardé et partira au retour du réseau.' };
    }
    if (e instanceof ApiException) {
      if (draft) {
        if (e.status === 409) draft.state = 'conflict';
        else if (e.status >= 500 || e.status === 401 || e.status === 429) draft.state = 'queued';
        else draft.state = 'rejected';
        draft.message = e.message;
        await drafts.save(draft);
      }

      return { message: e.message };
    }

    return { message: `Impossible de lire ou d’écrire le brouillon : ${messageOf(e)}` };
  } finally {
    sending.delete(draftId);
    emit('drafts');
  }
}

async function uploadImages(draft) {
  if (draft.coverBlob) {
    draft.coverImage = await uploadImage(draft.coverBlob);
    draft.coverBlob = null;
    draft.coverDirty = true;
    await drafts.save(draft);
  }

  let match = INLINE_IMAGE.exec(draft.content);
  while (match) {
    const url = await uploadImage(dataUrlToBlob(match[0]));
    draft.content = draft.content.replaceAll(match[0], url);
    draft.contentDirty = true;
    await drafts.save(draft);
    match = INLINE_IMAGE.exec(draft.content);
  }
}

function fields(draft, all = false) {
  return {
    title: draft.title.trim(),
    // Un texte non retouché n'est pas renvoyé : il reste tel quel sur le site.
    ...(all || (draft.contentDirty && draft.bodyEditable) ? { content: draft.content } : {}),
    categoryId: draft.categoryId,
    tagIds: draft.tagIds,
    ...((all && draft.documents.length > 0) || draft.documentsDirty ? { documentIds: draft.documents.map((d) => d.id) } : {}),
    ...(all || draft.coverDirty ? { coverImage: draft.coverImage ?? '' } : {}),
    ...(session.can('articles.publish') ? { featured: draft.featured, pinned: draft.pinned } : {}),
  };
}

async function push(draft) {
  if (draft.serverId === null) {
    const data = await api.post('/articles', { clientId: draft.id, ...fields(draft, true) });
    if (!data.alreadyCreated) return data.article;

    // Un envoi précédent avait abouti sans que la réponse arrive : le
    // brouillon a pu changer depuis, on l'applique à l'article existant.
    draft.serverId = data.article.id;
    draft.baseVersion = data.article.version;
    draft.contentDirty = true;
    draft.coverDirty = true;
    draft.documentsDirty = draft.documents.length > 0;
    await drafts.save(draft);
  }

  const data = await api.put(`/articles/${draft.serverId}`, { version: draft.baseVersion, ...fields(draft) });

  return data.article;
}

