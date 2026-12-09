// L'application est servie par le site lui-même : l'API est sur la même origine.
export const BASE_URL = location.origin;
export const API_URL = '/api/mobile/v1';
export const VERSION = '1.0.0';

/** Les images du site sont enregistrées en chemins relatifs (/uploads/…). */
export function absolute(url) {
  return typeof url === 'string' && url.startsWith('/') ? BASE_URL + url : url;
}

/** Limite du site pour les vidéos et les documents (la même qu'à l'administration). */
export const MAX_FILE_BYTES = 50 * 1024 * 1024;

export const DOCUMENT_EXTENSIONS = '.pdf,.doc,.docx,.odt,.rtf,.xls,.xlsx,.ods,.csv,.ppt,.pptx,.odp,.txt,.zip,.jpg,.jpeg,.png,.gif,.webp';
