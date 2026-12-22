<?php

declare(strict_types=1);

namespace App\Embedding;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Embeddings from Ollama's bge-m3 (1024 dimensions).
 *
 * One request at a time: the Ollama server handles one model and one request at a time. The
 * pipeline (EmbeddingPipeline) sends batches of 16 texts, one after the other.
 */
final class OllamaEmbedder implements Embedder
{
    public const MODEL = 'bge-m3';
    public const DIMENSIONS = 1024;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[Autowire('%env(OLLAMA_URL)%')]
        private readonly string $ollamaUrl,
    ) {
    }

    public function model(): string
    {
        return self::MODEL;
    }

    public function embed(array $texts): array
    {
        if ([] === $texts) {
            return [];
        }

        $response = $this->httpClient->request('POST', rtrim($this->ollamaUrl, '/').'/api/embed', [
            'json' => ['model' => self::MODEL, 'input' => $texts],
            'timeout' => 240,
        ]);
        $embeddings = $response->toArray()['embeddings'] ?? null;

        if (!\is_array($embeddings) || \count($embeddings) !== \count($texts)) {
            throw new \UnexpectedValueException(\sprintf('Ollama returned %s embeddings for %d texts.', \is_array($embeddings) ? \count($embeddings) : 'no', \count($texts)));
        }

        $vectors = [];
        foreach ($embeddings as $embedding) {
            if (!\is_array($embedding) || self::DIMENSIONS !== \count($embedding)) {
                throw new \UnexpectedValueException(\sprintf('Ollama returned a vector that does not have %d dimensions.', self::DIMENSIONS));
            }
            $vector = [];
            foreach ($embedding as $value) {
                if (!\is_float($value) && !\is_int($value)) {
                    throw new \UnexpectedValueException('Ollama returned a vector with a value that is not a number.');
                }
                $vector[] = (float) $value;
            }
            $vectors[] = $vector;
        }

        return $vectors;
    }
}
