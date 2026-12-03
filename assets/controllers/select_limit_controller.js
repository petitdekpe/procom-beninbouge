import { Controller } from '@hotwired/stimulus';

/* stimulusFetch: 'lazy' */
// Liste à choix multiple limitée à `max` éléments (les catégories supplémentaires d'un article : 2).
// Au-delà, le dernier choix est refusé avec un message. Une liste « exclue » (la catégorie
// principale) retire de celle-ci l'option qu'elle a déjà choisie. Le serveur revérifie dans tous les cas.
export default class extends Controller {
    static values = {
        max: Number,
        exclude: String,
    };

    connect() {
        this.message = document.createElement('div');
        this.message.className = 'bo-tagpicker-note';
        this.message.setAttribute('role', 'status');
        this.message.hidden = true;
        this.element.insertAdjacentElement('afterend', this.message);

        this.remember();
        this.onChange = this.onChange.bind(this);
        this.syncExcluded = this.syncExcluded.bind(this);
        this.element.addEventListener('change', this.onChange);

        this.excluded = this.excludeValue && this.element.form
            ? this.element.form.querySelector(this.excludeValue)
            : null;
        if (this.excluded) {
            this.excluded.addEventListener('change', this.syncExcluded);
            this.syncExcluded();
        }
    }

    disconnect() {
        this.element.removeEventListener('change', this.onChange);
        if (this.excluded) {
            this.excluded.removeEventListener('change', this.syncExcluded);
        }
    }

    onChange() {
        if (this.element.selectedOptions.length <= this.maxValue) {
            this.remember();
            this.say('');
            return;
        }
        // Trop de choix : on revient à la sélection d'avant ce clic.
        Array.from(this.element.options).forEach((option) => {
            option.selected = this.previous.has(option.value);
        });
        this.say(`${this.maxValue} choix au maximum : retirez-en un avant d'en ajouter un autre.`);
    }

    remember() {
        this.previous = new Set(Array.from(this.element.selectedOptions).map((option) => option.value));
    }

    // La catégorie principale ne peut pas être aussi une catégorie supplémentaire.
    syncExcluded() {
        const taken = this.excluded.value;
        Array.from(this.element.options).forEach((option) => {
            const same = '' !== taken && option.value === taken;
            option.disabled = same;
            if (same) {
                option.selected = false;
            }
        });
        this.remember();
    }

    say(text) {
        this.message.textContent = text;
        this.message.hidden = '' === text;
    }
}
