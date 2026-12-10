import { Controller } from '@hotwired/stimulus';

/* stimulusFetch: 'lazy' */
// Formulaire admin des carrousels : aperçu des images choisies avant l'envoi,
// numérotées dans l'ordre où elles seront ajoutées au carrousel.
export default class extends Controller {
    static targets = ['input', 'list'];

    disconnect() {
        this.clear();
    }

    changed() {
        this.clear();
        const files = [...this.inputTarget.files].filter((file) => file.type.startsWith('image/'));

        files.forEach((file, i) => {
            const url = URL.createObjectURL(file);
            this.urls.push(url);

            const item = document.createElement('li');
            const image = document.createElement('img');
            image.src = url;
            image.alt = '';
            image.title = file.name;
            const rank = document.createElement('span');
            rank.textContent = String(i + 1);
            item.append(image, rank);
            this.listTarget.appendChild(item);
        });

        this.listTarget.hidden = files.length === 0;
    }

    clear() {
        (this.urls ?? []).forEach((url) => URL.revokeObjectURL(url));
        this.urls = [];
        if (this.hasListTarget) {
            this.listTarget.replaceChildren();
        }
    }
}
