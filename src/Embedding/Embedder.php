<?php

declare(strict_types=1);

namespace App\Embedding;

/**
 * Turns texts into vectors. OllamaEmbedder in development and production; a fake in tests, so the
 * test suite never calls Ollama.
 */
interface Embedder
{
    /** The model name stored next to each vector. */
    public function model(): string;

    /**
     * @param list<string> $texts
     *
     * @return list<list<float>> one vector per text, in the same order
     */
    public function embed(array $texts): array;
}
