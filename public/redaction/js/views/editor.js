// Rédaction. Chaque changement est aussitôt gardé sur l'iPhone ; le bouton
// jaune transmet l'article au site, maintenant ou au retour du réseau.
import { api, messageOf } from '../api.js';
import { emit } from '../bus.js';
import { ARTICLE_STATUS, articleBody, categoryColors, clear, debounce, formatDate, h, imagesIn } from '../dom.js';
import { icon } from '../icons.js';
import { blobToDataUrl, pickPhoto } from '../images.js';
import { back, memo, push, replace } from '../router.js';
import { session } from '../session.js';
import { createDraft, drafts, isBlank } from '../store.js';
import { articleOptions, send } from '../sync.js';
import { button, confirmDialog, displayTitle, fitToVisualViewport, labeledField, menuSheet, notice, roundButton, sheet, spinner, toast } from '../ui.js';
import { pickDocument } from './documents.js';
import { createRichEditor, richToolbar } from './rich-editor.js';

/** Ouvre l'éditeur sur [draft] (un nouvel article si rien n'est donné). */
export function openEditor(draft) {
  const target = draft ?? createDraft({ userId: session.user.id });
  memo.set(`draft:${target.id}`, target);
  push(`/edit/${target.id}`);
}

function previewSheet(title, html, subtitle) {
  return sheet(() => h('div', { class: 'preview' },
    subtitle ? h('p', { class: 'muted small-text' }, subtitle) : null,
    displayTitle(title === '' ? 'Sans titre' : title, { size: 28, tag: 'h2' }),
    articleBody(html, { allowData: true })));
}

export function editorView({ draftId }) {
  const el = h('div', { class: 'page-body editor' }, h('div', { class: 'center-pad grow' }, spinner()));
  let draft = null;
  let editor = null;
  let options = null;
  let optionsError = null;
  let modified = false;
  let busy = false;
  let closed = false;
  let unfit = () => {};
  let coverUrl = null; // aperçu d'une couverture pas encore envoyée
  const userId = session.user.id;

  const persist = async () => {
    if (closed || !modified || (isBlank(draft) && draft.documents.length === 0)) return;
    await drafts.save(draft);
  };
  const changed = debounce(() => {
    modified = true;
    persist();
  }, 600);
  const touch = () => {
    modified = true;
    changed();
  };

  /** Récupère les dernières frappes de l'éditeur puis enregistre. */
  const flush = async () => {
    if (closed) return;
    const html = editor?.read();
    if (html !== null && html !== undefined && html !== draft.content) {
      draft.content = html;
      draft.contentDirty = true;
      modified = true;
    }
    changed.cancel();
    await persist();
  };

  async function leave() {
    try {
      await flush();
    } catch {
      if (!(await confirmDialog('Enregistrement impossible', 'Le brouillon n’a pas pu être gardé sur l’iPhone. Quitter quand même ?', 'Quitter', { danger: true }))) return;
    }
    closed = true;
    back();
  }

  /** Ce que le bouton jaune fera après l'enregistrement. */
  const finalAction = () => (draft.status !== 'draft' ? null : session.user?.admin ? 'publish' : 'submit');

  async function submit(action) {
    busy = true;
    paintHeader();
    try {
      await flush();
      if (draft.title.trim() === '' || draft.content === '' || draft.categoryId === null) {
        toast('Il faut un titre, un texte et une rubrique.');
        return;
      }
      if (action && !(await confirmDialog(action === 'publish' ? 'Publier maintenant ?' : 'Soumettre pour relecture ?', `« ${draft.title.trim()} »`, action === 'publish' ? 'Publier' : 'Soumettre'))) return;

      await drafts.save(draft);
      const isNew = draft.serverId === null;
      const result = await send(draft.id);
      const current = await drafts.load(userId, draft.id);

      if (result.article) {
        closed = true;
        const article = result.article;
        let message = 'Article enregistré sur le site.';
        if (action) {
          try {
            await api.post(`/articles/${article.id}/actions/${action}`, { version: article.version });
            message = action === 'publish' ? 'Article publié.' : 'Article soumis pour relecture.';
          } catch (e) {
            message = `Enregistré en brouillon, mais pas ${action === 'publish' ? 'publié' : 'soumis'} : ${messageOf(e)}`;
          }
        }
        emit('changed');
        toast(message);
        if (isNew) replace(`/article/${article.id}`);
        else back();
        return;
      }

      toast(result.message ?? 'Envoi impossible.');
      if (current?.state === 'queued') {
        closed = true;
        back();
      } else if (current) {
        // Les photos déjà envoyées et l'identifiant du site sont à conserver.
        Object.assign(draft, {
          serverId: current.serverId, baseVersion: current.baseVersion, content: current.content, coverImage: current.coverImage,
          coverBlob: current.coverBlob, contentDirty: current.contentDirty, coverDirty: current.coverDirty,
          documentsDirty: current.documentsDirty, state: current.state, message: current.message,
        });
        paintForm();
      }
    } finally {
      busy = false;
      if (!closed) paintHeader();
    }
  }

  async function discard() {
    const text = draft.serverId === null
      ? 'Le texte et les photos gardés sur cet iPhone seront perdus.'
      : 'Vos modifications non envoyées seront perdues. L’article du site ne change pas.';
    if (!(await confirmDialog('Supprimer ce brouillon ?', text, 'Supprimer', { danger: true }))) return;
    closed = true;
    changed.cancel();
    await drafts.remove(draft);
    emit('drafts');
    back();
  }

  async function showServerVersion() {
    try {
      const { article } = await api.get(`/articles/${draft.serverId}`);
      previewSheet(article.title, article.content, `Version du site, ${ARTICLE_STATUS[article.status] ?? article.status}, modifiée le ${formatDate(article.updatedAt)}`);
    } catch (e) {
      toast(messageOf(e));
    }
  }

  async function overwrite() {
    if (!(await confirmDialog('Remplacer la version du site ?', 'Les changements faits sur le site entre-temps seront remplacés par les vôtres.', 'Remplacer', { danger: true }))) return;
    try {
      const { article } = await api.get(`/articles/${draft.serverId}`);
      if (!article.canEdit) return toast('L’article a changé d’étape : vous ne pouvez plus le modifier.');
      draft.baseVersion = article.version;
      draft.state = 'editing';
      draft.message = null;
    } catch (e) {
      return toast(messageOf(e));
    }
    await submit(null);
  }

  async function pickCover() {
    const blob = await pickPhoto().catch((e) => toast(messageOf(e)));
    if (!blob) return;
    draft.coverBlob = blob;
    draft.coverDirty = true;
    touch();
    await persist();
    paintForm();
  }

  function removeCover() {
    draft.coverBlob = null;
    draft.coverImage = null;
    draft.coverDirty = true;
    touch();
    paintForm();
  }

  async function addInlineImage() {
    const blob = await pickPhoto().catch((e) => toast(messageOf(e)));
    if (!blob) return;
    editor.insertImage(await blobToDataUrl(blob));
  }

  async function attach() {
    const document = await pickDocument();
    if (!document || draft.documents.some((d) => d.id === document.id)) return;
    draft.documents.push(document);
    draft.documentsDirty = true;
    touch();
    paintForm();
  }

  // ---- Affichage -------------------------------------------------------------

  const headerSlot = h('div');
  const formSlot = h('div', { class: 'scroll' });
  const toolbarSlot = h('div');

  function paintHeader() {
    const action = finalAction();
    clear(headerSlot);
    headerSlot.append(h('header', { class: 'editor-header' },
      roundButton({ icon: 'close', label: 'Fermer', disabled: busy, onClick: leave }),
      h('div', { class: 'grow' }, displayTitle(draft.serverId === null ? 'Nouvel article' : 'Modifier', { size: 24, tag: 'h1' })),
      roundButton({
        icon: 'more', label: 'Options', disabled: busy,
        onClick: () => menuSheet([action ? { label: 'Enregistrer en brouillon', onClick: () => submit(null) } : null, { label: 'Supprimer ce brouillon', danger: true, onClick: discard }]),
      }),
      button(busy ? '…' : action === 'publish' ? 'Publier' : action === 'submit' ? 'Soumettre' : 'Enregistrer', { small: true, disabled: busy, onClick: () => submit(action) })));
  }

  function categoriesBlock() {
    if (optionsError) {
      return h('div', null, notice('Rubriques indisponibles hors connexion pour l’instant.', { error: true, iconName: 'cloudOff' }),
        button('Réessayer', { variant: 'text', onClick: loadOptions }));
    }
    if (!options) return h('div', { class: 'center-pad' }, spinner(true));

    const canPublish = session.can('articles.publish');
    const chips = options.categories.map((c) => {
      const selected = draft.categoryId === c.id;
      const [background, foreground] = categoryColors(c.name);

      return h('button', {
        class: 'chip caps' + (selected ? ' selected' : ''), type: 'button', 'aria-pressed': String(selected),
        style: selected ? { background, color: foreground } : {},
        onClick: () => {
          draft.categoryId = c.id;
          touch();
          paintForm();
        },
      }, c.name);
    });

    const toggle = (label, key) => h('label', { class: 'switch-row' },
      h('span', null, label),
      h('input', { type: 'checkbox', class: 'switch', checked: draft[key], onChange: (e) => {
        draft[key] = e.target.checked;
        touch();
      } }));

    return h('div', null,
      h('p', { class: 'field-label' }, 'Rubrique'),
      h('div', { class: 'chips' }, chips),
      options.tags.length > 0 || canPublish
        ? h('details', { class: 'more' },
          h('summary', null, 'Plus d’options'),
          options.tags.length > 0
            ? h('div', { class: 'chips' }, options.tags.map((tag) => h('button', {
              class: 'chip' + (draft.tagIds.includes(tag.id) ? ' selected' : ''), type: 'button', 'aria-pressed': String(draft.tagIds.includes(tag.id)),
              onClick: (e) => {
                draft.tagIds = draft.tagIds.includes(tag.id) ? draft.tagIds.filter((id) => id !== tag.id) : [...draft.tagIds, tag.id];
                e.currentTarget.classList.toggle('selected');
                e.currentTarget.setAttribute('aria-pressed', String(draft.tagIds.includes(tag.id)));
                touch();
              },
            }, tag.name)))
            : null,
          canPublish ? toggle('Mis en avant (À la une)', 'featured') : null,
          canPublish ? toggle('Épinglé (bandeau alerte)', 'pinned') : null)
        : null);
  }

  function coverBlock() {
    if (coverUrl) URL.revokeObjectURL(coverUrl);
    coverUrl = draft.coverBlob ? URL.createObjectURL(draft.coverBlob) : null;
    const source = coverUrl ?? (draft.coverImage ? (draft.coverImage.startsWith('/') ? location.origin + draft.coverImage : draft.coverImage) : null);

    return h('div', { class: 'photo-box' },
      source
        ? h('img', { class: 'photo-preview', src: source, alt: 'Image de couverture' })
        : h('button', { class: 'dashed-box tall', type: 'button', onClick: pickCover }, icon('image', 32), h('strong', null, 'Image de couverture')),
      source
        ? h('div', { class: 'photo-actions' }, button('Changer', { variant: 'text', small: true, iconName: 'image', onClick: pickCover }), button('Retirer', { variant: 'text', small: true, onClick: removeCover }))
        : null);
  }

  function galleryBlock() {
    const images = imagesIn(draft.content);

    return h('div', null,
      h('p', { class: 'field-label' }, images.length === 0 ? 'Galerie' : `Galerie · ${images.length} image${images.length > 1 ? 's' : ''}`),
      h('div', { class: 'gallery' },
        images.map((source) => h('img', { class: 'gallery-image', src: source, alt: '', loading: 'lazy' })),
        h('button', { class: 'dashed-box square', type: 'button', 'aria-label': 'Ajouter une image dans le texte', onClick: addInlineImage }, icon('plus', 24))));
  }

  function conflictBlock() {
    return h('div', { class: 'conflict' },
      notice('L’article a été modifié sur le site pendant que vous écriviez.', { error: true }),
      h('div', { class: 'conflict-actions' },
        button('Voir la version du site', { variant: 'text', small: true, onClick: showServerVersion }),
        button('Garder la mienne', { variant: 'text', small: true, disabled: busy, onClick: overwrite }),
        button('Abandonner la mienne', { variant: 'text', small: true, onClick: discard })));
  }

  const titleInput = () => {
    const area = h('textarea', { class: 'title-input', rows: '1', maxlength: '255', placeholder: 'TITRE DE L’ARTICLE', 'aria-label': 'Titre de l’article', autocapitalize: 'sentences', enterkeyhint: 'next' });
    area.value = draft.title;
    const grow = () => {
      area.style.height = 'auto';
      area.style.height = `${area.scrollHeight}px`;
    };
    area.addEventListener('input', () => {
      draft.title = area.value;
      grow();
      touch();
    });
    area.addEventListener('keydown', (event) => {
      if (event.key === 'Enter') {
        event.preventDefault();
        editor?.focus();
      }
    });
    queueMicrotask(grow);
    requestAnimationFrame(grow);

    return area;
  };

  function paintForm() {
    const scrollTop = formSlot.scrollTop;
    clear(formSlot);
    const body = h('div', { class: 'editor-form' },
      draft.state === 'conflict' ? conflictBlock() : null,
      draft.state === 'rejected' && draft.message ? notice(`Le site a refusé l’envoi : ${draft.message}`, { error: true }) : null,
      coverBlock(),
      draft.bodyEditable ? galleryBlock() : null,
      titleInput(),
      categoriesBlock(),
      draft.bodyEditable ? null : notice('Ce texte contient des éléments que l’éditeur effacerait : modifiez-le sur le site. Le titre et le reste se modifient ici.'),
      draft.bodyEditable ? editor.el : articleBody(draft.content, { allowData: true }),
      draft.documents.map((d) => h('div', { class: 'list-row' },
        h('span', { class: 'list-row-text' }, icon('document', 22), h('strong', { class: 'clamp', style: { '--lines': '2' } }, d.name)),
        roundButton({
          icon: 'close', label: 'Retirer ce document', size: 36,
          onClick: () => {
            draft.documents = draft.documents.filter((x) => x !== d);
            draft.documentsDirty = true;
            touch();
            paintForm();
          },
        }))),
      h('button', { class: 'list-row surface', type: 'button', onClick: attach },
        icon('paperclip', 22), h('span', { class: 'list-row-text' }, h('strong', null, 'Joindre un document'), h('span', { class: 'muted small-text' }, 'Le lien Bénin Bouge est ajouté à l’article'))));
    formSlot.append(body);
    formSlot.scrollTop = scrollTop;
  }

  function paintToolbar() {
    if (!draft.bodyEditable) return;
    clear(toolbarSlot);
    toolbarSlot.append(h('div', { class: 'toolbar' }, richToolbar(editor, { onImage: addInlineImage }), button('Aperçu', {
      variant: 'text', small: true,
      onClick: async () => {
        await flush();
        previewSheet(draft.title, draft.content);
      },
    })));
  }

  async function loadOptions() {
    optionsError = null;
    options = null;
    if (draft) paintForm();
    try {
      options = await articleOptions();
    } catch (e) {
      optionsError = messageOf(e);
    }
    if (!closed && draft) paintForm();
  }

  async function start() {
    draft = memo.get(`draft:${draftId}`) ?? (await drafts.load(userId, draftId));
    if (!draft) {
      toast('Ce brouillon n’existe plus.');
      return back();
    }
    draft.userId = userId;

    // Un brouillon en attente d'envoi repasse « en cours » tant qu'on l'écrit.
    if (draft.state === 'queued') {
      draft.state = 'editing';
      if (await drafts.load(userId, draft.id)) await drafts.save(draft);
    }

    editor = createRichEditor({
      html: draft.content,
      onChange: (html) => {
        if (html === draft.content) return;
        const before = imagesIn(draft.content).length;
        draft.content = html;
        draft.contentDirty = true;
        touch();
        if (imagesIn(html).length !== before) refreshGallery();
      },
      // Le clavier réduit l'écran : on amène la zone de texte en vue.
      onFocus: () => setTimeout(() => editor.el.scrollIntoView({ block: 'nearest', behavior: 'smooth' }), 300),
    });
    await editor.ready.catch((e) => toast(messageOf(e)));
    if (closed) return;

    clear(el);
    el.append(headerSlot, formSlot, toolbarSlot);
    paintHeader();
    paintForm();
    paintToolbar();
    unfit = fitToVisualViewport(el);
    loadOptions();
  }

  function refreshGallery() {
    const old = formSlot.querySelector('.gallery')?.parentElement;
    if (old) old.replaceWith(galleryBlock());
  }

  const onHide = () => {
    if (document.visibilityState === 'hidden') flush();
  };
  document.addEventListener('visibilitychange', onHide);
  start();

  return {
    el,
    destroy: () => {
      document.removeEventListener('visibilitychange', onHide);
      unfit();
      if (coverUrl) URL.revokeObjectURL(coverUrl);
      if (draft && !closed) flush();
      closed = true;
      editor?.destroy();
      memo.delete(`draft:${draftId}`);
    },
  };
}
