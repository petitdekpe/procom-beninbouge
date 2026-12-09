// Annonces payantes : liste, validation et annonce de la rédaction.
import { api, ApiException, OfflineException, messageOf } from '../api.js';
import { emit } from '../bus.js';
import { absolute } from '../config.js';
import { articleBody, asHtml, formatDate, formatNumber, h, newClientId, textOf } from '../dom.js';
import { icon } from '../icons.js';
import { pickPhoto } from '../images.js';
import { back, memo, push } from '../router.js';
import { askReason, badge, button, confirmDialog, emptyState, figures, filterPills, initialsAvatar, labeledField, loader, pageHeader, pullToRefresh, runAction, siteImage, toast } from '../ui.js';
import { createRichEditor, richToolbar } from './rich-editor.js';

const TABS = { review: 'À valider', online: 'En ligne', expired: 'Expirées', rejected: 'Refusées', unpaid: 'Non payées' };

export function announcementList() {
  let tab = 'review';
  const list = loader({
    load: async () => {
      const data = await api.get(`/announcements?tab=${tab}`);
      memo.set('announcement:categories', data.categories);

      return data;
    },
    render: (data) => {
      if (data.items.length === 0) return emptyState('Aucune annonce dans cette liste.', 'campaign');

      return h('div', null, data.items.map((a) => h('button', { class: 'announcement-row', type: 'button', onClick: () => push(`/announcement/${a.id}`) },
        initialsAvatar(a.organization, 48),
        h('span', { class: 'list-row-text' },
          h('strong', null, a.title),
          h('span', { class: 'muted small-text' }, `${a.organization} · ${a.reference}`),
          h('span', { class: 'badges' }, badge(a.statusLabel), a.reviewOverdue ? badge('Délai de 48 h dépassé', 'var(--tomato)') : null)))));
    },
  });

  const scroller = h('div', { class: 'scroll grow nav-space-small' },
    filterPills(TABS, tab, (value) => {
      tab = value;
      list.reload();
    }),
    list.el);
  pullToRefresh(scroller, () => list.reload());
  const fab = h('button', {
    class: 'fab', type: 'button',
    onClick: () => (memo.get('announcement:categories') ? push('/announcement/new') : toast('Attendez le chargement de la liste.')),
  }, icon('plus', 22), 'Annonce');

  return { el: h('div', { class: 'pane' }, scroller, fab), reload: () => list.reload(), destroy: () => list.destroy() };
}

export function announcementDetailView({ id }) {
  let busy = false;
  let detail = null;

  async function decide(a, approve) {
    let body;
    if (approve) {
      if (!(await confirmDialog('Approuver cette annonce ?', `Elle sera mise en ligne immédiatement pour ${a.durationDays} jours.`, 'Approuver'))) return;
    } else {
      const reason = await askReason('Refuser l’annonce', 'Motif, affiché à l’annonceur sur sa page de suivi');
      if (reason === null) return;
      body = { reason };
    }
    busy = true;
    await runAction(() => api.post(`/announcements/${id}/${approve ? 'approve' : 'reject'}`, body), { success: approve ? 'Annonce mise en ligne.' : 'Annonce refusée.' });
    emit('changed');
    // Relue dans tous les cas : la décision a pu passer malgré une réponse perdue.
    busy = false;
    await list.reload();
  }

  const line = (label, value) => (value === null || value === undefined || value === '' ? null
    : h('div', { class: 'detail-line' }, h('span', { class: 'muted' }, label), h('strong', null, String(value))));
  const link = (iconName, label, href) => h('a', { class: 'btn btn-text', href: absolute(href), target: '_blank', rel: 'noopener noreferrer' }, icon(iconName, 20), label);

  const list = loader({
    load: async () => (detail = (await api.get(`/announcements/${id}`)).announcement),
    render: (a) => {
      const stats = a.stats;
      const pending = a.status === 'pending_review';
      const rejectable = pending || a.status === 'approved';

      return h('div', { class: 'pad-x announcement-detail' },
        a.image ? siteImage(a.image, { className: 'detail-image' }) : null,
        h('h2', { class: 'detail-title' }, a.title),
        h('div', { class: 'badges' }, badge(a.statusLabel), a.reviewOverdue ? badge('Délai de 48 h dépassé', 'var(--tomato)') : null),
        h('div', { class: 'detail-lines' },
          line('Référence', a.reference), line('Annonceur', a.organization), line('Catégorie', a.categoryLabel), line('Lieu', a.location),
          a.deadline ? line('Date limite', formatDate(a.deadline, { time: false })) : null,
          line('Durée', `${a.durationDays} jours`),
          line('Options', [a.withHomeCard ? 'carte d’accueil' : null, a.withPopup ? 'pop-up' : null].filter(Boolean).join(', ')),
          line('Montant', a.byStaff ? 'Annonce de la rédaction (gratuite)' : `${formatNumber(a.amount)} ${a.currency}`),
          a.paidAt ? line('Payée le', formatDate(a.paidAt)) : null,
          pending && a.reviewDeadline ? line('À valider avant le', formatDate(a.reviewDeadline)) : null,
          a.startsAt ? line('En ligne', `du ${formatDate(a.startsAt)} au ${formatDate(a.endsAt)}`) : null,
          line('Motif du refus', a.rejectionReason), line('Contact', a.contactName), line('E-mail', a.contactEmail), line('Téléphone', a.contactPhone)),
        h('div', { class: 'card-box' }, articleBody(asHtml(a.description))),
        a.externalUrl ? link('link', a.externalUrl, a.externalUrl) : null,
        a.document ? link('document', 'Ouvrir le document joint', a.document) : null,
        a.publicPath ? link('external', 'Voir sur le site', a.publicPath) : null,
        stats
          ? h('div', null, h('h3', { class: 'card-title' }, 'Depuis le début'),
            figures([[formatNumber(stats.impressions), 'affichages'], [formatNumber(stats.clicks), 'clics'], [formatNumber(stats.views), 'vues de la page'], [formatNumber(stats.actions), 'contacts']], { large: true }))
          : null,
        h('div', { class: 'stack' },
          pending ? button('Approuver', { disabled: busy, onClick: () => decide(a, true) }) : null,
          rejectable ? button('Refuser', { variant: 'outline', disabled: busy, onClick: () => decide(a, false) }) : null));
    },
  });
  const scroller = h('div', { class: 'scroll' }, list.el);
  pullToRefresh(scroller, () => list.reload());

  return {
    el: h('div', { class: 'page-body' }, pageHeader('Annonce', { back }), scroller),
    onResume: () => list.reload(),
    destroy: () => list.destroy(),
  };
}

/** Annonce de la rédaction : gratuite et en ligne dès l'enregistrement. */
export function announcementFormView() {
  const categories = memo.get('announcement:categories') ?? [];
  const clientId = newClientId();
  let image = null;
  let imageUrl = null;
  let busy = false;
  let description = '';

  const errors = {};
  const fields = {};
  const input = (name, label, { required = false, type = 'text', value = '', inputmode } = {}) => {
    const el = h('input', { type, value, inputmode: inputmode ?? null, autocomplete: 'off', autocapitalize: type === 'email' || type === 'url' ? 'none' : 'sentences' });
    fields[name] = el;
    errors[name] = h('p', { class: 'field-error', hidden: true });

    return h('div', null, labeledField(label, el, { required }), errors[name]);
  };

  const category = h('select', null, h('option', { value: '' }, 'Choisir'), categories.map((c) => h('option', { value: c.value }, c.label)));
  errors.category = h('p', { class: 'field-error', hidden: true });
  const deadline = h('input', { type: 'date', min: new Date().toISOString().slice(0, 10) });
  const showContact = h('input', { type: 'checkbox', class: 'switch' });
  const homeCard = h('input', { type: 'checkbox', class: 'switch' });
  const popup = h('input', { type: 'checkbox', class: 'switch' });
  const editor = createRichEditor({ html: '', placeholder: 'Décrivez l’annonce…', onChange: (html) => { description = html; } });
  errors.description = h('p', { class: 'field-error', hidden: true });

  const photo = h('div');
  const paintPhoto = () => {
    if (imageUrl) URL.revokeObjectURL(imageUrl);
    imageUrl = image ? URL.createObjectURL(image) : null;
    photo.replaceChildren(imageUrl
      ? h('div', { class: 'photo-box' }, h('img', { class: 'photo-preview contain', src: imageUrl, alt: '' }), h('div', { class: 'photo-actions' }, button('Changer', { variant: 'text', small: true, onClick: pick })))
      : h('button', { class: 'dashed-box wide', type: 'button', onClick: pick }, icon('image', 32), h('strong', null, 'Choisir une image')));
  };
  async function pick() {
    const blob = await pickPhoto().catch((e) => toast(messageOf(e)));
    if (blob) {
      image = blob;
      paintPhoto();
    }
  }
  paintPhoto();

  const toggle = (label, el) => h('label', { class: 'switch-row' }, h('span', null, label), el);
  const submitButton = button('Publier', { type: 'submit' });

  const form = h('form', { class: 'pad-x form', novalidate: true },
    labeledField('Catégorie', category, { required: true }), errors.category,
    input('title', 'Titre', { required: true }),
    input('organization', 'Organisation ou annonceur', { required: true }),
    input('location', 'Lieu'),
    labeledField('Date limite (facultatif)', deadline),
    labeledField('Description (30 caractères au minimum)', h('div', { class: 'editor-card' }, editor.el), { required: true }),
    h('div', { class: 'editor-toolbar-inline' }),
    errors.description,
    labeledField('Image ou affiche (facultatif)', photo),
    input('externalUrl', 'Lien vers plus d’informations', { type: 'url' }),
    input('contactName', 'Nom du contact'),
    input('contactEmail', 'E-mail du contact', { type: 'email' }),
    input('contactPhone', 'Téléphone du contact', { type: 'tel' }),
    toggle('Afficher ces coordonnées', showContact),
    input('durationDays', 'Durée d’affichage (jours, 365 au plus)', { required: true, type: 'number', value: '30', inputmode: 'numeric' }),
    toggle('Carte sur la page d’accueil', homeCard),
    toggle('Pop-up sur la page d’accueil', popup),
    submitButton);

  editor.ready.then(() => {
    form.querySelector('.editor-toolbar-inline').append(richToolbar(editor));
  }).catch((e) => toast(messageOf(e)));

  const show = (name, message) => {
    if (!errors[name]) return;
    errors[name].textContent = message;
    errors[name].hidden = false;
  };

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (busy) return;
    for (const e of Object.values(errors)) e.hidden = true;
    const latest = editor.read();
    if (latest !== null) description = latest;

    let valid = true;
    const need = (name, ok, message = 'Champ obligatoire.') => {
      if (!ok) {
        show(name, message);
        valid = false;
      }
    };
    need('category', category.value !== '', 'Choisissez une catégorie.');
    need('title', fields.title.value.trim() !== '');
    need('organization', fields.organization.value.trim() !== '');
    need('durationDays', fields.durationDays.value.trim() !== '');
    if (!valid) return toast('Complétez les champs signalés.');
    if (textOf(description).trim() === '') return show('description', 'Rédigez la description.'), toast('Rédigez la description.');
    if (!(await confirmDialog('Publier cette annonce ?', 'Elle sera en ligne immédiatement.', 'Publier'))) return;

    const body = { clientId, category: category.value, description, showContact: showContact.checked, withHomeCard: homeCard.checked, withPopup: popup.checked };
    for (const [name, el] of Object.entries(fields)) body[name] = el.value.trim();
    body.durationDays = Number.parseInt(body.durationDays, 10);
    if (deadline.value) body.deadline = deadline.value;

    busy = true;
    submitButton.disabled = true;
    submitButton.textContent = 'Envoi…';
    try {
      const response = await api.send('POST', '/announcements', { body, file: image ? { field: 'imageFile', blob: image, filename: 'annonce.jpg' } : undefined });
      emit('changed');
      toast(response.status === 201 ? 'Annonce publiée.' : 'Cette annonce avait déjà été publiée lors de l’essai précédent. Vérifiez son contenu.');
      back();
    } catch (e) {
      if (e instanceof ApiException) {
        for (const [name, message] of Object.entries(e.body.fields ?? {})) show(name === 'imageFile' ? 'description' : name, message);
        toast(e.message);
      } else if (e instanceof OfflineException) {
        toast(`${e.message} La saisie reste à l’écran.`);
      } else {
        toast(messageOf(e));
      }
    } finally {
      busy = false;
      submitButton.disabled = false;
      submitButton.textContent = 'Publier';
    }
  });

  const leave = async () => {
    const touched = description !== '' || fields.title.value.trim() !== '';
    if (!touched || (await confirmDialog('Quitter sans publier ?', 'La saisie sera perdue.', 'Quitter', { danger: true }))) back();
  };

  return {
    el: h('div', { class: 'page-body' }, pageHeader('Nouvelle annonce', { back: leave }), h('div', { class: 'scroll' }, form)),
    destroy: () => {
      if (imageUrl) URL.revokeObjectURL(imageUrl);
      editor.destroy();
    },
  };
}
