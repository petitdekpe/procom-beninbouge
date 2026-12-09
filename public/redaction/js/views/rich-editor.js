// L'éditeur du site (Quill), le même que celui du back-office : mêmes formats,
// donc le même HTML. La barre d'outils est dessinée par l'application.
import { h } from '../dom.js';
import { icon } from '../icons.js';
import { askText } from '../ui.js';

let loading = null;

function loadQuill() {
  if (window.Quill) return Promise.resolve();
  loading ??= new Promise((resolve, reject) => {
    const style = h('link', { rel: 'stylesheet', href: 'css/quill.snow.css' });
    const script = h('script', { src: 'js/vendor/quill.js' });
    script.onload = resolve;
    script.onerror = () => {
      loading = null;
      reject(new Error('L’éditeur n’a pas pu être chargé. Vérifiez votre connexion.'));
    };
    document.head.append(style, script);
  });

  return loading;
}

/**
 * Éditeur de texte riche. Seules les retouches de la personne comptent
 * (source « user »), pas la mise en forme au chargement.
 * Renvoie { el, ready, read, toggle, cycleHeader, insertImage, link, onFormats, destroy }.
 */
export function createRichEditor({ html = '', placeholder = 'Écrivez votre article…', onChange, onFocus }) {
  const container = h('div', { class: 'rich-editor' });
  const mount = h('div');
  container.append(mount);
  let quill = null;
  let dirty = false;
  let lastRange = null;
  let formatListener = () => {};

  const current = () => (quill.getText().trim() === '' && !quill.root.querySelector('img') ? '' : quill.root.innerHTML);
  const announceFormats = () => formatListener(lastRange ? quill.getFormat(lastRange) : {});

  const ready = loadQuill().then(() => {
    quill = new window.Quill(mount, { theme: 'snow', placeholder, modules: { toolbar: false } });
    quill.root.setAttribute('enterkeyhint', 'enter');
    quill.root.setAttribute('autocapitalize', 'sentences');
    if (html) quill.clipboard.dangerouslyPasteHTML(html, 'silent');
    quill.history.clear();

    quill.on('text-change', (delta, old, source) => {
      if (source !== 'user') return;
      dirty = true;
      onChange?.(current());
    });
    quill.on('selection-change', (range) => {
      if (!range) return;
      lastRange = range;
      announceFormats();
    });
    quill.root.addEventListener('focus', () => onFocus?.());
  });

  return {
    el: container,
    ready,
    /** Texte actuel, ou null s'il n'a pas été retouché. */
    read: () => (quill && dirty ? current() : null),
    onFormats: (fn) => { formatListener = fn; },
    toggle(name, value) {
      if (!quill) return;
      const range = quill.getSelection(true);
      const active = quill.getFormat(range)[name];
      const wanted = value === undefined ? true : value;
      quill.format(name, active === wanted ? false : wanted, 'user');
      lastRange = range;
      announceFormats();
    },
    /** Texte → titre → sous-titre → texte. */
    cycleHeader() {
      if (!quill) return;
      const range = quill.getSelection(true);
      const header = quill.getFormat(range).header;
      quill.format('header', !header ? 2 : header === 2 ? 3 : false, 'user');
      lastRange = range;
      announceFormats();
    },
    insertImage(dataUrl) {
      if (!quill) return;
      const range = quill.getSelection(true);
      quill.insertEmbed(range.index, 'image', dataUrl, 'user');
      quill.setSelection(range.index + 1, 0, 'user');
    },
    /** Met le texte sélectionné en lien, ou insère l'adresse. */
    link(url) {
      if (!quill) return;
      const range = lastRange ?? { index: Math.max(0, quill.getLength() - 1), length: 0 };
      if (range.length > 0) quill.formatText(range.index, range.length, 'link', url, 'user');
      else quill.insertText(range.index, url, 'link', url, 'user');
    },
    focus: () => quill?.focus(),
    destroy: () => { quill = null; },
  };
}

/**
 * Barre d'outils de l'éditeur : mêmes outils que l'application Android.
 * [onImage] ajoute le bouton image (absent quand le texte n'accepte pas d'image).
 */
export function richToolbar(editor, { onImage } = {}) {
  const tools = [];
  const tool = (name, label, active, action) => {
    const button = h('button', { class: 'tool', type: 'button', 'aria-label': label, title: label, onClick: action }, icon(name, 22));
    // Garde le clavier ouvert et la sélection : on touche l'outil, pas le texte.
    for (const type of ['pointerdown', 'mousedown']) button.addEventListener(type, (e) => e.preventDefault());
    tools.push({ button, active });

    return button;
  };

  const addLink = async () => {
    const url = await askText('Ajouter un lien', { placeholder: 'https://…', type: 'url', action: 'Ajouter' });
    if (!url) return;
    // Le serveur refuse les adresses « javascript: » et autres : on complète en https.
    editor.link(/^(https?:\/\/|mailto:|tel:|\/)/.test(url) ? url : `https://${url}`);
  };

  const bar = h('div', { class: 'tools' },
    tool('header', 'Titre ou texte', (f) => f.header != null, () => editor.cycleHeader()),
    tool('bold', 'Gras', (f) => f.bold === true, () => editor.toggle('bold')),
    tool('italic', 'Italique', (f) => f.italic === true, () => editor.toggle('italic')),
    tool('link', 'Lien', (f) => f.link != null, addLink),
    onImage ? tool('image', 'Image', () => false, onImage) : null,
    tool('list', 'Liste', (f) => f.list === 'bullet', () => editor.toggle('list', 'bullet')),
    tool('quote', 'Citation', (f) => f.blockquote === true, () => editor.toggle('blockquote')),
    tool('underline', 'Souligné', (f) => f.underline === true, () => editor.toggle('underline')));
  editor.onFormats((formats) => {
    for (const { button, active } of tools) button.classList.toggle('active', active(formats));
  });

  return bar;
}
