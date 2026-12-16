import { Controller } from '@hotwired/stimulus';

/*
 * Éditeur de one-page de l'admin (templates/admin/onepage/_form.html.twig) :
 * aperçu mis à jour pendant la saisie, et envoi d'une image dont la balise
 * est insérée à l'endroit du curseur dans le HTML.
 *
 * Les scripts s'exécutent dans l'aperçu, mais l'iframe « sandbox » n'a pas
 * « allow-same-origin » : ils n'ont accès ni à l'admin, ni à la session (ni à
 * localStorage, qui ne fonctionne que sur la vraie page).
 */
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static targets = ['html', 'css', 'preview', 'status'];

    static values = {
        uploadUrl: String,
        csrfToken: { type: String, default: 'csrf-token' },
    };

    connect() {
        this.render();
    }

    disconnect() {
        window.clearTimeout(this.timer);
    }

    refresh() {
        window.clearTimeout(this.timer);
        this.timer = window.setTimeout(() => this.render(), 600);
    }

    // Même assemblage que App\Service\OnePageRenderer.
    render() {
        const html = this.htmlTarget.value;
        const style = `<style>${this.cssTarget.value.replace(/<\/style/gi, '<\\/style')}</style>`;
        const headEnd = html.search(/<\/head>/i);

        this.previewTarget.srcdoc = /<html/i.test(html) && headEnd !== -1
            ? html.slice(0, headEnd) + style + html.slice(headEnd)
            : `<!DOCTYPE html><html lang="fr"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width">${style}</head><body>${html}</body></html>`;
    }

    resize({ params: { width } }) {
        this.previewTarget.style.width = width;
    }

    async upload(event) {
        const file = event.target.files[0];
        event.target.value = '';
        if (!file) {
            return;
        }

        const data = new FormData();
        data.append('image', file);
        this.statusTarget.textContent = 'Envoi de l’image…';

        try {
            const response = await fetch(this.uploadUrlValue, {
                method: 'POST',
                body: data,
                headers: { 'X-CSRF-TOKEN': this.csrfTokenValue },
            });
            const result = await response.json();
            if (!response.ok) {
                throw new Error(result.error);
            }

            const field = this.htmlTarget;
            field.setRangeText(`<img src="${result.url}" alt="">`, field.selectionStart, field.selectionEnd, 'end');
            field.focus();
            this.render();
            this.statusTarget.textContent = `Image ajoutée dans le HTML. Son adresse : ${result.url}`;
        } catch (error) {
            this.statusTarget.textContent = `L’image n’a pas été envoyée. ${error.message || 'Réessayez.'}`;
        }
    }
}
