/**
 * Turns letter-by-letter predictions into Kurdish text.
 *
 * Letters are written into the text as plain characters; the browser joins them
 * into connected Arabic-script words when it renders the text.
 */

const TATWEEL = 'ـ';
const ARABIC_KAF = 'ك';
const KURDISH_KAF = 'ک';

/**
 * The text to insert for a prediction: the dataset's joining stroke (tatweel) is
 * dropped, and the Arabic ك becomes the Kurdish ک, which replaced it in Kurdish
 * writing according to the dataset paper.
 */
export function textFor(prediction) {
    return prediction.letter.replaceAll(TATWEEL, '').replaceAll(ARABIC_KAF, KURDISH_KAF);
}

export class TextComposer {
    constructor(text = '') {
        this.text = text;
        this.last = null; // { text, predictions } for the most recent letter
    }

    /** Append the top prediction; remember the alternatives. */
    insert(predictions) {
        const text = textFor(predictions[0]);
        this.text += text;
        this.last = { text, predictions };

        return this.text;
    }

    /** Swap the most recent letter for another prediction (a suggestion chip). */
    replaceLast(prediction) {
        if (!this.last || !this.text.endsWith(this.last.text)) {
            return this.text;
        }

        const text = textFor(prediction);
        this.text = this.text.slice(0, this.text.length - this.last.text.length) + text;
        this.last = { ...this.last, text };

        return this.text;
    }

    space() {
        this.text += ' ';
        this.last = null;

        return this.text;
    }

    /** Remove the last character (a whole letter such as وو counts as its characters). */
    backspace() {
        const characters = Array.from(this.text);
        characters.pop();
        this.text = characters.join('');
        this.last = null;

        return this.text;
    }

    clear() {
        this.text = '';
        this.last = null;

        return this.text;
    }

    /** Keep in sync with edits typed directly into the text box. */
    setText(text) {
        if (text !== this.text) {
            this.text = text;
            this.last = null;
        }
    }
}
