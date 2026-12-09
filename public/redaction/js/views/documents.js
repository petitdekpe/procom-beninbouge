// La documenthèque : consulter, importer et partager le lien stable
// /documents/{slug}. Avec « pickDocument », sert à joindre un document à un article.
import { api } from '../api.js';
import { on } from '../bus.js';
import { MAX_FILE_BYTES, DOCUMENT_EXTENSIONS, absolute } from '../config.js';
import { clear, formatAgo, formatSize, h, newClientId } from '../dom.js';
import { emit } from '../bus.js';
import { icon } from '../icons.js';
import { pickFile } from '../images.js';
import { back, push } from '../router.js';
import { session } from '../session.js';
import { createDraft } from '../store.js';
import { busyDialog, button, displayTitle, filterPills, pagedList, pullToRefresh, roundButton, searchBox, shareSheet, toast, toastError } from '../ui.js';
import { openEditor } from './editor.js';

/** Vignette colorée selon le type du fichier. */
export function documentTile(extension) {
  const ext = String(extension ?? '').toUpperCase();
  let [label, background, foreground] = [ext.slice(0, 4), 'var(--placeholder)', 'var(--ink)'];
  if (ext === 'PDF') [label, background, foreground] = ['PDF', 'var(--tomato)', '#fff'];
  else if (['DOC', 'DOCX', 'ODT', 'RTF'].includes(ext)) [label, background, foreground] = ['DOC', 'var(--petrol)', 'var(--paper)'];
  else if (['XLS', 'XLSX', 'ODS', 'CSV'].includes(ext)) [label, background, foreground] = ['XLS', 'var(--leaf)', 'var(--black)'];
  else if (['PPT', 'PPTX', 'ODP'].includes(ext)) [label, background, foreground] = ['PPT', 'var(--yellow)', 'var(--black)'];

  return h('span', { class: 'doc-tile', style: { background, color: foreground } }, label);
}

/** Choisit un fichier, l'envoie dans la documenthèque et le renvoie ; null si on renonce ou si l'envoi échoue. */
export async function uploadDocument() {
  const file = await pickFile(DOCUMENT_EXTENSIONS);
  if (!file) return null;
  if (file.size > MAX_FILE_BYTES) {
    toast(`Ce fichier pèse ${formatSize(file.size)} : le site accepte 50 Mo au plus.`);

    return null;
  }

  const close = busyDialog('Envoi…');
  try {
    const response = await api.send('POST', '/documents', { body: { clientId: newClientId() }, file: { field: 'file', blob: file, filename: file.name } });
    emit('changed');

    return response.data.document;
  } catch (e) {
    toastError(e);

    return null;
  } finally {
    close();
  }
}

export function shareDocument(document) {
  return shareSheet({
    heading: 'Partager avec le lien Bénin Bouge',
    title: document.name,
    url: absolute(document.path),
    extra: session.canWrite
      ? (close) => button('Joindre à un article', {
        variant: 'outline', iconName: 'article',
        onClick: () => {
          close();
          openEditor(createDraft({ userId: session.user.id, documents: [{ id: document.id, name: document.name }], documentsDirty: true }));
        },
      })
      : null,
  });
}

/** Import depuis le bouton « + » : le lien de partage s'affiche aussitôt. */
export async function importDocument() {
  const document = await uploadDocument();
  if (document) shareDocument(document);
}

let picker = null;

/** Ouvre la documenthèque pour en choisir un ; renvoie { id, name } ou null. */
export function pickDocument() {
  return new Promise((resolve) => {
    picker = resolve;
    push('/documents/pick');
  });
}

export function documentsView({ picking = false } = {}) {
  let type = 'all';
  let query = '';
  let searching = false;
  let chosen = false;

  const choose = (document) => {
    chosen = true;
    picker?.({ id: document.id, name: document.name });
    picker = null;
    back();
  };

  const list = pagedList({
    fetch: (page) => api.get(`/documents?${new URLSearchParams({ type, page: String(page), q: query })}`),
    renderItem: (d) => h('div', { class: 'list-row' },
      h('button', { class: 'list-row-main', type: 'button', onClick: () => (picking ? choose(d) : shareDocument(d)) },
        documentTile(d.extension),
        h('span', { class: 'list-row-text' },
          h('strong', { class: 'clamp', style: { '--lines': '2' } }, d.name),
          h('span', { class: 'muted small-text' }, [formatSize(d.size), formatAgo(d.date)].filter(Boolean).join(' · ')))),
      picking
        ? h('span', { class: 'accent' }, icon('plus', 24))
        : roundButton({ icon: 'link', label: 'Partager le lien', onClick: () => shareDocument(d) })),
    emptyMessage: 'Aucun document ici.',
    emptyIcon: 'document',
  });

  const searchSlot = h('div', { class: 'pad-x' });
  const search = searchBox('Nom du document', (value) => {
    query = value;
    list.reload({ empty: true });
  });
  const searchButton = roundButton({
    icon: 'search', label: 'Rechercher',
    onClick: () => {
      searching = !searching;
      clear(searchSlot);
      if (searching) {
        searchSlot.append(search.el);
        search.input.focus();
      } else if (query !== '') {
        search.input.value = '';
        query = '';
        list.reload({ empty: true });
      }
    },
  });

  const scroller = h('div', { class: 'scroll' + (picking ? '' : ' nav-space') },
    h('div', { class: 'big-header' },
      picking ? roundButton({ icon: 'back', label: 'Retour', onClick: back }) : null,
      h('div', { class: 'grow' }, displayTitle(picking ? 'Joindre' : 'Documents', { size: 36 })),
      searchButton),
    searchSlot,
    h('div', { class: 'pad-x' },
      h('button', {
        class: 'dashed-box', type: 'button',
        onClick: async () => {
          const document = await uploadDocument();
          if (!document) return;
          if (picking) choose(document);
          else shareDocument(document);
        },
      }, icon('upload', 32), h('strong', null, 'Importer un document'), h('span', { class: 'muted small-text' }, 'PDF, Word, Excel, PowerPoint, images'))),
    filterPills({ all: 'Tous', pdf: 'PDF', word: 'Word', excel: 'Excel' }, type, (value) => {
      type = value;
      list.reload({ empty: true });
    }),
    list.el);
  pullToRefresh(scroller, () => list.reload());

  const stop = on('changed', () => list.reload());
  const el = picking ? h('div', { class: 'page-body' }, scroller) : scroller;

  return {
    el,
    refresh: () => list.reload(),
    destroy: () => {
      stop();
      list.destroy();
      // Retour sans choix : la promesse de « pickDocument » ne reste pas en suspens.
      if (picking && !chosen) {
        picker?.(null);
        picker = null;
      }
    },
  };
}
