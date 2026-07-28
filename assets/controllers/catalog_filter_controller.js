import { Controller } from '@hotwired/stimulus';

/*
 * Auto-submits the catalogue filter form, and filters nothing itself — that is
 * the point. Hiding cards in the browser would only reach the twelve games of
 * this page, and would announce "no result" for a game sitting on page 2.
 *
 * What makes it feel instant is Turbo: a GET form submission is a Turbo visit,
 * so the body is swapped without a full page load.
 */
export default class extends Controller {
    static targets = ['search'];

    static values = {
        // Long enough that a normal typing speed sends one request, not eight.
        delay: { type: Number, default: 300 },
    };

    connect() {
        // The value last sent, so an arrow key or a modifier does not fire a
        // second identical request.
        this.submitted = this.hasSearchTarget ? this.searchTarget.value : '';

        // Coming back from a submission the DOM was replaced, caret included. The
        // query string says we are mid-search rather than the field being
        // non-empty: clearing it is a search too, and the worst moment to lose
        // the focus.
        if (this.hasSearchTarget && new URLSearchParams(window.location.search).has('q')) {
            const { value } = this.searchTarget;
            this.searchTarget.focus();
            this.searchTarget.setSelectionRange(value.length, value.length);
        }
    }

    disconnect() {
        // Turbo keeps the document between visits, so a pending timer would fire
        // against a form no longer in the page.
        this.cancel();
    }

    /* Typing: debounced, otherwise every letter would be a visit. */
    search() {
        this.cancel();

        this.timer = window.setTimeout(() => {
            if (this.searchTarget.value !== this.submitted) {
                this.send();
            }
        }, this.delayValue);
    }

    /* A select changes in one gesture: nothing to wait for. */
    change() {
        this.cancel();
        this.send();
    }

    send() {
        this.submitted = this.hasSearchTarget ? this.searchTarget.value : '';
        // requestSubmit and not submit(): the latter skips the submit event, which
        // is exactly what Turbo listens to.
        this.element.requestSubmit();
    }

    cancel() {
        window.clearTimeout(this.timer);
    }
}
