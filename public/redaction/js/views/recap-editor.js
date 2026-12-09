// Nouveau récap : la vidéo en haut, la légende en dessous.
import { api, messageOf } from '../api.js';
import { emit } from '../bus.js';
import { MAX_FILE_BYTES } from '../config.js';
import { clear, formatSize, h, newClientId } from '../dom.js';
import { icon } from '../icons.js';
import { pickFile } from '../images.js';
import { back } from '../router.js';
import { articleOptions } from '../sync.js';
import { button, categoryChip, confirmDialog, fitToVisualViewport, labeledField, pill, roundButton, toast } from '../ui.js';

export function recapEditorView() {
  let file = null;
  let videoUrl = null;
  let categoryId = null;
  let busy = false;
  let progress = null;
  let clientId = newClientId(); // protège contre le double envoi quand la réponse se perd
  let options = null;
  let unfit = () => {};

  const el = h('div', { class: 'page-body recap-editor', 'data-theme': 'dark' });
  const stage = h('div', { class: 'recap-stage' });
  const form = h('div', { class: 'recap-form' });
  const title = h('input', { type: 'text', maxlength: '255', placeholder: 'Titre du récap', 'aria-label': 'Titre du récap', autocapitalize: 'sentences', enterkeyhint: 'next' });
  const text = h('textarea', { rows: '3', placeholder: 'Légende (facultatif)', 'aria-label': 'Légende', autocapitalize: 'sentences' });

  async function pick() {
    const picked = await pickFile('video/*');
    if (!picked) return;
    if (picked.size > MAX_FILE_BYTES) {
      toast(`Cette vidéo pèse ${formatSize(picked.size)} : le site accepte 50 Mo au plus.`);
      return;
    }
    if (videoUrl) URL.revokeObjectURL(videoUrl);
    file = picked;
    videoUrl = URL.createObjectURL(picked);
    clientId = newClientId();
    paintStage();
  }

  function paintStage() {
    clear(stage);
    if (!file) {
      stage.append(h('button', { class: 'dashed-box reel-drop', type: 'button', onClick: pick },
        icon('video', 40), h('strong', null, 'Choisir ou filmer une vidéo'), h('span', { class: 'muted small-text' }, 'Format vertical, 50 Mo au plus')));
      return;
    }
    stage.append(
      h('video', { class: 'recap-preview', src: videoUrl, playsinline: '', controls: '', muted: '', loop: '', preload: 'metadata' }),
      h('div', { class: 'recap-file' }, h('span', { class: 'muted small-text' }, `${file.name} · ${formatSize(file.size)}`), button('Changer', { variant: 'text', small: true, onClick: pick })));
  }

  function paintForm() {
    clear(form);
    form.append(
      labeledField('Titre', title, { required: true }),
      labeledField('Légende', text),
      options
        ? h('div', null, h('p', { class: 'field-label' }, 'Rubrique'),
          h('div', { class: 'chips' }, options.categories.map((c) => categoryChip(c.name, categoryId === c.id, () => {
            categoryId = categoryId === c.id ? null : c.id;
            paintForm();
          }))))
        : null,
      progress !== null
        ? h('div', { class: 'upload-progress', role: 'progressbar', 'aria-valuenow': String(Math.round(progress * 100)) },
          h('div', { class: 'upload-progress-bar', style: { width: `${progress * 100}%` } }),
          h('span', null, progress >= 1 ? 'Traitement par le site…' : `Envoi ${Math.round(progress * 100)} %`))
        : null,
      h('div', { class: 'recap-buttons' },
        button('Enregistrer en brouillon', { variant: 'outline', disabled: busy, onClick: () => submit(false) }),
        button('Publier', { disabled: busy, onClick: () => submit(true) })));
  }

  async function submit(publish) {
    if (!file || title.value.trim() === '') return toast('Il faut une vidéo et un titre.');
    if (publish && !(await confirmDialog('Publier ce récap ?', 'Il apparaîtra sur l’accueil du site.', 'Publier'))) return;
    busy = true;
    progress = 0;
    paintForm();
    try {
      await api.send('POST', '/recaps', {
        body: { clientId, title: title.value.trim(), text: text.value.trim(), categoryId, publish },
        file: { field: 'video', blob: file, filename: file.name },
        onProgress: (value) => {
          progress = value;
          paintProgress();
        },
      });
      emit('changed');
      toast(publish ? 'Récap publié.' : 'Récap enregistré en brouillon.');
      back();
    } catch (e) {
      toast(messageOf(e));
      busy = false;
      progress = null;
      paintForm();
    }
  }

  function paintProgress() {
    const bar = form.querySelector('.upload-progress-bar');
    if (!bar) return paintForm();
    bar.style.width = `${progress * 100}%`;
    form.querySelector('.upload-progress span').textContent = progress >= 1 ? 'Traitement par le site…' : `Envoi ${Math.round(progress * 100)} %`;
  }

  async function leave() {
    if ((file || title.value.trim() !== '') && !(await confirmDialog('Abandonner ce récap ?', 'Il n’est pas encore enregistré.', 'Abandonner', { danger: true }))) return;
    back();
  }

  el.append(
    h('header', { class: 'editor-header' }, roundButton({ icon: 'close', label: 'Fermer', onClick: leave }), h('div', { class: 'grow center' }, pill('Nouveau recap', 'var(--surface)', 'var(--ink)', { caps: false })), h('span', { class: 'spacer-44' })),
    h('div', { class: 'scroll' }, stage, form));
  paintStage();
  paintForm();
  unfit = fitToVisualViewport(el);
  articleOptions().then((data) => {
    options = data;
    paintForm();
  }).catch(() => {});

  return {
    el,
    destroy: () => {
      unfit();
      if (videoUrl) URL.revokeObjectURL(videoUrl);
    },
  };
}
