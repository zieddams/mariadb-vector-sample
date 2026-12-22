<?php

declare(strict_types=1);

namespace App\Embedding;

/**
 * Which texts of a notice get a vector: each distinct title (French and
 * Arabic when they differ) and each distinct lot title. A consultation titled "matériel
 * informatique" can hide a toner lot; the lot's vector catches it.
 */
final class TextPreparer
{
    /** Longer texts are cut: only titles are embedded, never descriptions. */
    public const MAX_LENGTH = 500;

    public function prepare(?string $text): string
    {
        if (null === $text) {
            return '';
        }
        $text = \Normalizer::normalize($text, \Normalizer::FORM_C) ?: $text;
        $text = str_replace("\u{0640}", '', $text); // Arabic tatweel, a stretching stroke with no meaning
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        return mb_substr($text, 0, self::MAX_LENGTH);
    }

    public static function hash(string $prepared): string
    {
        return sha1($prepared);
    }

    /**
     * @param list<array{lot_number: string, title: ?string}> $lots
     *
     * @return list<PreparedText>
     */
    public function noticeTexts(?string $titleFr, ?string $titleAr, array $lots): array
    {
        $texts = [];
        foreach ([$titleFr, $titleAr] as $title) {
            $prepared = $this->prepare($title);
            if ('' !== $prepared && !isset($texts[$prepared])) {
                $texts[$prepared] = new PreparedText($prepared, self::hash($prepared), PreparedText::TITLE);
            }
        }
        foreach ($lots as $lot) {
            $prepared = $this->prepare($lot['title']);
            if ('' !== $prepared && !isset($texts[$prepared]) && !self::saysNothing($prepared)) {
                $texts[$prepared] = new PreparedText($prepared, self::hash($prepared), PreparedText::LOT, $lot['lot_number']);
            }
        }

        return array_values($texts);
    }

    /** True when the titles hold Arabic letters and no Latin letter. */
    public static function isArabicOnly(?string $titleFr, ?string $titleAr): bool
    {
        $all = ($titleFr ?? '').' '.($titleAr ?? '');

        return 1 === preg_match('/\p{Arabic}/u', $all) && 0 === preg_match('/[A-Za-z]/', $all);
    }

    /** A lot title such as "Lot 4" or "القسط 2" says nothing about what is bought. */
    private static function saysNothing(string $text): bool
    {
        $rest = preg_replace('/\b(lot|lots|unique|n°|no)\b|القسط|قسط|وحيد|[\d\W_]+/iu', '', $text) ?? $text;

        return mb_strlen($rest) < 3;
    }
}
