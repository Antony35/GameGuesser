import { Controller } from '@hotwired/stimulus';
import { generateCsrfToken } from './csrf_protection_controller.js';

/*
 * Display layer of a round: timer, tile reveal and answer submission.
 *
 * It decides nothing. The tiles it draws mirror what the server recomputes from
 * Round.startedAt, and every score comes out of a JSON response. Tampering with
 * it changes the picture, never the outcome.
 */
export default class extends Controller {
    static targets = [
        'tile', 'timerBar', 'clock', 'tileCount', 'potential', 'sessionScore',
        'form', 'input', 'feedback', 'outcome', 'verdict', 'answerTitle', 'roundScore', 'next',
    ];

    static values = {
        tiles: Number,
        interval: Number,
        duration: Number,
        revealed: Number,
        remaining: Number,
        order: Array,
        baseScore: Number,
        penalty: Number,
        answerUrl: String,
        skipUrl: String,
    };

    connect() {
        // Anchored on the remaining time the server sent, not on a shared date:
        // the browser clock may be off by minutes.
        this.deadline = performance.now() + this.remainingValue * 1000;
        this.closed = false;
        this.pending = false;

        this.render(this.revealedValue);
        this.ticker = window.setInterval(() => this.tick(), 100);
        this.inputTarget.focus();
    }

    disconnect() {
        // Turbo caches the previous page: without this the timers of every round
        // played pile up in the background.
        window.clearInterval(this.ticker);
    }

    tick() {
        const remaining = Math.max(0, (this.deadline - performance.now()) / 1000);
        const elapsed = this.durationValue - remaining;

        this.render(Math.min(this.tilesValue, Math.floor(elapsed / this.intervalValue)));

        if (remaining <= 0 && !this.closed) {
            // The server decides whether this is a timeout or a give-up.
            this.post(this.skipUrlValue);
        }
    }

    submit(event) {
        event.preventDefault();

        const answer = this.inputTarget.value.trim();

        if ('' === answer) {
            return;
        }

        this.post(this.answerUrlValue, answer);
    }

    skip() {
        this.post(this.skipUrlValue);
    }

    async post(url, answer = null) {
        // The timeout fires on every tick until the answer comes back, and an
        // impatient player hits Enter twice: one request at a time.
        if (this.closed || this.pending) {
            return;
        }

        this.pending = true;

        // Rotates the stateless CSRF token and drops the matching cookie, as
        // Symfony does for a regular form submission.
        generateCsrfToken(this.formTarget);

        const body = new FormData(this.formTarget);

        if (null === answer) {
            body.delete('answer');
        } else {
            body.set('answer', answer);
        }

        let response;

        try {
            response = await fetch(url, { method: 'POST', body, headers: { Accept: 'application/json' } });
        } catch {
            return this.release('Connexion perdue. Réessaie.');
        }

        if (409 === response.status) {
            // Closed server side, typically by the timeout firing twice.
            window.location.reload();

            return;
        }

        if (!response.ok) {
            return this.release('Une erreur est survenue. Réessaie.');
        }

        this.handle(await response.json());
    }

    handle(payload) {
        this.sessionScoreTarget.textContent = payload.sessionScore;

        if (!payload.roundOver) {
            this.inputTarget.select();

            return this.release('Ce n\'est pas ça, continue !');
        }

        this.close(payload);
    }

    /* Round still open: another submission is allowed. */
    release(message) {
        this.pending = false;
        this.feedbackTarget.textContent = message;
    }

    close(payload) {
        this.closed = true;
        window.clearInterval(this.ticker);

        this.render(this.tilesValue);
        this.feedbackTarget.textContent = '';
        this.formTarget.hidden = true;

        this.verdictTarget.textContent = payload.correct ? 'Trouvé !' : payload.statusLabel;
        this.answerTitleTarget.textContent = payload.title;
        this.roundScoreTarget.textContent = payload.score;
        this.nextTarget.href = payload.nextUrl;
        this.nextTarget.textContent = payload.sessionOver ? 'Voir le résultat' : 'Manche suivante';
        this.outcomeTarget.hidden = false;
        // The default scroll centres the button, which on a phone pushes the cover
        // just revealed off the screen. Scroll only as far as needed instead.
        this.nextTarget.focus({ preventScroll: true });
        this.outcomeTarget.scrollIntoView({ block: 'nearest' });
    }

    /* Draws the state matching a number of revealed tiles. */
    render(revealed) {
        const count = Math.max(0, Math.min(this.tilesValue, revealed));

        this.orderValue.slice(0, count).forEach((index) => {
            this.tileTargets[index]?.classList.add('tile--revealed');
        });

        if (this.closed) {
            return;
        }

        // The server anchors the round on the next whole second, so the first
        // reading can exceed the duration by a fraction. Real slack, but it has no
        // business showing a 46 on a 45 second round.
        const remaining = Math.min(
            this.durationValue,
            Math.max(0, (this.deadline - performance.now()) / 1000),
        );

        this.clockTarget.textContent = Math.ceil(remaining);
        this.tileCountTarget.textContent = count;
        this.potentialTarget.textContent = Math.max(0, this.baseScoreValue - this.penaltyValue * count);
        this.timerBarTarget.style.width = `${(remaining / this.durationValue) * 100}%`;
    }
}