<?php

declare(strict_types=1);

use App\Support\Sanitizer;

it('strips markup from pasted text', function () {
    // Admins paste question text out of Word and PDFs.
    expect(Sanitizer::text('<script>alert(1)</script>Which is the capital?'))
        ->toBe('alert(1)Which is the capital?');

    expect(Sanitizer::text('<p>Hello <b>world</b></p>'))->toBe('Hello world');
});

it('collapses whitespace and returns null for empty input', function () {
    expect(Sanitizer::text("  too    many   spaces  "))->toBe('too many spaces');
    expect(Sanitizer::text('   '))->toBeNull();
    expect(Sanitizer::text(null))->toBeNull();
});

it('keeps a minimal set of inline tags in html mode', function () {
    expect(Sanitizer::html('<b>bold</b> <script>bad()</script>'))
        ->toBe('<b>bold</b> bad()');
});

/**
 * Every way a parent might write the same mobile has to reduce to one string,
 * because `unique:users,phone` compares strings - otherwise the same person can
 * register three times by typing +91, 0 and nothing.
 */
it('normalises an Indian mobile to its bare ten digits', function () {
    expect(Sanitizer::phone('+91 98470-12345'))->toBe('9847012345');
    expect(Sanitizer::phone('0091 9847012345'))->toBe('9847012345');
    expect(Sanitizer::phone('09847012345'))->toBe('9847012345');
    expect(Sanitizer::phone('98470 12345'))->toBe('9847012345');
    expect(Sanitizer::phone('abc'))->toBeNull();
});

/**
 * Anything that is not recognisably an Indian mobile is passed through as
 * digits for the validator to reject with a message, rather than being quietly
 * trimmed into something that happens to pass.
 */
it('leaves an unrecognisable number alone for the validator', function () {
    expect(Sanitizer::phone('+1 555 0100'))->toBe('15550100');
    expect(Sanitizer::phone('12345'))->toBe('12345');
});

it('lowercases email', function () {
    expect(Sanitizer::email('  Student@Example.COM '))->toBe('student@example.com');
});

it('normalises malayalam to NFC so identical text compares equal', function () {
    // U+0D15 U+0D4D U+0D15 rendered via a decomposed sequence vs the composed form.
    $decomposed = "കേരളം";
    $normalised = Sanitizer::normalize($decomposed);

    expect(Normalizer::isNormalized($normalised, Normalizer::FORM_C))->toBeTrue();
    expect(Sanitizer::text('  കേരളം  '))->toBe('കേരളം');
});
