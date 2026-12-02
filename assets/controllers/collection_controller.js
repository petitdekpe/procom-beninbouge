import { Controller } from '@hotwired/stimulus';

/* stimulusFetch: 'lazy' */
// Collection de formulaires Symfony : ajout et retrait de lignes (nominations d'un conseil…).
// Attend un conteneur de lignes (target « items »), un prototype dans data-collection-prototype-value
// (avec le marqueur __name__) et, dans chaque ligne, un bouton data-action="collection#remove".
export default class extends Controller {
    static targets = ['items', 'empty'];
    static values = { prototype: String, index: Number };

    connect() {
        this.refresh();
    }

    add(event) {
        event.preventDefault();
        const html = this.prototypeValue.replace(/__name__/g, String(this.indexValue));
        this.indexValue += 1;
        const holder = document.createElement('div');
        holder.innerHTML = html.trim();
        const row = holder.firstElementChild;
        this.itemsTarget.appendChild(row);
        this.refresh();
        const first = row.querySelector('input');
        if (first) {
            first.focus();
        }
    }

    remove(event) {
        event.preventDefault();
        const row = event.currentTarget.closest('[data-collection-row]');
        if (row) {
            row.remove();
        }
        this.refresh();
    }

    refresh() {
        const rows = this.itemsTarget.querySelectorAll('[data-collection-row]');
        rows.forEach((row, i) => {
            const number = row.querySelector('[data-collection-number]');
            if (number) {
                number.textContent = String(i + 1);
            }
        });
        if (this.hasEmptyTarget) {
            this.emptyTarget.hidden = rows.length > 0;
        }
    }
}
