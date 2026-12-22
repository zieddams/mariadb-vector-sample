<?php

declare(strict_types=1);

namespace App\Embedding;

use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Embeds notice texts and phrases, and keeps the centring mean.
 *
 * - Each distinct text is embedded once, whichever notice or phrase it comes from.
 * - Batches of 16 texts, one request at a time: the Ollama server answers one request at a time.
 *   Long runs happen at night.
 * - Resumable: a stopped run leaves what it stored, and the next run skips it.
 */
final class EmbeddingPipeline
{
    public const BATCH = 16;
    private const CHUNK = 500;
    private const ATTEMPTS = 3;

    public function __construct(
        private readonly Embedder $embedder,
        private readonly VectorStore $store,
        private readonly TextPreparer $preparer,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function model(): string
    {
        return $this->embedder->model();
    }

    /**
     * @param callable(int $embedded, int $toEmbed): void|null $onBatch called after each request
     *
     * @return array{notices: int, texts: int, embedded: int, stopped: bool}
     */
    public function embedNotices(bool $withDetailsOnly, ?\DateTimeImmutable $publishedSince = null, ?\DateTimeImmutable $stopAt = null, ?callable $onBatch = null): array
    {
        $done = ['notices' => 0, 'texts' => 0, 'embedded' => 0, 'stopped' => false];
        $mean = $this->store->currentMean($this->model());
        $afterId = 0;
        while ([] !== $notices = $this->store->noticesToEmbed($afterId, self::CHUNK, $withDetailsOnly, $publishedSince)) {
            $lots = $this->store->lotTitles(array_column($notices, 'id'));
            $links = [];
            $texts = [];
            foreach ($notices as $notice) {
                foreach ($this->preparer->noticeTexts($notice['title_fr'], $notice['title_ar'], $lots[$notice['id']] ?? []) as $text) {
                    $links[] = [$notice['id'], $text];
                    $texts[$text->hash] = $text->text;
                }
                $afterId = $notice['id'];
            }
            $this->store->link($links);
            $done['notices'] += \count($notices);
            $done['texts'] += \count($texts);

            $embedded = $this->embedMissing($texts, $mean, $stopAt, $onBatch);
            $done['embedded'] += $embedded['embedded'];
            if ($embedded['stopped']) {
                $done['stopped'] = true;
                break;
            }
        }

        return $done;
    }

    /**
     * Embeds phrases (profiles, taxonomy, watches) that have no vector yet.
     *
     * @param list<string> $phrases
     *
     * @return array<string, string> prepared phrase => hash
     */
    public function embedPhrases(array $phrases): array
    {
        $hashes = [];
        $texts = [];
        foreach ($phrases as $phrase) {
            $prepared = $this->preparer->prepare($phrase);
            if ('' !== $prepared) {
                $hashes[$prepared] = TextPreparer::hash($prepared);
                $texts[TextPreparer::hash($prepared)] = $prepared;
            }
        }
        $this->embedMissing($texts, $this->store->currentMean($this->model()), null, null);

        return $hashes;
    }

    /**
     * A new mean version from the titles of notices published in [$from, $to), then every stored
     * vector is centred on it. The raw vectors stay, so this can be redone at any time.
     */
    public function recomputeMean(\DateTimeImmutable $from, \DateTimeImmutable $to): MeanVector
    {
        $sum = null;
        foreach ($this->store->titleVectors($this->model(), $from, $to) as $vector) {
            $sum ??= new MeanAccumulator(\count($vector));
            $sum->add($vector);
        }
        if (null === $sum) {
            throw new \RuntimeException('No embedded title in that window: run embedNotices() first.');
        }

        $mean = new MeanVector($this->store->nextMeanVersion(), $this->model(), $sum->mean(), $sum->count(), $from, $to);
        $this->store->saveMean($mean, $this->clock->now());

        $afterHash = '';
        while ([] !== $rows = $this->store->rawVectors($this->model(), $afterHash, self::CHUNK)) {
            $centred = [];
            foreach ($rows as $row) {
                $centred[$row['hash']] = VectorMath::centre($row['raw'], $mean->vector);
                $afterHash = $row['hash'];
            }
            $this->store->saveCentred($this->model(), $centred, $mean->version);
        }

        return $mean;
    }

    /**
     * @param array<string, string>                            $texts   by hash
     * @param callable(int $embedded, int $toEmbed): void|null $onBatch
     *
     * @return array{embedded: int, stopped: bool}
     */
    private function embedMissing(array $texts, ?MeanVector $mean, ?\DateTimeImmutable $stopAt, ?callable $onBatch): array
    {
        $missing = $this->store->missing($this->model(), array_map('strval', array_keys($texts)));
        $embedded = 0;
        foreach (array_chunk($missing, self::BATCH) as $batch) {
            if (null !== $stopAt && $this->clock->now() >= $stopAt) {
                return ['embedded' => $embedded, 'stopped' => true];
            }
            $vectors = $this->embedWithRetries(array_map(static fn (string $hash): string => $texts[$hash], $batch));
            $rows = [];
            foreach ($batch as $i => $hash) {
                $rows[$hash] = ['text' => $texts[$hash], 'raw' => VectorMath::normalise($vectors[$i])];
            }
            $this->store->save($this->model(), $rows, $mean, $this->clock->now());
            $embedded += \count($batch);
            if (null !== $onBatch) {
                $onBatch($embedded, \count($missing));
            }
        }

        return ['embedded' => $embedded, 'stopped' => false];
    }

    /**
     * @param list<string> $texts
     *
     * @return list<list<float>>
     */
    private function embedWithRetries(array $texts): array
    {
        for ($attempt = 1;; ++$attempt) {
            try {
                return $this->embedder->embed($texts);
            } catch (\Throwable $e) {
                if ($attempt >= self::ATTEMPTS) {
                    throw $e;
                }
                $this->logger->warning('Embedding failed (attempt {attempt}): {error}', ['attempt' => $attempt, 'error' => $e->getMessage()]);
                $this->clock->sleep(10 * $attempt);
            }
        }
    }
}
