<?php

declare(strict_types=1);

namespace App\Tests\Embedding;

use App\Embedding\TextPreparer;
use PHPUnit\Framework\TestCase;

final class TextPreparerTest extends TestCase
{
    public function testSpacesAndTheArabicTatweelAreNormalised(): void
    {
        $preparer = new TextPreparer();

        self::assertSame('إنجاز أشغال تهيئة', $preparer->prepare("  إنـجاز   أشغال\n تهيئة "));
        self::assertSame('', $preparer->prepare(null));
        self::assertSame('', $preparer->prepare('   '));
    }

    public function testANoticeGivesEachDistinctTitleAndLotTitleOnce(): void
    {
        $texts = (new TextPreparer())->noticeTexts(
            'Acquisition de matériel informatique',
            'اقتناء تجهيزات إعلامية',
            [
                ['lot_number' => '1', 'title' => 'Acquisition de matériel informatique'],
                ['lot_number' => '2', 'title' => 'Cartouches de toner'],
                ['lot_number' => '3', 'title' => 'Cartouches  de toner'],
                ['lot_number' => '4', 'title' => 'Lot 4'],
                ['lot_number' => '5', 'title' => null],
            ],
        );

        self::assertSame(
            [['title', null, 'Acquisition de matériel informatique'], ['title', null, 'اقتناء تجهيزات إعلامية'], ['lot', '2', 'Cartouches de toner']],
            array_map(static fn ($t) => [$t->kind, $t->lotNumber, $t->text], $texts),
            'A lot that repeats a title, a duplicate lot, a bare "Lot 4" and an empty lot add nothing.',
        );
        self::assertSame(sha1('Cartouches de toner'), $texts[2]->hash);
    }

    public function testArabicOnlyMeansArabicLettersAndNoLatinOnes(): void
    {
        self::assertTrue(TextPreparer::isArabicOnly('اقتناء كاميرا مراقبة', null));
        self::assertTrue(TextPreparer::isArabicOnly('اقتناء مواد مكتبية 2026', 'اقتناء مواد مكتبية 2026'));
        self::assertFalse(TextPreparer::isArabicOnly('Acquisition de pompes', 'اقتناء مضخات'));
        self::assertFalse(TextPreparer::isArabicOnly('Acquisition de pompes', null));
        self::assertFalse(TextPreparer::isArabicOnly(null, null));
    }
}
