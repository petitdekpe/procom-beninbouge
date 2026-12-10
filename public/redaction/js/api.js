import { API_URL } from './config.js';

/** Erreur renvoyée par le serveur, avec un message affichable. */
export class ApiException extends Error {
  constructor(status, message, body = {}) {
    super(message);
    this.name = 'ApiException';
    this.status = status;
    this.body = body;
  }
}

/** Le serveur n'a pas pu être joint : rien ne dit si la demande est passée. */
export class OfflineException extends Error {
  constructor() {
    super('Pas de connexion. Réessayez quand le réseau sera revenu.');
    this.name = 'OfflineException';
  }
}

/** Le site en ligne n'a pas encore cette partie de l'API. */
export const isMissingOnSite = (error) => error instanceof ApiException && error.status === 404;
export const MISSING_ON_SITE = 'Disponible après la prochaine mise à jour du site.';

/** Message affichable pour n'importe quelle erreur. */
export function messageOf(error) {
  if (isMissingOnSite(error)) return MISSING_ON_SITE;
  return error instanceof Error ? error.message : String(error);
}

/**
 * Client de l'API de l'application (/api/mobile/v1). Le jeton est celui de
 * cet appareil : révocable depuis le profil, jamais le mot de passe.
 */
class ApiClient {
  token = null;

  /** Appelé quand le serveur ne reconnaît plus la session. */
  onUnauthorized = null;

  get(path) {
    return this.send('GET', path).then((r) => r.data);
  }

  post(path, body) {
    return this.send('POST', path, { body }).then((r) => r.data);
  }

  put(path, body) {
    return this.send('PUT', path, { body }).then((r) => r.data);
  }

  delete(path) {
    return this.send('DELETE', path).then((r) => r.data);
  }

  /**
   * [file] : { field, blob, filename } pour un envoi multipart (les champs
   * texte partent en JSON dans « data », comme le fait l'application Android).
   * [files] : la même chose pour plusieurs fichiers (champ « images[] » d'un carrousel).
   */
  async send(method, path, { body, file, files, onProgress } = {}) {
    const uploads = files ?? (file ? [file] : []);
    const headers = { Accept: 'application/json' };
    if (this.token) headers.Authorization = `Bearer ${this.token}`;

    let payload;
    if (uploads.length > 0) {
      payload = new FormData();
      if (body) payload.append('data', JSON.stringify(body));
      for (const upload of uploads) payload.append(upload.field, upload.blob, upload.filename ?? 'fichier');
    } else if (body !== undefined) {
      headers['Content-Type'] = 'application/json';
      payload = JSON.stringify(body);
    }

    // Les envois de fichiers ont besoin de temps sur un réseau lent.
    const bytes = uploads.reduce((total, upload) => total + upload.blob.size, 0);
    const limit = uploads.length > 0 ? (bytes > 6 * 1024 * 1024 ? 900_000 : 120_000) : 40_000;
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), limit);

    let response;
    let text;
    try {
      if (uploads.length > 0 && onProgress) {
        // fetch ne dit pas où en est un envoi : XMLHttpRequest, pour les vidéos.
        ({ response, text } = await uploadWithProgress(method, API_URL + path, headers, payload, controller.signal, onProgress));
      } else {
        response = await fetch(API_URL + path, { method, headers, body: payload, signal: controller.signal, cache: 'no-store' });
        text = await response.text();
      }
    } catch {
      throw new OfflineException();
    } finally {
      clearTimeout(timer);
    }

    let data = {};
    try {
      const decoded = JSON.parse(text);
      if (decoded && typeof decoded === 'object' && !Array.isArray(decoded)) data = decoded;
    } catch {
      if (response.status < 300) throw new ApiException(response.status, 'Réponse illisible du serveur.');
    }

    if (response.status >= 300) {
      if (response.status === 401 && this.token) this.onUnauthorized?.();
      const message = data.error
        ?? (response.status === 401
          ? 'Votre session a expiré. Reconnectez-vous.'
          : `Le serveur a rencontré un problème (code ${response.status}).`);
      throw new ApiException(response.status, message, data);
    }

    return { status: response.status, data };
  }
}

function uploadWithProgress(method, url, headers, payload, signal, onProgress) {
  return new Promise((resolve, reject) => {
    const request = new XMLHttpRequest();
    request.open(method, url);
    for (const [name, value] of Object.entries(headers)) request.setRequestHeader(name, value);
    request.upload.onprogress = (event) => {
      if (event.lengthComputable) onProgress(event.loaded / event.total);
    };
    request.onload = () => resolve({ response: { status: request.status }, text: request.responseText });
    request.onerror = () => reject(new Error('réseau'));
    request.ontimeout = request.onerror;
    request.onabort = request.onerror;
    signal.addEventListener('abort', () => request.abort(), { once: true });
    request.send(payload);
  });
}

export const api = new ApiClient();
