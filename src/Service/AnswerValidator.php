<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\String\UnicodeString;

/**
 * Decides whether a free-text answer matches the title of a game.
 *
 * The same normalisation is applied to the player input and to the stored title,
 * then the two are compared with a length-aware Levenshtein threshold. No Doctrine,
 * no HTTP: the whole tolerance policy lives here and is covered by unit tests.
 */
final readonly class AnswerValidator
{
    /** levenshtein() fails beyond 255 bytes, so normalised strings are truncated. */
    private const int MAX_LENGTH = 255;

    /** Below that, a subtitle segment is too generic to be accepted on its own. */
    private const int MIN_SEGMENT_LENGTH = 4;

    /** Highest roman numeral a game title realistically carries. */
    private const int MAX_ROMAN = 39;

    /**
     * Subtitle separators. The plain hyphen is deliberately absent: it almost always
     * joins a compound word ("Half-Life 2") instead of introducing a subtitle, and
     * splitting on it would accept "half" as an answer.
     */
    private const string SEPARATORS = '/[:\x{2013}\x{2014}]/u';

    /** @var list<string> */
    private const array LEADING_ARTICLES = ['the ', 'les ', 'le ', 'la '];

    /** Maximum edit distance allowed, by candidate length. */
    private const array TOLERANCES = [5 => 0, 10 => 1, 15 => 2];

    private const int MAX_TOLERANCE = 3;

    public function isCorrect(string $answer, string $title): bool
    {
        $normalizedAnswer = $this->normalize($answer);

        if ('' === $normalizedAnswer) {
            return false;
        }

        foreach ($this->candidates($title) as $candidate) {
            if ($this->matches($normalizedAnswer, $candidate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Accepted forms of a title: the whole title, plus each subtitle segment, so
     * "The Legend of Zelda: Breath of the Wild" can be found by "breath of the wild".
     *
     * @return list<string>
     */
    public function candidates(string $title): array
    {
        $candidates = [];
        $whole = $this->normalize($title);

        if ('' !== $whole) {
            $candidates[] = $whole;
        }

        $segments = preg_split(self::SEPARATORS, $title) ?: [];

        foreach ($segments as $segment) {
            $normalized = $this->normalize($segment);

            if (\strlen($normalized) >= self::MIN_SEGMENT_LENGTH) {
                $candidates[] = $normalized;
            }
        }

        return array_values(array_unique($candidates));
    }

    /**
     * Normalisation pipeline: ASCII transliteration, lowercase, apostrophes dropped,
     * remaining punctuation turned into spaces, roman numerals converted, leading
     * article removed. levenshtein() works on bytes, so the output must be pure ASCII.
     */
    public function normalize(string $value): string
    {
        // Dropped before transliteration, which would expand them into letters
        // ("™" becomes "(tm)") and glue them to the previous word.
        $value = str_replace(['™', '®', '©'], '', $value);

        $value = (new UnicodeString($value))->ascii()->lower()->toString();

        // Apostrophes vanish instead of becoming a space, so that "Don't Starve"
        // and the "dont starve" everybody actually types normalise the same way.
        $value = str_replace("'", '', $value);

        $value = trim((string) preg_replace('/[^a-z0-9]+/', ' ', $value));
        $value = $this->convertRomanNumerals($value);

        foreach (self::LEADING_ARTICLES as $article) {
            if (str_starts_with($value, $article)) {
                $value = substr($value, \strlen($article));
                break;
            }
        }

        return substr($value, 0, self::MAX_LENGTH);
    }

    private function matches(string $answer, string $candidate): bool
    {
        if ($answer === $candidate) {
            return true;
        }

        // Opus guard: "final fantasy 7" and "final fantasy 8" are two different games,
        // and a long title would otherwise tolerate the single character between them.
        if ($this->digitsOf($answer) !== $this->digitsOf($candidate)) {
            return false;
        }

        return levenshtein($answer, $candidate) <= $this->toleranceFor($candidate);
    }

    private function digitsOf(string $value): string
    {
        return (string) preg_replace('/\D+/', '', $value);
    }

    private function toleranceFor(string $candidate): int
    {
        $length = \strlen($candidate);

        foreach (self::TOLERANCES as $maxLength => $tolerance) {
            if ($length <= $maxLength) {
                return $tolerance;
            }
        }

        return self::MAX_TOLERANCE;
    }

    /** Rewrites whole words that are roman numerals, so "vii" and "7" compare equal. */
    private function convertRomanNumerals(string $value): string
    {
        if ('' === $value) {
            return '';
        }

        $words = explode(' ', $value);

        foreach ($words as $index => $word) {
            $arabic = $this->romanToArabic($word);

            if (null !== $arabic) {
                $words[$index] = (string) $arabic;
            }
        }

        return implode(' ', $words);
    }

    /** Null when the word is not a canonical roman numeral within the supported range. */
    private function romanToArabic(string $word): ?int
    {
        // Only i, v and x: this keeps English words such as "mix" out of the way.
        if (1 !== preg_match('/^[ivx]+$/', $word)) {
            return null;
        }

        $symbols = ['i' => 1, 'v' => 5, 'x' => 10];
        $total = 0;
        $highest = 0;

        // Read right to left: a smaller symbol placed before a bigger one subtracts.
        for ($i = \strlen($word) - 1; $i >= 0; --$i) {
            $value = $symbols[$word[$i]];
            $total += $value < $highest ? -$value : $value;
            $highest = max($highest, $value);
        }

        // Round trip: only the canonical spelling is accepted, so "iiii" or "viv"
        // stay plain words instead of silently becoming numbers.
        if ($total < 1 || $total > self::MAX_ROMAN || $this->arabicToRoman($total) !== $word) {
            return null;
        }

        return $total;
    }

    private function arabicToRoman(int $number): string
    {
        $units = $number % 10;

        return str_repeat('x', intdiv($number, 10)).match (true) {
            9 === $units => 'ix',
            $units >= 5 => 'v'.str_repeat('i', $units - 5),
            4 === $units => 'iv',
            default => str_repeat('i', $units),
        };
    }
}
