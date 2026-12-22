<?php

declare(strict_types=1);

namespace App\Embedding;

use App\Doctrine\VectorType;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * The only code that reads and writes the embedding tables: text_vector, notice_text,
 * embedding_mean. Plain DBAL, because Doctrine's ORM cannot map VECTOR columns.
 */
final class VectorStore
{
    private const DATETIME = 'Y-m-d H:i:s';

    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * Notices to embed, in id order, from $afterId on. Test notices are left out: they are never sent.
     *
     * @return list<array{id: int, title_fr: ?string, title_ar: ?string}>
     */
    public function noticesToEmbed(int $afterId, int $limit, bool $withDetailsOnly, ?\DateTimeImmutable $publishedSince): array
    {
        $sql = 'SELECT id, title_fr, title_ar FROM notice WHERE id > ? AND is_test = 0';
        $params = [$afterId];
        if ($withDetailsOnly) {
            $sql .= " AND details_status = 'ok'";
        }
        if (null !== $publishedSince) {
            $sql .= ' AND published_at >= ?';
            $params[] = self::utc($publishedSince);
        }
        $rows = $this->db->fetchAllAssociative($sql.' ORDER BY id LIMIT '.$limit, $params);

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'title_fr' => self::nullableString($r['title_fr']),
            'title_ar' => self::nullableString($r['title_ar']),
        ], $rows);
    }

    /**
     * @param list<int> $noticeIds
     *
     * @return array<int, list<array{lot_number: string, title: ?string}>>
     */
    public function lotTitles(array $noticeIds): array
    {
        if ([] === $noticeIds) {
            return [];
        }
        $lots = [];
        $rows = $this->db->fetchAllAssociative(
            'SELECT notice_id, lot_number, title FROM notice_lot WHERE notice_id IN (?) ORDER BY notice_id, position',
            [$noticeIds],
            [ArrayParameterType::INTEGER],
        );
        foreach ($rows as $row) {
            $lots[(int) $row['notice_id']][] = ['lot_number' => (string) $row['lot_number'], 'title' => self::nullableString($row['title'])];
        }

        return $lots;
    }

    /**
     * @param list<array{int, PreparedText}> $links notice id and text
     */
    public function link(array $links): void
    {
        foreach (array_chunk($links, 500) as $chunk) {
            $values = [];
            $params = [];
            foreach ($chunk as [$noticeId, $text]) {
                $values[] = '(?, ?, ?, ?)';
                array_push($params, $noticeId, $text->hash, $text->kind, $text->lotNumber);
            }
            $this->db->executeStatement('INSERT IGNORE INTO notice_text (notice_id, text_hash, kind, lot_number) VALUES '.implode(', ', $values), $params);
        }
    }

    /**
     * @param list<string> $hashes
     *
     * @return list<string> the hashes that have no vector yet for this model
     */
    public function missing(string $model, array $hashes): array
    {
        if ([] === $hashes) {
            return [];
        }
        $known = array_flip(array_map('strval', $this->db->fetchFirstColumn(
            'SELECT text_hash FROM text_vector WHERE model = ? AND text_hash IN (?)',
            [$model, $hashes],
            [ParameterType::STRING, ArrayParameterType::STRING],
        )));

        return array_values(array_filter($hashes, static fn (string $h): bool => !isset($known[$h])));
    }

    /**
     * @param array<string, array{text: string, raw: list<float>}> $texts by hash; raw vectors are unit vectors
     */
    public function save(string $model, array $texts, ?MeanVector $mean, \DateTimeImmutable $now): void
    {
        foreach ($texts as $hash => $text) {
            $centred = null === $mean ? null : VectorMath::centre($text['raw'], $mean->vector);
            $this->db->executeStatement(
                'INSERT IGNORE INTO text_vector (model, text_hash, text, raw, centred, mean_version, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$model, $hash, $text['text'], VectorType::pack($text['raw']), null === $centred ? null : VectorType::pack($centred), $mean?->version, self::utc($now)],
                [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY, null === $centred ? ParameterType::NULL : ParameterType::BINARY, null === $mean ? ParameterType::NULL : ParameterType::INTEGER, ParameterType::STRING],
            );
        }
    }

    public function currentMean(string $model): ?MeanVector
    {
        $row = $this->db->fetchAssociative('SELECT version, model, mean_vector, text_count, window_from, window_to FROM embedding_mean WHERE model = ? ORDER BY version DESC LIMIT 1', [$model]);
        if (false === $row) {
            return null;
        }

        return new MeanVector(
            (int) $row['version'],
            (string) $row['model'],
            VectorType::unpack((string) $row['mean_vector']),
            (int) $row['text_count'],
            new \DateTimeImmutable((string) $row['window_from'], new \DateTimeZone('UTC')),
            new \DateTimeImmutable((string) $row['window_to'], new \DateTimeZone('UTC')),
        );
    }

    public function nextMeanVersion(): int
    {
        return 1 + (int) $this->db->fetchOne('SELECT COALESCE(MAX(version), 0) FROM embedding_mean');
    }

    public function saveMean(MeanVector $mean, \DateTimeImmutable $now): void
    {
        $this->db->executeStatement(
            'INSERT INTO embedding_mean (version, model, computed_at, window_from, window_to, text_count, mean_vector) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$mean->version, $mean->model, self::utc($now), self::utc($mean->from), self::utc($mean->to), $mean->count, VectorType::pack($mean->vector)],
            [ParameterType::INTEGER, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER, ParameterType::BINARY],
        );
    }

    /**
     * Raw vectors of the distinct titles of notices published in [$from, $to), tests left out.
     *
     * @return iterable<list<float>>
     */
    public function titleVectors(string $model, \DateTimeImmutable $from, \DateTimeImmutable $to): iterable
    {
        $result = $this->db->executeQuery(
            "SELECT tv.raw FROM text_vector tv WHERE tv.model = ? AND tv.text_hash IN (
                SELECT nt.text_hash FROM notice_text nt JOIN notice n ON n.id = nt.notice_id
                WHERE nt.kind = 'title' AND n.is_test = 0 AND n.published_at >= ? AND n.published_at < ?)",
            [$model, self::utc($from), self::utc($to)],
        );
        while (false !== $raw = $result->fetchOne()) {
            yield VectorType::unpack((string) $raw);
        }
    }

    /**
     * @return list<array{hash: string, raw: list<float>}> in hash order, after $afterHash
     */
    public function rawVectors(string $model, string $afterHash, int $limit): array
    {
        $rows = $this->db->fetchAllAssociative('SELECT text_hash, raw FROM text_vector WHERE model = ? AND text_hash > ? ORDER BY text_hash LIMIT '.$limit, [$model, $afterHash]);

        return array_map(static fn (array $r): array => ['hash' => (string) $r['text_hash'], 'raw' => VectorType::unpack((string) $r['raw'])], $rows);
    }

    /**
     * @param array<string, list<float>> $centred by hash
     */
    public function saveCentred(string $model, array $centred, int $meanVersion): void
    {
        $this->db->transactional(function () use ($model, $centred, $meanVersion): void {
            foreach ($centred as $hash => $vector) {
                $this->db->executeStatement(
                    'UPDATE text_vector SET centred = ?, mean_version = ? WHERE model = ? AND text_hash = ?',
                    [VectorType::pack($vector), $meanVersion, $model, $hash],
                    [ParameterType::BINARY, ParameterType::INTEGER, ParameterType::STRING, ParameterType::STRING],
                );
            }
        });
    }

    /**
     * Vectors by hash, raw or centred. Hashes without a vector are left out.
     *
     * @param list<string> $hashes
     *
     * @return array<string, list<float>>
     */
    public function vectors(string $model, array $hashes, bool $centred): array
    {
        $vectors = [];
        foreach (array_chunk(array_values(array_unique($hashes)), 1000) as $chunk) {
            $rows = $this->db->fetchAllAssociative(
                'SELECT text_hash, '.($centred ? 'centred' : 'raw').' AS v FROM text_vector WHERE model = ? AND text_hash IN (?)',
                [$model, $chunk],
                [ParameterType::STRING, ArrayParameterType::STRING],
            );
            foreach ($rows as $row) {
                if (null !== $row['v']) {
                    $vectors[(string) $row['text_hash']] = VectorType::unpack((string) $row['v']);
                }
            }
        }

        return $vectors;
    }

    /**
     * The texts linked to these notices.
     *
     * @param list<int> $noticeIds
     *
     * @return array<int, list<array{hash: string, kind: string, lot_number: ?string}>>
     */
    public function noticeTexts(array $noticeIds): array
    {
        $texts = [];
        foreach (array_chunk($noticeIds, 1000) as $chunk) {
            $rows = $this->db->fetchAllAssociative('SELECT notice_id, text_hash, kind, lot_number FROM notice_text WHERE notice_id IN (?)', [$chunk], [ArrayParameterType::INTEGER]);
            foreach ($rows as $row) {
                $texts[(int) $row['notice_id']][] = ['hash' => (string) $row['text_hash'], 'kind' => (string) $row['kind'], 'lot_number' => self::nullableString($row['lot_number'])];
            }
        }

        return $texts;
    }

    /**
     * For one query vector, the best cosine per notice over its linked texts (exact search, no vector index).
     *
     * @param list<float>    $query
     * @param list<int>|null $noticeIds null = every notice that has texts
     *
     * @return array<int, float> notice id => best cosine
     */
    public function bestPerNotice(string $model, array $query, bool $centred, bool $titlesOnly, ?array $noticeIds = null): array
    {
        $column = $centred ? 'tv.centred' : 'tv.raw';
        $sql = 'SELECT nt.notice_id, MIN(VEC_DISTANCE_COSINE('.$column.', ?)) AS d FROM notice_text nt JOIN text_vector tv ON tv.model = ? AND tv.text_hash = nt.text_hash';
        $params = [VectorType::pack($query), $model];
        $types = [ParameterType::BINARY, ParameterType::STRING];
        $where = [$column.' IS NOT NULL'];
        if ($titlesOnly) {
            $where[] = "nt.kind = 'title'";
        }
        if (null !== $noticeIds) {
            $where[] = 'nt.notice_id IN (?)';
            $params[] = $noticeIds;
            $types[] = ArrayParameterType::INTEGER;
        }
        $rows = $this->db->fetchAllKeyValue($sql.' WHERE '.implode(' AND ', $where).' GROUP BY nt.notice_id', $params, $types);

        $best = [];
        foreach ($rows as $noticeId => $distance) {
            $best[(int) $noticeId] = 1.0 - (float) $distance;
        }

        return $best;
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format(self::DATETIME);
    }

    private static function nullableString(mixed $value): ?string
    {
        return null === $value || '' === $value ? null : (string) $value;
    }
}
