import { Controller } from '@hotwired/stimulus';

/*
 * Sous-menu de l'en-tête et du tiroir mobile (templates/partials/_header.html.twig).
 * Dans l'en-tête (hover = true) il s'ouvre aussi au survol de la souris ; au
 * doigt et au clavier, partout, c'est le bouton qui l'ouvre et le ferme.
 */
export default class extends Controller {
    static targets = ['button', 'panel'];
    static values = { hover: Boolean };

    disconnect() {
        window.clearTimeout(this.timer);
    }

    toggle(event) {
        // Au survol, le sous-menu est déjà ouvert : un clic de souris ne doit pas le refermer.
        const keepOpen = this.hoverValue && event.pointerType === 'mouse';
        this.set(keepOpen || this.panelTarget.hidden);
    }

    enter(event) {
        if (event.pointerType === 'mouse') {
            this.set(true);
        }
    }

    leave(event) {
        if (event.pointerType === 'mouse') {
            this.timer = window.setTimeout(() => this.close(), 150);
        }
    }

    blur(event) {
        // relatedTarget nul : clic dans le vide, traité par outside().
        if (event.relatedTarget && !this.element.contains(event.relatedTarget)) {
            this.close();
        }
    }

    outside(event) {
        if (!this.element.contains(event.target)) {
            this.close();
        }
    }

    escape() {
        if (this.panelTarget.contains(document.activeElement)) {
            this.buttonTarget.focus();
        }
        this.close();
    }

    close() {
        this.set(false);
    }

    set(open) {
        window.clearTimeout(this.timer);
        this.panelTarget.hidden = !open;
        this.buttonTarget.setAttribute('aria-expanded', String(open));
    }
}
