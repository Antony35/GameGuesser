import { Controller } from '@hotwired/stimulus';

/*
 * Switches the catalogue between cards and a dense list.
 *
 * Purely a matter of looking: the mode is a class on the container and GameCard
 * renders the same markup either way, which is why this never reaches the
 * server — localStorage rather than a cookie, for the same reason.
 */
export default class extends Controller {
    static targets = ['grid', 'button'];

    static values = {
        // Class added to the grid in list mode, and the key it is stored under.
        listClass: { type: String, default: 'game-grid--list' },
        storageKey: { type: String, default: 'gameguesser.catalogue-view' },
    };

    connect() {
        this.apply(window.localStorage.getItem(this.storageKeyValue) === 'list');
    }

    show({ params }) {
        const list = params.mode === 'list';

        window.localStorage.setItem(this.storageKeyValue, list ? 'list' : 'grid');
        this.apply(list);
    }

    apply(list) {
        this.gridTarget.classList.toggle(this.listClassValue, list);

        // aria-pressed and not a class alone: a screen reader has to be told which
        // of the two is on.
        this.buttonTargets.forEach((button) => {
            const pressed = (button.dataset.viewModeModeParam === 'list') === list;

            button.setAttribute('aria-pressed', String(pressed));
            button.classList.toggle('is-current', pressed);
        });
    }
}
