// Lecture d'un article et actions du circuit. Les boutons proposés viennent du
// serveur (champ « actions »), selon le rôle et l'étape.
import { api, ApiException, OfflineException, messageOf } from '../api.js';
import { emit } from '../bus.js';
import { BASE_URL, absolute } from '../config.js';
import { ARTICLE_STATUS, articleBody, clear, formatAgo, formatCompact, formatDate, formatSize, h, imagesIn, toLocalInput } from '../dom.js';
import { icon } from '../icons.js';
import { back } from '../router.js';
import { drafts, draftFromServer } from '../store.js';
import { session } from '../session.js';
import { isSending } from '../sync.js';
import { actionBar, askDateTime, askReason, button, categoryPill, confirmDialog, displayTitle, errorState, initialsAvatar, linkField, menuSheet, notice, pullToRefresh, roundButton, runAction, sectionTitle, shareSheet, siteImage, spinner, statusBadge, toast, toastError } from '../ui.js';
import { documentTile } from './documents.js';
import { openEditor } from './editor.js';

const LABELS = {
  submit: 'Soumettre pour relecture',
  approve_review: 'Envoyer en correction',
  reject_review: 'Renvoyer au journaliste',
  publish: 'Publier maintenant',
  schedule: 'Programmer',
  reject_correction: 'Renvoyer au journaliste',
  unschedule: 'Annuler la programmation',
  unpublish: 'Dépublier',
  archive: 'Archiver',
  unarchive: 'Remettre en ligne',
};

/** Rangées dans le menu : on ne les déclenche pas en passant. */
const RARE = new Set(['unpublish', 'archive']);

export function articleView({ id }) {
  const articleId = Number(id);
  const el = h('div', { class: 'page-body' }, h('div', { class: 'center-pad grow' }, spinner()));
  let article = null;
  let local = null; // brouillon local de cet article
  let busy = false;
  let destroyed = false;

  const publicUrl = () => `${BASE_URL}/article/${article.slug}`;
  const actions = () => (local ? [] : article.actions.filter((a) => LABELS[a]));

  async function load() {
    try {
      const data = await api.get(`/articles/${articleId}`);
      const userId = session.user?.id;
      local = userId ? await drafts.forArticle(userId, articleId) : null;
      if (destroyed) return;
      article = data.article;
      paint();
    } catch (e) {
      if (destroyed) return;
      if (article) return toastError(e);
      clear(el);
      el.append(h('div', { class: 'page-bar' }, roundButton({ icon: 'back', label: 'Retour', onClick: back })), errorState(messageOf(e), () => {
        clear(el);
        el.append(h('div', { class: 'center-pad grow' }, spinner()));
        load();
      }));
    }
  }

  async function edit() {
    const userId = session.user.id;
    const draft = (await drafts.forArticle(userId, articleId)) ?? draftFromServer(article);
    draft.userId = userId;
    if (isSending(draft.id)) return toast('Envoi en cours : patientez un instant.');
    openEditor(draft);
  }

  async function run(action) {
    const body = { version: article.version };
    if (action.startsWith('reject')) {
      const reason = await askReason('Renvoyer au journaliste', 'Motif, visible par l’auteur');
      if (reason === null) return;
      body.reason = reason;
    } else if (action === 'schedule') {
      const soon = new Date(Date.now() + 3600_000);
      const date = await askDateTime('Programmer la publication', toLocalInput(soon), { min: toLocalInput(new Date()) });
      if (!date) return;
      body.publishAt = date.toISOString();
    } else if (!(await confirmDialog(LABELS[action], `« ${article.title} »`, 'Confirmer'))) {
      return;
    }

    busy = true;
    paint();
    try {
      const data = await api.post(`/articles/${articleId}/actions/${action}`, body);
      emit('changed');
      article = data.article;
      toast(`C’est fait : ${ARTICLE_STATUS[article.status]?.toLowerCase()}.`);
    } catch (e) {
      if (e instanceof ApiException) {
        toast(e.message);
        if (e.status === 409) await load();
      } else if (e instanceof OfflineException) {
        toast(`${e.message} Vérifiez l’état de l’article avant de recommencer.`);
      } else {
        toastError(e);
      }
    } finally {
      busy = false;
      if (!destroyed) paint();
    }
  }

  async function trash() {
    if (!(await confirmDialog('Mettre à la corbeille ?', 'L’article disparaîtra du site. Il restera récupérable depuis l’administration.', 'Mettre à la corbeille', { danger: true }))) return;
    if (await runAction(() => api.delete(`/articles/${articleId}`), { success: 'Article mis à la corbeille.' })) {
      emit('changed');
      back();
    }
  }

  const share = () => shareSheet({ heading: 'Partager l’article', title: article.title, url: publicUrl() });

  function menu() {
    menuSheet([
      { label: 'Actualiser', onClick: load },
      article.status === 'published' ? { label: 'Voir sur le site', onClick: () => window.open(publicUrl(), '_blank', 'noopener') } : null,
      ...actions().filter((a) => RARE.has(a)).map((a) => ({ label: LABELS[a], onClick: () => run(a) })),
      article.canTrash ? { label: 'Mettre à la corbeille', danger: true, onClick: trash } : null,
    ]);
  }

  function cover() {
    const bar = h('div', { class: 'cover-bar' },
      roundButton({ icon: 'back', label: 'Retour', onClick: back, background: 'color-mix(in srgb, var(--bg) 85%, transparent)' }),
      roundButton({ icon: 'more', label: 'Options', onClick: menu, background: 'color-mix(in srgb, var(--bg) 85%, transparent)' }));

    return h('div', { class: 'article-cover-wrap' + (article.coverImage ? '' : ' no-cover') }, article.coverImage ? siteImage(article.coverImage, { className: 'article-cover' }) : null, bar);
  }

  function content() {
    const published = article.status === 'published';
    const author = article.author ?? '';
    const stats = article.stats;
    const images = imagesIn(article.content);
    const documents = article.documents ?? [];

    return h('div', { class: 'article-content' },
      h('div', { class: 'article-meta' },
        article.category ? categoryPill(article.category) : null,
        h('span', { class: 'muted small-text' }, `Article · ${formatDate(article.publishedAt ?? article.updatedAt, { time: false })}`)),
      displayTitle(article.title, { size: 34 }),
      h('div', { class: 'byline' },
        initialsAvatar(author === '' ? 'B' : author, 40),
        h('div', { class: 'byline-text' },
          h('strong', null, author === '' ? 'Bénin Bouge' : `Par ${author}`),
          h('span', { class: 'muted small-text' }, published ? `Publié ${formatAgo(article.publishedAt)}` : `Modifié ${formatAgo(article.updatedAt)}`)),
        statusBadge(article.status)),
      article.status === 'scheduled' ? notice(`Publication le ${formatDate(article.publishedAt)}`, { iconName: 'calendar' }) : null,
      article.pendingApproval ? notice('En attente de validation par un administrateur, depuis le site.') : null,
      article.status === 'draft' && article.rejectionReason ? notice(`Motif du renvoi : ${article.rejectionReason}`, { error: true }) : null,
      local ? notice('Modifications pas encore envoyées. Envoyez-les ou abandonnez-les avant d’agir sur l’article.', { iconName: 'phone', onClick: edit }) : null,
      stats
        ? h('div', { class: 'stats-box' }, [['views', 'Lectures'], ['shares', 'Partages'], ['comments', 'Commentaires']].map(([key, label]) =>
          h('div', null, displayTitle(formatCompact(stats[key]), { size: 26, tag: 'span' }), h('span', { class: 'muted small-text' }, label))))
        : null,
      article.excerpt ? h('p', { class: 'article-excerpt' }, article.excerpt) : null,
      articleBody(article.content),
      images.length > 1
        ? h('div', null, displayTitle(`Galerie · ${images.length} images`, { size: 18, tag: 'h2' }),
          h('div', { class: 'gallery' }, images.map((source) => siteImage(source, { className: 'gallery-image' }))))
        : null,
      documents.length > 0
        ? h('div', null, displayTitle(documents.length > 1 ? 'Documents joints' : 'Document joint', { size: 18, tag: 'h2' }),
          documents.map((d) => h('button', {
            class: 'list-row', type: 'button',
            onClick: () => shareSheet({ heading: 'Partager avec le lien Bénin Bouge', title: d.name, url: absolute(d.path) }),
          }, documentTile(d.extension), h('span', { class: 'list-row-text' }, h('strong', { class: 'clamp', style: { '--lines': '2' } }, d.name), h('span', { class: 'muted small-text' }, formatSize(d.size))), icon('link', 22))))
        : null,
      published ? h('div', null, displayTitle('Lien de l’article', { size: 18, tag: 'h2' }), linkField(publicUrl())) : null);
  }

  function bar() {
    const label = (text) => text;
    const buttons = [];
    if (article.canEdit) buttons.push(button(label('Modifier'), { variant: 'outline', disabled: busy, onClick: edit }));
    for (const action of actions()) {
      if (RARE.has(action)) continue;
      const outline = action.startsWith('reject') || action === 'schedule' || action === 'unschedule';
      buttons.push(button(LABELS[action], { variant: outline ? 'outline' : 'primary', disabled: busy, onClick: () => run(action) }));
    }
    if (article.status === 'published') buttons.push(button('Partager l’article', { onClick: share }));

    return buttons.length > 0 ? actionBar(...buttons) : null;
  }

  function paint() {
    const scroller = h('div', { class: 'scroll' }, cover(), content());
    pullToRefresh(scroller, load);
    clear(el);
    el.append(scroller);
    const actionsBar = bar();
    if (actionsBar) el.append(actionsBar);
  }

  load();

  return {
    el,
    onResume: load,
    destroy: () => {
      destroyed = true;
    },
  };
}
