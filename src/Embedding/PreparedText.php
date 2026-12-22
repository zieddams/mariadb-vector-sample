<?php

declare(strict_types=1);

namespace App\Embedding;

/** One text of a notice, ready to embed: a title, or the title of a lot. */
final readonly class PreparedText
{
    public const TITLE = 'title';
    public const LOT = 'lot';

    public function __construct(
        public string $text,
        public string $hash,
        public string $kind,
        public ?string $lotNumber = null,
    ) {
    }
}
