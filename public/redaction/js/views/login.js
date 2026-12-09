import { ApiException, OfflineException } from '../api.js';
import { h } from '../dom.js';
import { icon } from '../icons.js';
import { session } from '../session.js';
import { button, displayTitle, labeledField, notice } from '../ui.js';
import { canInstall, installSheet } from './install.js';

export function loginView() {
  const email = h('input', { type: 'email', inputmode: 'email', autocomplete: 'username', autocapitalize: 'none', autocorrect: 'off', spellcheck: 'false', enterkeyhint: 'next' });
  const password = h('input', { type: 'password', autocomplete: 'current-password', enterkeyhint: 'go' });
  const code = h('input', { type: 'text', inputmode: 'numeric', autocomplete: 'one-time-code', placeholder: 'Code à 6 chiffres ou code de secours', enterkeyhint: 'go' });
  const toggle = h('button', { class: 'field-toggle', type: 'button', 'aria-label': 'Afficher le mot de passe' }, icon('eye', 22));
  const message = h('div', { role: 'alert' });
  const codeSlot = h('div');
  const submitButton = button('Se connecter', { type: 'submit' });
  let needsCode = false;

  toggle.addEventListener('click', () => {
    const hidden = password.type === 'password';
    password.type = hidden ? 'text' : 'password';
    toggle.setAttribute('aria-label', hidden ? 'Masquer le mot de passe' : 'Afficher le mot de passe');
    toggle.replaceChildren(icon(hidden ? 'eyeOff' : 'eye', 22));
  });

  const errors = { email: h('p', { class: 'field-error', hidden: true }), password: h('p', { class: 'field-error', hidden: true }) };
  const show = (target, text) => {
    target.hidden = !text;
    target.textContent = text ?? '';
  };

  const form = h('form', { class: 'login-form', novalidate: true },
    labeledField('E-mail', email, { required: true }), errors.email,
    labeledField('Mot de passe', h('div', { class: 'field-with-toggle' }, password, toggle), { required: true }), errors.password,
    codeSlot, message, submitButton);

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    show(errors.email, email.value.trim() === '' ? 'Saisissez votre e-mail.' : null);
    show(errors.password, password.value === '' ? 'Saisissez votre mot de passe.' : null);
    message.replaceChildren();
    if (email.value.trim() === '' || password.value === '') return;

    submitButton.disabled = true;
    submitButton.replaceChildren(h('span', { class: 'spinner small' }));
    try {
      await session.login(email.value.trim(), password.value, needsCode ? code.value.trim() : undefined);
    } catch (e) {
      if (e instanceof ApiException && e.body.twoFactorRequired) {
        needsCode = true;
        codeSlot.replaceChildren(labeledField('Code de vérification', code, { required: true }));
        code.focus();
      }
      message.replaceChildren(notice(e instanceof ApiException || e instanceof OfflineException ? e.message : 'Connexion impossible pour le moment.', { error: true }));
    } finally {
      submitButton.disabled = false;
      submitButton.replaceChildren('Se connecter');
    }
  });

  return h('main', { class: 'login' },
    h('div', { class: 'login-inner' },
      h('div', { class: 'logo' },
        h('img', { class: 'logo-light', src: 'icons/logo-benin-bouge-noir.png', alt: 'Bénin Bouge', height: '46' }),
        h('img', { class: 'logo-dark', src: 'icons/logo-benin-bouge-blanc.png', alt: 'Bénin Bouge', height: '46' })),
      h('div', { class: 'login-title' },
        displayTitle('Bonjour,', { size: 50, tag: 'h1' }),
        displayTitle('la rédaction !', { size: 50, color: 'var(--accent)', tag: 'span' })),
      h('p', { class: 'login-lead' }, 'Écrivez, relisez et suivez la régie depuis votre téléphone.'),
      session.notice ? notice(session.notice) : null,
      form,
      h('p', { class: 'muted center' }, 'Utilisez vos identifiants de l’administration du site.'),
      canInstall() ? h('div', { class: 'center' }, button('Installer sur l’écran d’accueil', { variant: 'text', iconName: 'phone', onClick: installSheet })) : null));
}
