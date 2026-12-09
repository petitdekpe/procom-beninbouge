// Publicités du slider : liste, mise en pause et formulaire.
import { api, ApiException, OfflineException, messageOf } from '../api.js';
import { emit } from '../bus.js';
import { formatDate, formatNumber, h, newClientId, toLocalInput } from '../dom.js';
import { icon } from '../icons.js';
import { pickPhoto } from '../images.js';
import { back, memo, push } from '../router.js';
import { button, confirmDialog, emptyState, figures, filterPills, labeledField, loader, pageHeader, pullToRefresh, runAction, siteImage, toast } from '../ui.js';

const TABS = { live: 'En ligne', scheduled: 'Programmées', expired: 'Terminées', paused: 'En pause' };

export function bannerList() {
  let tab = 'live';
  const list = loader({
    load: async () => {
      const data = await api.get(`/banners?tab=${tab}`);
      for (const banner of data.items) memo.set(`banner:${banner.id}`, banner);

      return data;
    },
    render: (data, reload) => {
      if (data.items.length === 0) return emptyState('Aucune publicité dans cette liste.', 'campaign');

      return h('div', null, data.items.map((b) => h('article', { class: 'banner-card' },
        h('button', { class: 'banner-main', type: 'button', onClick: () => push(`/banner/${b.id}`) },
          h('div', { class: 'banner-image' }, siteImage(b.imageUrl, { alt: b.title })),
          h('span', { class: 'muted small-text' }, `${b.advertiser} · ${b.reference}`),
          h('strong', { class: 'banner-title' }, b.title),
          h('span', { class: 'muted small-text' }, `Du ${formatDate(b.startsAt, { time: false })} au ${formatDate(b.endsAt, { time: false })}`)),
        h('div', { class: 'banner-foot' },
          figures([[`${formatNumber(b.amount)} FCFA`, 'facturés'], [formatNumber(b.stats.impressions), 'affichages'], [formatNumber(b.stats.clicks), 'clics']]),
          h('input', {
            type: 'checkbox', class: 'switch', checked: b.enabled, 'aria-label': `Diffusion de « ${b.title} »`,
            onChange: async (event) => {
              const enabled = event.target.checked;
              event.target.checked = !enabled; // l'état réel vient du serveur
              if (!(await confirmDialog(enabled ? 'Reprendre la diffusion ?' : 'Mettre en pause ?', b.title, enabled ? 'Reprendre' : 'Mettre en pause'))) return;
              await runAction(() => api.post(`/banners/${b.id}/enabled`, { enabled }), { success: enabled ? 'Diffusion reprise.' : 'Publicité en pause.' });
              reload();
            },
          })))));
    },
  });

  const scroller = h('div', { class: 'scroll grow nav-space-small' },
    filterPills(TABS, tab, (value) => {
      tab = value;
      list.reload();
    }),
    list.el);
  pullToRefresh(scroller, () => list.reload());
  const fab = h('button', { class: 'fab', type: 'button', onClick: () => push('/banner/new') }, icon('plus', 22), 'Publicité');

  return { el: h('div', { class: 'pane' }, scroller, fab), reload: () => list.reload(), destroy: () => list.destroy() };
}

export function bannerFormView({ id }) {
  const isNew = id === 'new';
  const banner = isNew ? null : memo.get(`banner:${id}`);
  if (!isNew && !banner) {
    // Rechargement à froid : la liste n'a pas été lue, on revient à la régie.
    queueMicrotask(() => {
      toast('Ouvrez la publicité depuis la liste.');
      back();
    });
  }

  const clientId = newClientId();
  let image = null;
  let imageUrl = null;
  let startsAt = banner?.startsAt ? toLocalInput(new Date(banner.startsAt)) : '';
  let dirty = false;
  let busy = false;

  const fields = {};
  const errors = {};
  const text = (name, label, { required = false, type = 'text', help, inputmode, autocomplete } = {}) => {
    const input = h('input', { type, value: String(banner?.[name] ?? (name === 'durationDays' ? 30 : name === 'amount' ? 0 : '')), inputmode: inputmode ?? null, autocomplete: autocomplete ?? 'off', autocapitalize: type === 'email' || type === 'url' ? 'none' : 'sentences' });
    input.addEventListener('input', () => {
      dirty = true;
    });
    fields[name] = input;
    errors[name] = h('p', { class: 'field-error', hidden: true });

    return h('div', null, labeledField(label, input, { required, help }), errors[name]);
  };

  const preview = h('div', { class: 'photo-slot' });
  const paintImage = () => {
    if (imageUrl) URL.revokeObjectURL(imageUrl);
    imageUrl = image ? URL.createObjectURL(image) : null;
    const source = imageUrl ?? banner?.imageUrl;
    preview.replaceChildren(
      source
        ? h('div', { class: 'photo-box' }, h('img', { class: 'photo-preview wide', src: imageUrl ?? (banner.imageUrl.startsWith('/') ? location.origin + banner.imageUrl : banner.imageUrl), alt: '' }),
          h('div', { class: 'photo-actions' }, button('Changer', { variant: 'text', small: true, iconName: 'image', onClick: pick })))
        : h('button', { class: 'dashed-box wide', type: 'button', onClick: pick }, icon('image', 32), h('strong', null, 'Choisir une image')));
  };
  async function pick() {
    const blob = await pickPhoto().catch((e) => toast(messageOf(e)));
    if (!blob) return;
    image = blob;
    dirty = true;
    paintImage();
  }
  paintImage();

  const start = h('input', { type: 'datetime-local', value: startsAt });
  start.addEventListener('change', () => {
    startsAt = start.value;
    dirty = true;
  });
  const enabled = h('input', { type: 'checkbox', class: 'switch', checked: banner?.enabled ?? true });
  enabled.addEventListener('change', () => {
    dirty = true;
  });
  const submitButton = button('Enregistrer', { type: 'submit' });

  const form = h('form', { class: 'pad-x form', novalidate: true },
    labeledField('Image (format panoramique, 1600 × 500 de préférence)', preview, { required: isNew }),
    text('title', 'Titre', { required: true, help: 'Sert aussi de texte alternatif de l’image.' }),
    text('advertiser', 'Annonceur', { required: true }),
    text('linkUrl', 'Lien au clic (facultatif)', { type: 'url', help: 'https://… ou /article/mon-article. Vide : image non cliquable.' }),
    labeledField('Début de la diffusion', start, { help: 'Vide : dès l’enregistrement.' }),
    text('durationDays', 'Durée (jours)', { required: true, type: 'number', inputmode: 'numeric' }),
    text('amount', 'Montant facturé (FCFA)', { required: true, type: 'number', inputmode: 'numeric', help: 'À titre de suivi : le paiement se fait hors du site.' }),
    text('contactName', 'Contact chez l’annonceur'),
    text('contactEmail', 'E-mail du contact', { type: 'email' }),
    text('contactPhone', 'Téléphone du contact', { type: 'tel' }),
    h('label', { class: 'switch-row' }, h('span', null, h('strong', null, 'Active'), h('br'), h('span', { class: 'muted small-text' }, 'Désactiver pour mettre en pause')), enabled),
    submitButton);

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (busy) return;
    for (const e of Object.values(errors)) e.hidden = true;
    let valid = true;
    for (const name of ['title', 'advertiser', 'durationDays', 'amount']) {
      if (fields[name].value.trim() === '') {
        errors[name].textContent = 'Champ obligatoire.';
        errors[name].hidden = false;
        valid = false;
      }
    }
    if (!valid) return toast('Complétez les champs signalés.');
    if (isNew && !image) return toast('Ajoutez l’image de la publicité.');

    const values = {};
    for (const [name, input] of Object.entries(fields)) values[name] = input.value.trim();
    values.durationDays = Number.parseInt(values.durationDays, 10);
    values.amount = Number.parseInt(values.amount, 10);
    values.enabled = enabled.checked;
    if (startsAt) values.startsAt = new Date(startsAt).toISOString();
    const file = image ? { field: 'imageFile', blob: image, filename: 'publicite.jpg' } : undefined;

    busy = true;
    submitButton.disabled = true;
    submitButton.textContent = 'Envoi…';
    try {
      if (isNew) {
        const response = await api.send('POST', '/banners', { body: { ...values, clientId }, file });
        // 200 : un essai précédent avait déjà créé la publicité ; on y reporte la saisie actuelle.
        if (response.status === 200) await api.send('POST', `/banners/${response.data.banner.id}`, { body: values, file });
      } else {
        await api.send('POST', `/banners/${banner.id}`, { body: values, file });
      }
      dirty = false;
      emit('changed');
      toast('Publicité enregistrée.');
      back();
    } catch (e) {
      if (e instanceof ApiException) {
        for (const [name, message] of Object.entries(e.body.fields ?? {})) {
          if (errors[name]) {
            errors[name].textContent = message;
            errors[name].hidden = false;
          }
        }
        toast(e.message);
      } else if (e instanceof OfflineException) {
        toast(`${e.message} La saisie reste à l’écran.`);
      } else {
        toast(messageOf(e));
      }
    } finally {
      busy = false;
      submitButton.disabled = false;
      submitButton.textContent = 'Enregistrer';
    }
  });

  const leave = async () => {
    if (!dirty || (await confirmDialog('Quitter sans enregistrer ?', 'La saisie sera perdue.', 'Quitter', { danger: true }))) {
      dirty = false;
      back();
    }
  };

  return {
    el: h('div', { class: 'page-body' }, pageHeader(isNew ? 'Nouvelle publicité' : banner?.reference ?? 'Publicité', { back: leave }), h('div', { class: 'scroll' }, form)),
    destroy: () => {
      if (imageUrl) URL.revokeObjectURL(imageUrl);
    },
  };
}
