import { Controller } from '@hotwired/stimulus';

/* stimulusFetch: 'lazy' */
// Collection de formulaires Symfony : ajout et retrait de lignes (nominations d'un conseil…).
// Attend un conteneur de lignes (target « items »), un prototype dans data-collection-prototype-value
// (avec le marqueur __name__) et, dans chaque ligne, un bouton data-action="collection#remove".
// Facultatif : data-action="collection#moveUp" / "collection#moveDown" pour réordonner les lignes ;
// un champ marqué data-collection-position reçoit alors le rang de sa ligne (0, 1, 2…).
export default class extends Controller {
    static targets = ['items', 'empty'];
    static values = { prototype: String, index: Number };

    connect() {
        this.sortByPosition();
        this.refresh();
    }

    // Formulaire renvoyé avec une erreur : les lignes reprennent l'ordre choisi (rang saisi), pas celui de l'entité.
    sortByPosition() {
        const rows = [...this.itemsTarget.querySelectorAll('[data-collection-row]')];
        const rank = (row) => Number(row.querySelector('[data-collection-position]')?.value ?? 0);
        if (!rows.some((row) => row.querySelector('[data-collection-position]'))) {
            return;
        }
        rows.sort((a, b) => rank(a) - rank(b)).forEach((row) => this.itemsTarget.appendChild(row));
    }

    add(event) {
        event.preventDefault();
        const html = this.prototypeValue.replace(/__name__/g, String(this.indexValue));
        this.indexValue += 1;
        const holder = document.createElement('div');
        holder.innerHTML = html.trim();
        const row = holder.firstElementChild;
        this.itemsTarget.appendChild(row);
        this.refresh(true);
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
        this.refresh(true);
    }

    moveUp(event) {
        event.preventDefault();
        const row = event.currentTarget.closest('[data-collection-row]');
        const previous = row?.previousElementSibling;
        if (row && previous) {
            previous.before(row);
            this.refresh(true);
        }
    }

    moveDown(event) {
        event.preventDefault();
        const row = event.currentTarget.closest('[data-collection-row]');
        const next = row?.nextElementSibling;
        if (row && next) {
            next.after(row);
            this.refresh(true);
        }
    }

    // « renumber » : après un ajout, un déplacement ou un retrait, les champs de rang suivent l'ordre des lignes.
    // Pas à l'ouverture : un formulaire renvoyé avec une erreur garde l'ordre que l'utilisateur avait choisi.
    refresh(renumber = false) {
        const rows = this.itemsTarget.querySelectorAll('[data-collection-row]');
        rows.forEach((row, i) => {
            const number = row.querySelector('[data-collection-number]');
            if (number) {
                number.textContent = String(i + 1);
            }
            const position = row.querySelector('[data-collection-position]');
            if (renumber && position) {
                position.value = String(i);
            }
        });
        if (this.hasEmptyTarget) {
            this.emptyTarget.hidden = rows.length > 0;
        }
    }
}
