<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\AnswerValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(AnswerValidator::class)]
final class AnswerValidatorTest extends TestCase
{
    private const string ZELDA = 'The Legend of Zelda: Breath of the Wild';

    #[DataProvider('provideAcceptedAnswers')]
    public function testAcceptedAnswers(string $answer, string $title): void
    {
        self::assertTrue((new AnswerValidator())->isCorrect($answer, $title));
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideAcceptedAnswers(): iterable
    {
        yield 'exact title' => ['Half-Life 2', 'Half-Life 2'];
        yield 'case and spacing are irrelevant' => ['   hALF-life    2 ', 'Half-Life 2'];
        yield 'accents are transliterated' => ['okami', 'Ōkami'];
        yield 'leading article dropped from the title' => ['witcher 3', 'The Witcher 3'];
        yield 'leading article typed by the player' => ['the witcher 3', 'The Witcher 3'];
        yield 'apostrophe omitted' => ['dont starve', "Don't Starve"];
        yield 'apostrophe typed' => ["don't starve", "Don't Starve"];
        yield 'subtitle alone' => ['breath of the wild', self::ZELDA];
        yield 'main title alone' => ['legend of zelda', self::ZELDA];
        yield 'whole title' => ['the legend of zelda breath of the wild', self::ZELDA];
        yield 'roman numeral typed as a digit' => ['final fantasy 7', 'Final Fantasy VII'];
        yield 'roman numeral typed as roman' => ['final fantasy vii', 'Final Fantasy VII'];
        yield 'one typo on a long title' => ['final fantasi 7', 'Final Fantasy VII'];
        yield 'one typo on a ten character title' => ['dark soul', 'Dark Souls'];
        yield 'missing hyphen' => ['halflife 2', 'Half-Life 2'];
    }

    #[DataProvider('provideRejectedAnswers')]
    public function testRejectedAnswers(string $answer, string $title): void
    {
        self::assertFalse((new AnswerValidator())->isCorrect($answer, $title));
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideRejectedAnswers(): iterable
    {
        yield 'empty answer' => ['', 'Half-Life 2'];
        yield 'blank answer' => ['   ', 'Half-Life 2'];
        yield 'punctuation only' => ['???', 'Half-Life 2'];
        yield 'another game entirely' => ['elden ring', 'Dark Souls'];
        yield 'too short to identify the game' => ['zelda', self::ZELDA];

        // The hyphen does not open a subtitle, otherwise "half" would be a candidate.
        yield 'half of a compound word' => ['half', 'Half-Life 2'];

        // The opus guard: the digits must match exactly.
        yield 'wrong opus' => ['final fantasy 8', 'Final Fantasy VII'];
        yield 'wrong opus hidden behind a typo' => ['final fantasi 8', 'Final Fantasy VII'];
        yield 'wrong opus in roman' => ['final fantasy viii', 'Final Fantasy VII'];
        yield 'missing opus number' => ['portal', 'Portal 2'];
        yield 'unexpected opus number' => ['dark souls 2', 'Dark Souls'];
        yield 'opus number alone' => ['ii', 'Portal II'];
    }

    #[DataProvider('provideNormalizations')]
    public function testNormalize(string $value, string $expected): void
    {
        self::assertSame($expected, (new AnswerValidator())->normalize($value));
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideNormalizations(): iterable
    {
        yield 'accents' => ['Ōkami', 'okami'];
        yield 'apostrophe removed, not replaced' => ["Don't Starve", 'dont starve'];
        yield 'article, case and extra spaces' => ['  The   LEGEND of Zelda  ', 'legend of zelda'];
        yield 'french article' => ['Les Sims', 'sims'];
        yield 'trademark sign' => ['DARK SOULS™: REMASTERED', 'dark souls remastered'];
        yield 'hyphen becomes a space' => ['Half-Life 2', 'half life 2'];
        yield 'roman numeral' => ['Final Fantasy VII', 'final fantasy 7'];
        yield 'highest supported roman numeral' => ['Opus XXXIX', 'opus 39'];
        yield 'a word made of other letters is left alone' => ['Mix Tape', 'mix tape'];
        yield 'a non canonical roman numeral is left alone' => ['iiii', 'iiii'];
        yield 'another non canonical roman numeral' => ['viv', 'viv'];

        // Known quirk: a standalone "i" is a roman numeral. Harmless, because the
        // same rule applies to the player input and to the stored title.
        yield 'standalone i' => ['I Am Setsuna', '1 am setsuna'];
    }

    public function testCandidatesOfATitleWithoutSubtitle(): void
    {
        self::assertSame(['half life 2'], (new AnswerValidator())->candidates('Half-Life 2'));
    }

    public function testCandidatesOfATitleWithASubtitle(): void
    {
        self::assertSame([
            'legend of zelda breath of the wild',
            'legend of zelda',
            'breath of the wild',
        ], (new AnswerValidator())->candidates(self::ZELDA));
    }

    public function testShortSegmentsAreNotCandidates(): void
    {
        // "II" normalises to "2": too short to stand as a candidate of its own,
        // so only the whole title and the main title remain.
        self::assertSame(['portal 2', 'portal'], (new AnswerValidator())->candidates('Portal: II'));
    }
}
