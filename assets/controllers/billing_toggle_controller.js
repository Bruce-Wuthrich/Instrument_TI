import { Controller } from '@hotwired/stimulus';

/*
 * Affiche ou masque les champs de facturation selon la case « identique à la livraison ».
 * Aucune requête réseau.
 */
export default class extends Controller {
    static targets = ['checkbox', 'zone'];

    connect() {
        this.toggle();
    }

    toggle() {
        this.zoneTarget.hidden = this.checkboxTarget.checked;
    }
}
