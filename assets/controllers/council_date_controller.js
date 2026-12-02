import { Controller } from '@hotwired/stimulus';

/* stimulusFetch: 'lazy' */
// Formulaire d'un Conseil des ministres : sous le champ « Date », affiche la date en
// toutes lettres et le titre qui en sera tiré, pour vérifier d'un coup d'œil
// (jour de la semaine compris) que la bonne date est saisie.
export default class extends Controller {
    static targets = ['input', 'weekday', 'title'];

    connect() {
        this.update();
    }

    update() {
        const value = this.inputTarget.value; // « 2026-12-02 »
        const date = /^\d{4}-\d{2}-\d{2}$/.test(value) ? new Date(`${value}T12:00:00`) : null;

        if (!date || Number.isNaN(date.getTime())) {
            this.weekdayTarget.textContent = 'Choisissez la date du conseil';
            this.titleTarget.textContent = '';
            this.element.classList.add('is-empty');

            return;
        }

        const long = new Intl.DateTimeFormat('fr-FR', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }).format(date);
        this.element.classList.remove('is-empty');
        this.weekdayTarget.textContent = long.charAt(0).toUpperCase() + long.slice(1);
        this.titleTarget.textContent = `Titre : Conseil des ministres du ${long}`;
    }
}
