import { Controller } from '@hotwired/stimulus';

/*
 * Visionneuse d'un carrousel (templates/carousel/show.html.twig), façon post
 * Instagram à images multiples. Les images défilent horizontalement avec
 * scroll-snap : le balayage tactile, la molette et le clavier (le conteneur est
 * focusable) marchent sans JavaScript. Ce contrôleur ajoute les flèches, les
 * points, le compteur « 2 / 8 » et les touches ← →. Pas de défilement
 * automatique : le lecteur tourne les pages à son rythme.
 */
export default class extends Controller {
    static targets = ['track', 'slide', 'dot', 'counter', 'prev', 'next'];

    connect() {
        this.index = 0;
        this.reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        this.onScroll = () => {
            window.clearTimeout(this.scrollTimer);
            this.scrollTimer = window.setTimeout(() => this.syncFromScroll(), 60);
        };
        this.trackTarget.addEventListener('scroll', this.onScroll, { passive: true });

        this.update();
    }

    disconnect() {
        window.clearTimeout(this.scrollTimer);
        this.trackTarget.removeEventListener('scroll', this.onScroll);
    }

    next() {
        this.goToIndex(this.index + 1);
    }

    prev() {
        this.goToIndex(this.index - 1);
    }

    goTo(event) {
        this.goToIndex(event.params.index);
    }

    key(event) {
        if (event.key === 'ArrowRight') {
            event.preventDefault();
            this.next();
        } else if (event.key === 'ArrowLeft') {
            event.preventDefault();
            this.prev();
        }
    }

    goToIndex(target) {
        const count = this.slideTargets.length;
        this.index = Math.min(Math.max(target, 0), count - 1);
        this.trackTarget.scrollTo({
            left: this.index * this.trackTarget.clientWidth,
            behavior: this.reducedMotion ? 'auto' : 'smooth',
        });
        this.update();
    }

    syncFromScroll() {
        const width = this.trackTarget.clientWidth;
        if (!width) {
            return;
        }

        this.index = Math.round(this.trackTarget.scrollLeft / width);
        this.update();
    }

    update() {
        const count = this.slideTargets.length;

        this.dotTargets.forEach((dot, i) => {
            const active = i === this.index;
            dot.classList.toggle('is-active', active);
            dot.setAttribute('aria-current', active ? 'true' : 'false');
        });

        if (this.hasCounterTarget) {
            this.counterTarget.textContent = `${this.index + 1} / ${count}`;
        }
        if (this.hasPrevTarget) {
            this.prevTarget.hidden = this.index === 0;
        }
        if (this.hasNextTarget) {
            this.nextTarget.hidden = this.index === count - 1;
        }
    }
}
