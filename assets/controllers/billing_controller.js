import { Controller } from '@hotwired/stimulus';

/*
 * Parcours « une question par écran » de la page Facturation
 * (templates/billing/index.html.twig).
 *
 * Tous les écrans sont dans le formulaire ; ce contrôleur n'en montre qu'un à
 * la fois. L'enchaînement se recalcule à chaque changement : création ou
 * simple diffusion, les prestations de ce parcours, puis un écran par prestation cochée, puis nom, téléphone, précisions et
 * récapitulatif. « Continuer » ne s'active que si la question a une réponse
 * valable. Après une erreur du serveur, on rouvre le premier écran signalé.
 *
 * Sans JavaScript, tous les écrans s'affichent à la suite et le formulaire
 * fonctionne. Les montants affichés ici sont indicatifs : le serveur relit les
 * tarifs dans le catalogue et recalcule les totaux (App\Entity\BillingRequest).
 */
export default class extends Controller {
    static targets = [
        'step', 'kicker', 'label', 'bar', 'back', 'next',
        'name', 'phone', 'country', 'recapList', 'listTotal', 'offerTotal', 'offerRow', 'quoteNote', 'who',
    ];

    static values = { vat: { type: Number, default: 0.18 } };

    connect() {
        this.format = new Intl.NumberFormat('fr-FR');
        this.element.classList.add('is-wizard');
        this.onKeydown = this.onKeydown.bind(this);
        this.element.addEventListener('keydown', this.onKeydown);

        this.applyPath();
        const failed = this.sequence().find((step) => step.dataset.error === '1');
        this.current = failed || this.sequence()[0];
        this.render(false);
    }

    disconnect() {
        this.element.removeEventListener('keydown', this.onKeydown);
        clearTimeout(this.autoNext);
    }

    /* ---------- Navigation ---------- */

    next() {
        if (!this.isValid(this.current)) {
            return;
        }
        const steps = this.sequence();
        const index = steps.indexOf(this.current);
        if (index < steps.length - 1) {
            this.current = steps[index + 1];
            this.render(true);
        }
    }

    back() {
        const steps = this.sequence();
        const index = steps.indexOf(this.current);
        if (index > 0) {
            this.current = steps[index - 1];
            this.render(true);
        }
    }

    /** Toute saisie : revalide l'écran ; « Oui, ce tarif me convient » passe seul à la suite. */
    update(event) {
        clearTimeout(this.autoNext);
        const input = event?.target;

        if (input?.type === 'radio' && input.checked) {
            if (input.name === 'path') {
                this.applyPath(true);
                this.autoNext = setTimeout(() => this.next(), 280);
            } else if (input.value === 'list') {
                this.autoNext = setTimeout(() => this.next(), 280);
            } else {
                const amount = this.current.querySelector('[data-billing-target="offer"]');
                requestAnimationFrame(() => amount?.focus());
            }
        }

        this.render(false);
    }

    /** Entrée valide l'écran au lieu d'envoyer le formulaire (sauf dans le message, et au récapitulatif). */
    onKeydown(event) {
        if (event.key !== 'Enter' || event.target.tagName === 'TEXTAREA' || event.target.tagName === 'BUTTON') {
            return;
        }
        if (this.current.dataset.kind !== 'recap') {
            event.preventDefault();
            this.next();
        }
    }

    /* ---------- Affichage ---------- */

    render(moved) {
        const steps = this.sequence();
        // L'écran courant a pu disparaître (prestation décochée) : on revient au choix.
        if (!steps.includes(this.current)) {
            this.current = steps[0];
        }
        const index = steps.indexOf(this.current);
        const items = steps.filter((step) => step.dataset.kind === 'item');

        this.stepTargets.forEach((step) => step.classList.toggle('is-current', step === this.current));

        // Repère au-dessus de chaque question de prestation : « Prestation 2 sur 3 ».
        items.forEach((step, i) => {
            const kicker = step.querySelector('[data-billing-target="kicker"]');
            kicker.textContent = items.length > 1 ? `Prestation ${i + 1} sur ${items.length}` : 'Votre prestation';
        });

        this.labelTarget.textContent = `Question ${index + 1} sur ${steps.length}`;
        this.barTarget.style.width = `${Math.round(((index + 1) / steps.length) * 100)}%`;

        const isRecap = this.current.dataset.kind === 'recap';
        this.backTarget.hidden = index === 0;
        this.nextTarget.hidden = isRecap;
        this.nextTarget.disabled = !this.isValid(this.current);
        this.nextTarget.textContent = this.current.dataset.kind === 'details' ? 'Voir le récapitulatif' : 'Continuer';

        if (isRecap) {
            this.fillRecap();
        }

        if (moved) {
            this.element.scrollIntoView({ block: 'start', behavior: 'smooth' });
            // Le clavier ne s'ouvre que sur les questions où l'on écrit.
            const field = this.current.querySelector('input.bb-wz-input:not([type="hidden"])');
            if (field && ['name', 'phone'].includes(this.current.dataset.kind)) {
                field.focus({ preventScroll: true });
            }
        }
    }

    /**
     * Création ou simple diffusion : n'affiche que les cartes du parcours choisi.
     * Changer de parcours décoche les cartes de l'autre, pour que la demande
     * corresponde à ce que le client a vu.
     */
    applyPath(changed = false) {
        const path = this.element.querySelector('input[name="path"]:checked')?.value || '';
        this.element.dataset.path = path;
        if (!changed) {
            return;
        }
        this.element.querySelectorAll('input[name="services[]"]').forEach((input) => {
            if (input.dataset.group !== path) {
                input.checked = false;
            }
        });
    }

    /** Écrans à parcourir, dans l'ordre : les prestations non cochées sont sautées. */
    sequence() {
        const selected = new Set(this.selectedKeys());

        return this.stepTargets.filter((step) => step.dataset.kind !== 'item' || selected.has(step.dataset.key));
    }

    selectedKeys() {
        return [...this.element.querySelectorAll('input[name="services[]"]:checked')].map((input) => input.value);
    }

    isValid(step) {
        switch (step.dataset.kind) {
            case 'path':
                return this.element.querySelector('input[name="path"]:checked') !== null;
            case 'select':
                return this.selectedKeys().length > 0;
            case 'item': {
                if (step.dataset.price === '') {
                    return true;
                }
                const mode = step.querySelector('input[type="radio"]:checked');
                return mode !== null && (mode.value === 'list' || this.amount(step) > 0);
            }
            case 'name':
                return this.nameTarget.value.trim().length >= 2;
            case 'phone':
                return this.phoneTarget.value.replace(/\D+/g, '').length >= 8;
            default:
                return true;
        }
    }

    amount(step) {
        const digits = step.querySelector('[data-billing-target="offer"]').value.replace(/\D+/g, '');

        return digits === '' ? 0 : Number(digits);
    }

    /* ---------- Récapitulatif ---------- */

    fillRecap() {
        let list = 0;
        let offer = 0;
        let hasOffer = false;
        let hasQuote = false;
        const lines = [];

        this.sequence().filter((step) => step.dataset.kind === 'item').forEach((step) => {
            const { title, basis } = step.dataset;
            const price = step.dataset.price === '' ? null : Number(step.dataset.price);
            const priceTtc = step.dataset.priceTtc === '' ? null : Number(step.dataset.priceTtc);
            const mode = step.querySelector('input[type="radio"]:checked');
            const typed = this.amount(step);
            const proposes = typed > 0 && (price === null || mode?.value === 'offer');
            let detail;

            if (price === null) {
                hasQuote = true;
                detail = proposes ? `Sur devis · votre budget : ${this.money(typed, basis)}` : 'Sur devis';
            } else {
                list += priceTtc;
                detail = proposes
                    ? `Votre proposition : ${this.money(typed, basis)} (tarif pratiqué : ${this.money(price, basis)})`
                    : `Tarif pratiqué accepté : ${this.money(price, basis)}`;
            }

            // Les budgets sur devis restent sur leur ligne : les deux totaux ne
            // comptent que les prestations tarifées, pour rester comparables.
            if (proposes && price !== null) {
                hasOffer = true;
                offer += basis === 'HT' ? Math.round(typed * (1 + this.vatValue)) : typed;
            } else if (priceTtc !== null) {
                offer += priceTtc;
            }

            lines.push({ title, detail, proposes });
        });

        this.recapListTarget.replaceChildren(...lines.map(({ title, detail, proposes }) => {
            const li = document.createElement('li');
            li.classList.toggle('is-offer', proposes);
            const strong = document.createElement('strong');
            strong.textContent = title;
            const span = document.createElement('span');
            span.textContent = detail;
            li.append(strong, span);

            return li;
        }));

        this.listTotalTarget.textContent = this.money(list, 'TTC');
        this.offerRowTarget.hidden = !hasOffer;
        this.offerTotalTarget.textContent = this.money(offer, 'TTC');
        this.quoteNoteTarget.hidden = !hasQuote;

        const phone = this.phoneTarget.value.replace(/\D+/g, '');
        this.whoTarget.textContent = `Nous appellerons ${this.nameTarget.value.trim()} au ${this.countryTarget.value} ${phone}.`;
    }

    money(amount, basis) {
        return `${this.format.format(amount)} FCFA ${basis}`;
    }
}
