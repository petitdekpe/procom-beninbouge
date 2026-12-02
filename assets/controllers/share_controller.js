import { Controller } from '@hotwired/stimulus';
import { getVisitorId } from '../visitor.js';

/*
 * Bouton « Partager » d'un article (page article et cartes de listing).
 *
 * - Sur mobile (feuille de partage du système disponible) : ouvre cette
 *   feuille, qui propose WhatsApp, Messages, etc.
 * - Sinon (ordinateur) ou si le lecteur annule/échoue : copie le lien dans le
 *   presse-papiers et confirme par un petit message.
 *
 * Valeurs : url (lien absolu de l'article), title, article-id (optionnel,
 * pour les statistiques de partage : seule la copie du lien est comptée,
 * c'est le seul canal que le navigateur nous confirme), copy-only (copie
 * toujours le lien, sans feuille de partage : page article, où les icônes
 * des réseaux sont déjà là).
 *
 * Le bouton peut se trouver dans une carte voisine d'un lien : on stoppe
 * donc l'événement pour ne pas ouvrir l'article.
 */
export default class extends Controller {
    static values = { url: String, title: String, articleId: Number, copyOnly: Boolean };

    async share(event) {
        event.preventDefault();
        event.stopPropagation();

        const url = this.urlValue || window.location.href;
        const canNativeShare = !this.copyOnlyValue
            && typeof navigator.share === 'function'
            && window.matchMedia('(pointer: coarse)').matches;

        if (canNativeShare) {
            try {
                await navigator.share({ title: this.titleValue, url });

                return;
            } catch (error) {
                if (error && error.name === 'AbortError') {
                    return;
                }
                // Autre échec : on retombe sur la copie du lien.
            }
        }

        if (await this.copy(url)) {
            this.toast('Lien copié');
            this.track();
        } else {
            this.toast('Copie impossible, copiez le lien depuis la barre d’adresse');
        }
    }

    async copy(text) {
        try {
            if (navigator.clipboard && window.isSecureContext) {
                await navigator.clipboard.writeText(text);

                return true;
            }
        } catch (error) {
            // On essaie la méthode de secours ci-dessous.
        }

        const field = document.createElement('textarea');
        field.value = text;
        field.setAttribute('readonly', '');
        field.style.position = 'fixed';
        field.style.opacity = '0';
        document.body.appendChild(field);
        field.select();
        let copied = false;
        try {
            copied = document.execCommand('copy');
        } catch (error) {
            copied = false;
        }
        field.remove();

        return copied;
    }

    toast(message) {
        document.querySelectorAll('.bb-toast').forEach((node) => node.remove());

        const node = document.createElement('div');
        node.className = 'bb-toast';
        node.setAttribute('role', 'status');
        node.textContent = message;
        document.body.appendChild(node);

        requestAnimationFrame(() => node.classList.add('is-visible'));
        setTimeout(() => {
            node.classList.remove('is-visible');
            setTimeout(() => node.remove(), 250);
        }, 2200);
    }

    track() {
        if (!this.articleIdValue) {
            return;
        }

        fetch('/api/article_shares', {
            method: 'POST',
            headers: { 'Content-Type': 'application/ld+json' },
            body: JSON.stringify({
                article: `/api/articles/${this.articleIdValue}`,
                channel: 'copy_link',
                visitorId: getVisitorId(),
            }),
            keepalive: true,
        }).catch(() => {});
    }
}
