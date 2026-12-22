<?php

declare(strict_types=1);

namespace App\Tests\Embedding;

use App\Embedding\OllamaEmbedder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class OllamaEmbedderTest extends TestCase
{
    public function testItAsksBgeM3ForOneVectorPerText(): void
    {
        $sent = null;
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent = ['method' => $method, 'url' => $url, 'body' => json_decode((string) $options['body'], true)];

            return new MockResponse((string) json_encode(['embeddings' => [array_fill(0, 1024, 0.5), array_fill(0, 1024, -0.25)]]));
        });

        $vectors = (new OllamaEmbedder($http, 'http://127.0.0.1:11434/'))->embed(['matériel informatique', 'تجهيزات إعلامية']);

        self::assertSame(['method' => 'POST', 'url' => 'http://127.0.0.1:11434/api/embed', 'body' => ['model' => 'bge-m3', 'input' => ['matériel informatique', 'تجهيزات إعلامية']]], $sent);
        self::assertCount(2, $vectors);
        self::assertCount(1024, $vectors[1]);
        self::assertSame(-0.25, $vectors[1][0]);
    }

    public function testAWrongNumberOfDimensionsIsRefused(): void
    {
        $http = new MockHttpClient([new MockResponse((string) json_encode(['embeddings' => [[0.1, 0.2]]]))]);

        $this->expectException(\UnexpectedValueException::class);
        (new OllamaEmbedder($http, 'http://127.0.0.1:11434'))->embed(['x']);
    }

    public function testNothingToEmbedMakesNoCall(): void
    {
        $http = new MockHttpClient(static fn (): MockResponse => throw new \LogicException('No call expected.'));

        self::assertSame([], (new OllamaEmbedder($http, 'http://127.0.0.1:11434'))->embed([]));
    }
}
