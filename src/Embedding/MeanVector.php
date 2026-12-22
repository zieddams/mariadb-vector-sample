<?php

declare(strict_types=1);

namespace App\Embedding;

/** The average title vector used for centring, with its version. */
final readonly class MeanVector
{
    /**
     * @param list<float> $vector
     */
    public function __construct(
        public int $version,
        public string $model,
        public array $vector,
        public int $count,
        public \DateTimeImmutable $from,
        public \DateTimeImmutable $to,
    ) {
    }
}
