import { Controller } from '@hotwired/stimulus';

/*
 * Switches the catalogue between cards and a dense list.
 *
 * Purely a matter of looking: the mode is a class on the container, and the
 * cards themselves know nothing about it — GameCard renders the same markup
 * either way. Which is why this is not a query parameter and never reaches the
 * server.
 *
 * The choice is kept in localStorage rather than in a cookie: nothing on the
 * server has any use for it.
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

        // aria-pressed and not a class alone: the pair of buttons is a toggle,
        // and a screen reader has to be told which one is on.
        this.buttonTargets.forEach((button) => {
            const pressed = (button.dataset.viewModeModeParam === 'list') === list;

            button.setAttribute('aria-pressed', String(pressed));
            button.classList.toggle('is-current', pressed);
        });
    }
}
