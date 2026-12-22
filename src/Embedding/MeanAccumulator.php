<?php

declare(strict_types=1);

namespace App\Embedding;

/** Averages vectors one at a time, so 20,000 of them never sit in memory together. */
final class MeanAccumulator
{
    /** @var array<int, float> */
    private array $sum;
    private int $count = 0;

    public function __construct(private readonly int $dimensions)
    {
        $this->sum = array_fill(0, $dimensions, 0.0);
    }

    /**
     * @param list<float> $vector
     */
    public function add(array $vector): self
    {
        if (\count($vector) !== $this->dimensions) {
            throw new \InvalidArgumentException(\sprintf('Expected %d dimensions, got %d.', $this->dimensions, \count($vector)));
        }
        foreach ($vector as $i => $x) {
            $this->sum[$i] += $x;
        }
        ++$this->count;

        return $this;
    }

    public function count(): int
    {
        return $this->count;
    }

    /**
     * @return list<float>
     */
    public function mean(): array
    {
        if (0 === $this->count) {
            throw new \LogicException('No vector to average.');
        }

        return array_values(array_map(fn (float $x): float => $x / $this->count, $this->sum));
    }
}
