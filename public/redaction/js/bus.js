// Petit bus d'événements : « changed » (un contenu a changé, les listes se
// relisent), « drafts » (brouillons locaux), « session » (connexion), « waiting »
// (nombre d'éléments à traiter).
const listeners = new Map();

export function on(event, fn) {
  if (!listeners.has(event)) listeners.set(event, new Set());
  listeners.get(event).add(fn);
  return () => listeners.get(event)?.delete(fn);
}

export function emit(event, payload) {
  for (const fn of [...(listeners.get(event) ?? [])]) {
    try {
      fn(payload);
    } catch (e) {
      console.error(e);
    }
  }
}
