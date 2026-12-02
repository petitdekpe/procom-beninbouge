import { Controller } from '@hotwired/stimulus';
import Quill from 'quill';

/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static values = {
        uploadUrl: { type: String, default: '/admin/editor/upload-image' },
        csrfToken: { type: String, default: 'csrf-token' },
        size: { type: String, default: 'normal' },
        // Éditeur rétracté (hauteur limitée, défilement interne) avec un bouton pour l'agrandir :
        // pour les longs textes qui ne sont pas le contenu principal de la page.
        collapsible: { type: Boolean, default: false },
    };

    connect() {
        const textarea = this.element;

        // The native `required` attribute can't show its validation bubble on
        // a hidden field (browsers refuse to focus it), which would silently
        // block the wizard's step navigation with no visible feedback. The
        // server-side NotBlank constraint on Article::$content remains the
        // real safety net.
        textarea.removeAttribute('required');
        textarea.style.display = 'none';

        const container = document.createElement('div');
        container.className = 'bo-richtext';
        if ('tall' === this.sizeValue) {
            container.classList.add('bo-richtext-tall');
        }
        textarea.insertAdjacentElement('afterend', container);

        const quill = new Quill(container, {
            theme: 'snow',
            modules: {
                toolbar: {
                    container: [
                        [{ header: [2, 3, false] }],
                        ['bold', 'italic', 'underline', 'strike'],
                        ['blockquote', 'link'],
                        [{ list: 'ordered' }, { list: 'bullet' }],
                        ['image', 'clean'],
                    ],
                    handlers: {
                        image: () => this.pickImage(quill),
                    },
                },
            },
        });

        if (textarea.value) {
            quill.clipboard.dangerouslyPasteHTML(textarea.value);
        }

        quill.on('text-change', () => {
            textarea.value = quill.getText().trim() === '' ? '' : quill.root.innerHTML;
            textarea.dispatchEvent(new Event('input', { bubbles: true }));
        });

        if (this.collapsibleValue) {
            this.makeCollapsible(container, quill);
        }
    }

    makeCollapsible(container, quill) {
        container.classList.add('bo-richtext-collapsible');

        const toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.className = 'bo-btn bo-btn-muted bo-richtext-toggle';
        toggle.setAttribute('aria-expanded', 'false');
        container.insertAdjacentElement('afterend', toggle);

        const editor = quill.root;
        const expand = (open) => {
            container.classList.toggle('is-expanded', open);
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            toggle.textContent = open ? "Réduire l'éditeur" : "Agrandir l'éditeur";
        };

        // Le bouton n'a d'intérêt que si le texte dépasse la hauteur rétractée (ou si l'éditeur est ouvert).
        const refresh = () => {
            const open = container.classList.contains('is-expanded');
            toggle.hidden = !open && editor.scrollHeight <= editor.clientHeight + 2;
        };

        toggle.addEventListener('click', () => {
            expand(!container.classList.contains('is-expanded'));
            refresh();
        });
        quill.on('text-change', refresh);
        expand(false);
        // Après la mise en page initiale (le texte existant vient d'être collé).
        window.requestAnimationFrame(refresh);
    }

    pickImage(quill) {
        const range = quill.getSelection(true);
        const input = document.createElement('input');
        input.type = 'file';
        input.accept = 'image/jpeg,image/png,image/webp,image/gif';

        input.addEventListener('change', () => {
            const file = input.files[0];
            if (!file) {
                return;
            }

            const data = new FormData();
            data.append('image', file);

            fetch(this.uploadUrlValue, {
                method: 'POST',
                body: data,
                headers: { 'X-CSRF-TOKEN': this.csrfTokenValue },
            })
                .then((response) => {
                    if (!response.ok) {
                        throw new Error('upload failed');
                    }

                    return response.json();
                })
                .then((json) => {
                    quill.insertEmbed(range.index, 'image', json.url, 'user');
                    quill.setSelection(range.index + 1, 0, 'user');
                })
                .catch(() => {
                    window.alert("L'image n'a pas pu être téléversée.");
                });
        });

        input.click();
    }
}
