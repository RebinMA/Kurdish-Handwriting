import { describe, expect, it } from 'vite-plus/test';
import { TextComposer, textFor } from '../../resources/js/recognition/text-composer.js';

const prediction = (letter, cls = '00') => ({ letter, class: cls, probability: 0.9 });

describe('textFor', () => {
    it('drops the joining stroke from ـئ and ـه', () => {
        expect(textFor(prediction('ـئ'))).toBe('ئ');
        expect(textFor(prediction('ـه'))).toBe('ه');
    });

    it('writes the Kurdish ک for the Arabic ك', () => {
        expect(textFor(prediction('ك'))).toBe('ک');
    });

    it('keeps other letters, including وو, as they are', () => {
        expect(textFor(prediction('ب'))).toBe('ب');
        expect(textFor(prediction('وو'))).toBe('وو');
    });
});

describe('TextComposer', () => {
    it('appends letters, spaces and removes the last character', () => {
        const composer = new TextComposer();
        composer.insert([prediction('ک')]);
        composer.insert([prediction('و')]);
        composer.insert([prediction('ر')]);
        composer.space();
        composer.insert([prediction('د')]);

        expect(composer.text).toBe('کور د');
        expect(composer.backspace()).toBe('کور ');
    });

    it('replaces the last letter with a suggestion', () => {
        const composer = new TextComposer('ب');
        composer.insert([prediction('ت'), prediction('ن'), prediction('پ')]);

        expect(composer.replaceLast(prediction('ن'))).toBe('بن');
        expect(composer.replaceLast(prediction('ـه'))).toBe('به');
    });

    it('does not replace after the text was edited by hand', () => {
        const composer = new TextComposer();
        composer.insert([prediction('ت')]);
        composer.setText('تا');

        expect(composer.replaceLast(prediction('ن'))).toBe('تا');
    });

    it('removes a whole surrogate-free character on backspace', () => {
        const composer = new TextComposer('سڵاو');

        expect(composer.backspace()).toBe('سڵا');
    });
});
