import { Controller } from '@hotwired/stimulus';

/*
 * Auto-submits the catalogue filter form, so filtering feels immediate.
 *
 * It does not filter anything itself, and that is the point: hiding cards in the
 * browser would only ever reach the twelve games of the current page, and would
 * announce "no result" for a game sitting on page 2. The server stays the one
 * that knows the catalogue — this controller only spares the click on "Filtrer".
 *
 * What makes it feel instant is Turbo: submitting a GET form is a Turbo visit,
 * so the body is swapped without a full page load. The request is still there,
 * it simply does not flash.
 */
export default class extends Controller {
    static targets = ['search'];

    static values = {
        // Long enough that a normal typing speed sends one request, not eight.
        delay: { type: Number, default: 300 },
    };

    connect() {
        // The value last sent, so a keystroke that changes nothing — an arrow
        // key, a modifier — does not fire a second identical request.
        this.submitted = this.hasSearchTarget ? this.searchTarget.value : '';

        // Coming back from a submission, the DOM was replaced and the caret went
        // with it. The query string is what says we are in the middle of a
        // search, rather than the field being non-empty: clearing it is also a
        // search, and losing the focus right then is the most annoying moment.
        if (this.hasSearchTarget && new URLSearchParams(window.location.search).has('q')) {
            const { value } = this.searchTarget;
            this.searchTarget.focus();
            this.searchTarget.setSelectionRange(value.length, value.length);
        }
    }

    disconnect() {
        // Turbo keeps the document between visits: a pending timer would fire
        // against a form that is no longer in the page.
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
        // requestSubmit and not submit(): the latter bypasses the submit event,
        // which is exactly the event Turbo listens to.
        this.element.requestSubmit();
    }

    cancel() {
        window.clearTimeout(this.timer);
    }
}
