<?php

use App\Support\BitrixText;

it('turns Bitrix24 chat markup into plain text', function () {
    $text = BitrixText::toPlain('[b]Добрый день![/b][br]Запись [i]подтверждена[/i]: [url=https://clinic.example/visit]детали[/url]');

    expect($text)->toBe("Добрый день!\nЗапись подтверждена: детали (https://clinic.example/visit)");
});

it('keeps a link whose caption repeats its address as the address alone', function () {
    expect(BitrixText::toPlain('[url=https://clinic.example]https://clinic.example[/url]'))->toBe('https://clinic.example');
});

it('returns an empty string for a message without text', function () {
    expect(BitrixText::toPlain(null))->toBe('');
});

it('returns a text within the limit as one part', function () {
    expect(BitrixText::chunk('привет', 12))->toBe(['привет']);
});

it('splits a long text at a space without breaking a multibyte character', function () {
    expect(BitrixText::chunk('привет мир', 15))->toBe(['привет', 'мир']);
});

it('splits a text without spaces by the byte limit', function () {
    expect(BitrixText::chunk('приветмир', 12))->toBe(['привет', 'мир']);
});

it('reduces an Instagram name to the characters Bitrix24 accepts in a contact name', function () {
    expect(BitrixText::contactName('Анна 🌸 Иванова_95', 'anna.iv'))->toBe('Анна Иванова');
});

it('falls back to the username when the name has no letters', function () {
    expect(BitrixText::contactName('🌸🌸🌸', 'anna.iv'))->toBe('anna iv');
});

it('falls back to a generic name when neither the name nor the username has letters', function () {
    expect(BitrixText::contactName(null, '2024_2025'))->toBe('Instagram');
});

it('limits a contact name to 25 characters', function () {
    expect(BitrixText::contactName('Александра Константинопольская', null))->toBe('Александра Константинопол');
});
