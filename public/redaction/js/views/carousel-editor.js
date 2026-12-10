// Nouveau carrousel : les images en haut (dans l'ordre), la légende en dessous.
import { api, messageOf } from '../api.js';
import { emit } from '../bus.js';
import { clear, h, newClientId } from '../dom.js';
import { icon } from '../icons.js';
import { compressImage, pickFiles } from '../images.js';
import { back } from '../router.js';
import { articleOptions } from '../sync.js';
import { button, categoryChip, confirmDialog, fitToVisualViewport, labeledField, pill, roundButton, spinner, toast } from '../ui.js';

const MIN_SLIDES = 2;
const MAX_SLIDES = 20;
const FORMATS = [
  ['portrait', 'Portrait 4:5', '4 / 5'],
  ['square', 'Carré 1:1', '1 / 1'],
  ['landscape', 'Paysage', '1.91 / 1'],
];

export function carouselEditorView() {
  const slides = []; // { blob, url } : images déjà allégées, dans l'ordre d'affichage
  let format = 'portrait';
  let categoryId = null;
  let busy = false;
  let preparing = false;
  let progress = null;
  let clientId = newClientId(); // protège contre le double envoi quand la réponse se perd
  let options = null;
  let unfit = () => {};

  const el = h('div', { class: 'page-body recap-editor', 'data-theme': 'dark' });
  const stage = h('div', { class: 'recap-stage' });
  const form = h('div', { class: 'recap-form' });
  const title = h('input', { type: 'text', maxlength: '255', placeholder: 'Titre du carrousel', 'aria-label': 'Titre du carrousel', autocapitalize: 'sentences', enterkeyhint: 'next' });
  const text = h('textarea', { rows: '3', placeholder: 'Légende (facultatif)', 'aria-label': 'Légende', autocapitalize: 'sentences' });

  async function add() {
    const room = MAX_SLIDES - slides.length;
    if (room <= 0) return toast(`Un carrousel compte ${MAX_SLIDES} images au plus.`);
    const picked = await pickFiles('image/*');
    if (picked.length === 0) return;
    if (picked.length > room) toast(`Seules les ${room} premières images sont gardées (${MAX_SLIDES} au plus).`);

    preparing = true;
    paintStage();
    try {
      // Allégées une à une : plusieurs photos de téléphone d'un coup saturent la mémoire.
      for (const file of picked.slice(0, room)) {
        const blob = await compressImage(file);
        slides.push({ blob, url: URL.createObjectURL(blob) });
      }
      clientId = newClientId();
    } catch (e) {
      toast(messageOf(e));
    }
    preparing = false;
    paintStage();
    paintForm();
  }

  function move(index, delta) {
    const target = index + delta;
    if (target < 0 || target >= slides.length) return;
    [slides[index], slides[target]] = [slides[target], slides[index]];
    clientId = newClientId();
    paintStage();
  }

  function remove(index) {
    URL.revokeObjectURL(slides[index].url);
    slides.splice(index, 1);
    clientId = newClientId();
    paintStage();
    paintForm();
  }

  function paintStage() {
    clear(stage);
    const ratio = FORMATS.find(([value]) => value === format)[2];
    stage.style.setProperty('--slide-ratio', ratio);

    if (slides.length > 0) {
      stage.append(h('ol', { class: 'slide-grid' }, slides.map((slide, i) => h('li', { class: 'slide-tile' },
        h('img', { src: slide.url, alt: `Image ${i + 1}` }),
        h('span', { class: 'slide-rank' }, String(i + 1)),
        h('div', { class: 'slide-tools' },
          roundButton({ icon: 'back', label: 'Avancer', size: 32, background: 'rgba(0,0,0,.6)', disabled: i === 0 || busy, onClick: () => move(i, -1) }),
          roundButton({ icon: 'chevron', label: 'Reculer', size: 32, background: 'rgba(0,0,0,.6)', disabled: i === slides.length - 1 || busy, onClick: () => move(i, 1) }),
          roundButton({ icon: 'close', label: 'Retirer', size: 32, background: 'rgba(0,0,0,.6)', disabled: busy, onClick: () => remove(i) }))))));
    }

    if (preparing) {
      stage.append(h('div', { class: 'center-pad' }, spinner()));
    } else if (slides.length < MAX_SLIDES) {
      stage.append(h('button', { class: 'dashed-box carousel-drop', type: 'button', disabled: busy, onClick: add },
        icon('image', 36),
        h('strong', null, slides.length === 0 ? 'Choisir les images' : 'Ajouter des images'),
        h('span', { class: 'muted small-text' }, `${MIN_SLIDES} à ${MAX_SLIDES} images, dans l'ordre voulu`)));
    }
  }

  function paintForm() {
    clear(form);
    form.append(
      labeledField('Titre', title, { required: true }),
      labeledField('Légende', text),
      h('div', null, h('p', { class: 'field-label' }, 'Format des images'),
        h('div', { class: 'chips' }, FORMATS.map(([value, label]) => h('button', {
          class: 'chip' + (format === value ? ' selected' : ''), type: 'button', 'aria-pressed': String(format === value),
          onClick: () => {
            format = value;
            paintStage();
            paintForm();
          },
        }, label)))),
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
        button('Enregistrer en brouillon', { variant: 'outline', disabled: busy || preparing, onClick: () => submit(false) }),
        button('Publier', { disabled: busy || preparing, onClick: () => submit(true) })));
  }

  async function submit(publish) {
    if (slides.length < MIN_SLIDES) return toast(`Il faut au moins ${MIN_SLIDES} images.`);
    if (title.value.trim() === '') return toast('Il faut un titre.');
    if (publish && !(await confirmDialog('Publier ce carrousel ?', 'Il apparaîtra sur l’accueil du site.', 'Publier'))) return;
    busy = true;
    progress = 0;
    paintStage();
    paintForm();
    try {
      await api.send('POST', '/carousels', {
        body: { clientId, title: title.value.trim(), text: text.value.trim(), categoryId, format, publish },
        files: slides.map((slide, i) => ({ field: 'images[]', blob: slide.blob, filename: `image-${i + 1}.jpg` })),
        onProgress: (value) => {
          progress = value;
          paintProgress();
        },
      });
      emit('changed');
      toast(publish ? 'Carrousel publié.' : 'Carrousel enregistré en brouillon.');
      back();
    } catch (e) {
      toast(messageOf(e));
      busy = false;
      progress = null;
      paintStage();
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
    if ((slides.length > 0 || title.value.trim() !== '') && !(await confirmDialog('Abandonner ce carrousel ?', 'Il n’est pas encore enregistré.', 'Abandonner', { danger: true }))) return;
    back();
  }

  el.append(
    h('header', { class: 'editor-header' }, roundButton({ icon: 'close', label: 'Fermer', onClick: leave }), h('div', { class: 'grow center' }, pill('Nouveau carrousel', 'var(--surface)', 'var(--ink)', { caps: false })), h('span', { class: 'spacer-44' })),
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
      slides.forEach((slide) => URL.revokeObjectURL(slide.url));
    },
  };
}
