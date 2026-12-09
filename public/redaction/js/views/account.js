// Le profil : raccourcis vers ce qui n'a pas d'onglet, puis le compte.
import { api } from '../api.js';
import { VERSION } from '../config.js';
import { formatDate, h } from '../dom.js';
import { icon } from '../icons.js';
import { push } from '../router.js';
import { isStandalone, session } from '../session.js';
import { badge, button, confirmDialog, displayTitle, initialsAvatar, isDark, loader, notice, runAction, sectionTitle, toast, toggleTheme } from '../ui.js';
import { drafts } from '../store.js';
import { on } from '../bus.js';
import { canInstall, installSheet } from './install.js';

/** Met à jour la pastille de l'icône (iOS 16.4+, application installée, notifications autorisées). */
export function updateAppBadge(count) {
  try {
    if (!('setAppBadge' in navigator)) return;
    if (count > 0) navigator.setAppBadge(count).catch(() => {});
    else navigator.clearAppBadge().catch(() => {});
  } catch {
    // Pas de pastille sur cet appareil.
  }
}

export function accountView({ getWaiting, onInbox }) {
  const user = session.user;
  const root = h('div', { class: 'scroll nav-space' });
  const stops = [];

  const shortcut = (iconName, label, onClick, trailing) => h('button', { class: 'shortcut', type: 'button', onClick },
    icon(iconName, 24), h('span', { class: 'shortcut-label' }, label), trailing ?? icon('chevron', 22));

  async function logout() {
    const pending = await drafts.list(user.id);
    const message = pending.length === 0
      ? 'Il faudra vous reconnecter.'
      : `${pending.length} brouillon(s) pas encore envoyé(s) resteront sur cet iPhone, pour ce compte seulement.`;
    if (await confirmDialog('Se déconnecter ?', message, 'Se déconnecter')) await session.logout();
  }

  async function checkUpdate() {
    const registration = await navigator.serviceWorker?.getRegistration();
    if (!registration) return toast('Aucune nouvelle version trouvée.');
    await registration.update().catch(() => {});
    if (registration.waiting) {
      registration.waiting.postMessage('skip-waiting');
      toast('Nouvelle version installée. Redémarrage…');
      setTimeout(() => location.reload(), 600);
    } else {
      toast('Vous avez la dernière version.');
    }
  }

  async function enableBadge() {
    if (!('Notification' in window)) return toast('Cet appareil ne propose pas la pastille sur l’icône.');
    const result = await Notification.requestPermission();
    if (result === 'granted') {
      updateAppBadge(getWaiting());
      toast('Pastille activée : elle suit le nombre d’éléments à traiter.');
    } else {
      toast('Autorisation refusée. Vous pouvez la modifier dans Réglages › Notifications.');
    }
  }

  const devices = loader({
    load: async () => (await api.get('/devices')).items,
    render: (items, reload) => h('div', null, items.map((device) => h('div', { class: 'device' },
      h('span', { class: 'device-icon' }, icon('phone', 22)),
      h('span', { class: 'list-row-text' },
        h('strong', { class: 'clamp', style: { '--lines': '2' } }, device.name),
        h('span', { class: 'muted small-text' }, device.current ? 'Cet appareil' : `Dernière activité : ${formatDate(device.lastUsedAt)}`)),
      device.current ? null : button('Retirer', {
        variant: 'outline', small: true,
        onClick: async () => {
          if (!(await confirmDialog('Retirer cet appareil ?', 'Il devra se reconnecter.', 'Retirer'))) return;
          await runAction(() => api.post(`/devices/${device.id}/revoke`), { success: 'Appareil retiré.' });
          reload();
        },
      })))),
  });

  const themeSwitch = h('input', { type: 'checkbox', class: 'switch', checked: isDark() });
  themeSwitch.addEventListener('change', () => toggleTheme());
  const themeRow = h('label', { class: 'shortcut' }, icon(isDark() ? 'moon' : 'sun', 24), h('span', { class: 'shortcut-label' }, 'Mode sombre'), themeSwitch);
  stops.push(on('theme', () => {
    themeSwitch.checked = isDark();
    themeRow.querySelector('.icon').replaceWith(icon(isDark() ? 'moon' : 'sun', 24));
  }));

  const waitingBadge = h('span');
  const refreshWaiting = () => {
    const count = getWaiting();
    waitingBadge.replaceChildren(count === 0 ? icon('chevron', 22) : badge(String(count), 'var(--tomato)'));
  };
  refreshWaiting();
  stops.push(on('waiting', refreshWaiting));

  root.append(
    h('header', { class: 'page-header' }, h('div', { class: 'page-header-row' }, h('div', { class: 'page-header-title' }, displayTitle('Profil')))),
    h('div', { class: 'profile-head' },
      initialsAvatar(user.displayName, 96),
      h('h2', { class: 'profile-name' }, user.displayName),
      h('p', { class: 'muted' }, user.email)),
    h('div', { class: 'shortcuts' },
      shortcut('heart', 'À traiter', onInbox, waitingBadge),
      session.canBrowseArticles ? shortcut('article', 'Tous les articles', () => push('/articles')) : null,
      session.canSeeRegie ? shortcut('campaign', 'Régie', () => push('/regie')) : null,
      themeRow),
    h('div', { class: 'pad-x row-buttons' },
      button('Mettre à jour', { onClick: checkUpdate }),
      button('Se déconnecter', { variant: 'outline', onClick: logout })),
    h('p', { class: 'muted small-text center' }, `Version ${VERSION} · ${location.host}`),
    h('div', { class: 'pad-x stack' },
      canInstall() ? button('Installer sur l’écran d’accueil', { variant: 'text', iconName: 'phone', onClick: installSheet }) : null,
      isStandalone() && 'setAppBadge' in navigator && 'Notification' in window && Notification.permission !== 'granted'
        ? h('div', null,
          notice('La pastille sur l’icône indique ce qui attend la rédaction. Elle se met à jour quand l’application est ouverte.', { iconName: 'bell' }),
          button('Activer la pastille de l’icône', { variant: 'text', onClick: enableBadge }))
        : null),
    sectionTitle('Appareils connectés', 'Retirez ici un téléphone perdu ou qui n’est plus le vôtre.'),
    devices.el);

  return {
    el: root,
    refresh: () => devices.reload(),
    destroy: () => {
      stops.forEach((stop) => stop());
      devices.destroy();
    },
  };
}
