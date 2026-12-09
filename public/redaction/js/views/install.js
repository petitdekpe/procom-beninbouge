// Installer l'application sur l'écran d'accueil de l'iPhone.
import { h } from '../dom.js';
import { icon } from '../icons.js';
import { isStandalone } from '../session.js';
import { button, displayTitle, sheet } from '../ui.js';

let deferredPrompt = null;
window.addEventListener('beforeinstallprompt', (event) => {
  event.preventDefault();
  deferredPrompt = event;
});

export const isIos = () => /iPhone|iPad|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);

/** Vrai quand l'application tourne dans le navigateur, donc installable. */
export const canInstall = () => !isStandalone();

function step(number, ...content) {
  return h('li', { class: 'install-step' }, h('span', { class: 'install-number' }, String(number)), h('span', { class: 'install-text' }, content));
}

export function installSheet() {
  return sheet((close) => {
    const body = [];
    if (deferredPrompt) {
      body.push(
        h('p', null, 'Ajoutez BB Rédaction à votre écran d’accueil pour l’ouvrir comme une application, en plein écran.'),
        button('Installer', { onClick: async () => {
          const prompt = deferredPrompt;
          deferredPrompt = null;
          close();
          await prompt.prompt();
        } }));
    } else if (isIos()) {
      body.push(
        h('p', null, 'Sur iPhone, l’installation se fait depuis Safari, en quatre gestes :'),
        h('ol', { class: 'install-steps' },
          step(1, 'Ouvrez cette page dans ', h('strong', null, 'Safari'), '.'),
          step(2, 'Touchez le bouton ', h('strong', null, 'Partager'), ' ', h('span', { class: 'install-glyph' }, icon('share', 20)), ' en bas de l’écran.'),
          step(3, 'Faites défiler et touchez ', h('strong', null, '« Sur l’écran d’accueil »'), '.'),
          step(4, 'Touchez ', h('strong', null, 'Ajouter'), ', puis ouvrez BB Rédaction depuis l’icône créée.')),
        h('p', { class: 'muted small-text' }, 'iOS 16.4 ou plus récent est conseillé. Une fois installée, l’application s’ouvre sans la barre de Safari et garde vos brouillons sur l’appareil.'));
    } else {
      body.push(
        h('p', null, 'Ouvrez le menu de votre navigateur, puis touchez « Installer l’application » ou « Ajouter à l’écran d’accueil ».'));
    }

    return h('div', { class: 'install' }, displayTitle('Installer l’application', { size: 22, tag: 'h2' }), body);
  });
}
