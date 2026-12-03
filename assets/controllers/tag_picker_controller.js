import { Controller } from '@hotwired/stimulus';

/* stimulusFetch: 'lazy' */
// Saisie de nouveaux tags sous forme de pastilles, à poser sur un champ texte (« Nouveaux tags »).
// Entrée, virgule ou point-virgule valident le tag en cours ; la croix d'une pastille la retire.
// Un nom qui existe déjà dans la liste « Tags » du formulaire est coché dans cette liste au lieu
// d'être recréé. Le champ texte d'origine reste la source de vérité (liste séparée par des virgules) :
// sans JavaScript, on saisit simplement les tags séparés par des virgules.
export default class extends Controller {
    connect() {
        this.names = [];
        this.input = this.element;
        this.form = this.input.closest('form');
        this.select = this.form ? this.form.querySelector('select[multiple][name$="[tags][]"]') : null;

        // Le champ visible ne porte plus le nom : c'est un champ caché qui part avec le formulaire.
        // Il précède le champ visible pour que le récapitulatif de l'assistant lise sa valeur.
        this.hidden = document.createElement('input');
        this.hidden.type = 'hidden';
        this.hidden.name = this.input.name;
        this.input.removeAttribute('name');
        this.input.insertAdjacentElement('beforebegin', this.hidden);

        this.list = document.createElement('div');
        this.list.className = 'bo-tagpicker-list';
        this.input.insertAdjacentElement('beforebegin', this.list);

        this.note = document.createElement('div');
        this.note.className = 'bo-tagpicker-note';
        this.note.setAttribute('role', 'status');
        this.note.hidden = true;
        this.input.insertAdjacentElement('afterend', this.note);

        this.onKeydown = this.onKeydown.bind(this);
        this.onInput = this.onInput.bind(this);
        this.commit = this.commit.bind(this);
        this.input.addEventListener('keydown', this.onKeydown);
        this.input.addEventListener('input', this.onInput);
        this.input.addEventListener('blur', this.commit);
        if (this.form) {
            this.form.addEventListener('submit', this.commit);
        }

        // Après un formulaire refusé, le champ est ré-affiché avec la saisie précédente.
        this.addMany(this.input.value);
    }

    disconnect() {
        this.input.removeEventListener('keydown', this.onKeydown);
        this.input.removeEventListener('input', this.onInput);
        this.input.removeEventListener('blur', this.commit);
        if (this.form) {
            this.form.removeEventListener('submit', this.commit);
        }
    }

    onKeydown(event) {
        if ('Enter' === event.key || ',' === event.key || ';' === event.key) {
            // Entrée ne doit jamais envoyer le formulaire depuis ce champ.
            event.preventDefault();
            this.commit();
        } else if ('Backspace' === event.key && '' === this.input.value && this.names.length > 0) {
            this.names.pop();
            this.render();
        }
    }

    // Collage d'une liste (« a, b, c ») : chaque élément devient une pastille.
    onInput() {
        if (/[,;\n]/.test(this.input.value)) {
            this.commit();
        }
    }

    commit() {
        if ('' === this.input.value.trim()) {
            this.input.value = '';
            return;
        }
        this.addMany(this.input.value);
        this.input.value = '';
    }

    addMany(raw) {
        const reused = [];
        raw.split(/[,;\n\r]+/).forEach((part) => {
            // 50 caractères : la longueur maximale d'un nom de tag.
            const name = part.replace(/^[\s#]+/, '').replace(/\s+/g, ' ').trim().slice(0, 50).trim();
            if ('' === name) {
                return;
            }
            const existing = this.findOption(name);
            if (existing) {
                existing.selected = true;
                reused.push(existing.text.trim());
            } else if (!this.names.some((n) => this.fold(n) === this.fold(name))) {
                this.names.push(name);
            }
        });
        this.render();
        this.say(reused);
    }

    remove(index) {
        this.names.splice(index, 1);
        this.render();
        this.input.focus();
    }

    render() {
        this.list.textContent = '';
        this.names.forEach((name, index) => {
            const chip = document.createElement('span');
            chip.className = 'bo-tagpicker-chip';
            chip.append(`#${name}`);

            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = '×';
            button.setAttribute('aria-label', `Retirer le tag ${name}`);
            button.addEventListener('click', () => this.remove(index));

            chip.append(button);
            this.list.append(chip);
        });
        this.hidden.value = this.names.join(', ');
    }

    say(reused) {
        this.note.hidden = 0 === reused.length;
        this.note.textContent = 0 === reused.length
            ? ''
            : `Déjà existant, sélectionné dans la liste ci-dessus : ${reused.join(', ')}.`;
    }

    findOption(name) {
        if (!this.select) {
            return null;
        }
        const wanted = this.fold(name);

        return Array.from(this.select.options).find((option) => this.fold(option.text) === wanted) || null;
    }

    // Même tag, quelle que soit la casse ou l'accent (le serveur compare sur le slug).
    fold(text) {
        return text.normalize('NFD').replace(/\p{M}/gu, '').trim().toLowerCase();
    }
}
