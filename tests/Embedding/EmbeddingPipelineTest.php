<?php

declare(strict_types=1);

namespace App\Tests\Embedding;

use App\Embedding\EmbeddingPipeline;
use App\Embedding\TextPreparer;
use App\Embedding\VectorStore;
use App\Tests\Support\FakeEmbedder;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

/**
 * The pipeline against a real MariaDB (11.7 or later) and a fake embedder. Every table is TEMPORARY,
 * so the tests leave nothing behind. Skipped when DATABASE_URL is not set.
 */
final class EmbeddingPipelineTest extends TestCase
{
    private Connection $db;
    private FakeEmbedder $embedder;
    private MockClock $clock;

    protected function setUp(): void
    {
        $url = getenv('DATABASE_URL');
        if (false === $url || '' === $url) {
            self::markTestSkipped('Set DATABASE_URL to a MariaDB 11.7+ database to run these tests.');
        }
        $this->db = DriverManager::getConnection((new DsnParser(['mysql' => 'pdo_mysql']))->parse($url));
        foreach (explode(";\n", (string) file_get_contents(\dirname(__DIR__, 2).'/schema.sql')) as $sql) {
            if (str_contains($sql, 'CREATE TABLE')) {
                $this->db->executeStatement(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $sql));
            }
        }
        $this->embedder = new FakeEmbedder();
        $this->clock = new MockClock('2026-11-20 02:00:00', 'UTC');

        $this->notice('Acquisition de matériel informatique', ['Cartouches de toner', 'Lot 2']);
        $this->notice('Acquisition de mobilier de bureau', ['Cartouches de toner']);
        $this->notice('Travaux de peinture', []);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->close();
        }
    }

    public function testEachDistinctTextIsEmbeddedOnce(): void
    {
        $done = $this->pipeline()->embedNotices(withDetailsOnly: false);

        // Three titles and one lot title that two notices share. "Lot 2" says nothing, so it is left out.
        self::assertSame(['notices' => 3, 'texts' => 4, 'embedded' => 4, 'stopped' => false], $done);
        self::assertSame(5, (int) $this->db->fetchOne('SELECT COUNT(*) FROM notice_text'));

        self::assertSame(0, $this->pipeline()->embedNotices(withDetailsOnly: false)['embedded'], 'A second run has nothing left to do.');
        self::assertSame(4, $this->embedder->texts);
    }

    public function testTestNoticesAreLeftOut(): void
    {
        $this->db->executeStatement('UPDATE notice SET is_test = 1 WHERE id = 3');

        self::assertSame(2, $this->pipeline()->embedNotices(withDetailsOnly: false)['notices']);
    }

    public function testARunStopsAtItsStopTimeAndTheNextOneFinishesTheWork(): void
    {
        $stopped = $this->pipeline()->embedNotices(withDetailsOnly: false, stopAt: $this->clock->now());
        self::assertTrue($stopped['stopped']);
        self::assertSame(0, $stopped['embedded']);

        self::assertSame(4, $this->pipeline()->embedNotices(withDetailsOnly: false)['embedded']);
    }

    public function testABusyServerIsRetriedWithAGrowingWait(): void
    {
        $this->embedder->failNext = 2;

        self::assertSame(4, $this->pipeline()->embedNotices(withDetailsOnly: false)['embedded']);
        self::assertSame('02:00:30', $this->clock->now()->format('H:i:s'), 'Waits 10 s, then 20 s.');
    }

    public function testTheThirdFailureIsNotHidden(): void
    {
        $this->embedder->failNext = 3;

        $this->expectExceptionMessage('Ollama is busy');
        $this->pipeline()->embedNotices(withDetailsOnly: false);
    }

    public function testATitleFindsItsOwnNoticeFirst(): void
    {
        $this->pipeline()->embedNotices(withDetailsOnly: false);
        $mean = $this->pipeline()->recomputeMean(new \DateTimeImmutable('2026-11-01'), new \DateTimeImmutable('2026-12-01'));
        self::assertSame([1, 3], [$mean->version, $mean->count], 'The mean is over titles, not lots.');

        $hash = TextPreparer::hash('Acquisition de mobilier de bureau');
        $store = new VectorStore($this->db);
        $query = $store->vectors('fake', [$hash], centred: true)[$hash];
        $best = $store->bestPerNotice('fake', $query, centred: true, titlesOnly: true);
        arsort($best);

        self::assertSame(2, array_key_first($best));
        self::assertEqualsWithDelta(1.0, $best[2], 1e-4);
    }

    /**
     * @param list<string> $lots
     */
    private function notice(string $title, array $lots): void
    {
        $this->db->insert('notice', ['title_fr' => $title, 'published_at' => '2026-11-10 08:00:00']);
        $id = (int) $this->db->lastInsertId();
        foreach ($lots as $i => $lot) {
            $this->db->insert('notice_lot', ['notice_id' => $id, 'lot_number' => (string) ($i + 1), 'position' => $i, 'title' => $lot]);
        }
    }

    private function pipeline(): EmbeddingPipeline
    {
        return new EmbeddingPipeline($this->embedder, new VectorStore($this->db), new TextPreparer(), $this->clock, new NullLogger());
    }
}
