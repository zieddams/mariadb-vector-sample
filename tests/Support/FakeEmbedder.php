<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Embedding\Embedder;
use App\Embedding\VectorMath;

/**
 * A deterministic stand-in for bge-m3, so tests never call Ollama. Each word adds weight to one of
 * the 1,024 dimensions, and every text shares one common dimension, as real notices share
 * "Acquisition de…": texts with words in common are close, and centring has something to remove.
 */
final class FakeEmbedder implements Embedder
{
    public int $requests = 0;
    public int $texts = 0;
    public int $failNext = 0;

    public function model(): string
    {
        return 'fake';
    }

    public function embed(array $texts): array
    {
        ++$this->requests;
        if ($this->failNext > 0) {
            --$this->failNext;

            throw new \RuntimeException('Ollama is busy');
        }
        $this->texts += \count($texts);

        return array_map(static function (string $text): array {
            $vector = array_fill(0, 1024, 0.0);
            foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                $vector[crc32($word) % 1023] += 1.0;
            }
            $vector[1023] = 2.0;

            return VectorMath::normalise(array_values($vector));
        }, $texts);
    }
}
