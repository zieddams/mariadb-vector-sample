# Semantic search on native MariaDB vectors, in PHP

This is a sample from a larger personal project: a Symfony application that alerts small businesses in
Tunisia about public tenders. This part turns each tender title into a vector, stores it in MariaDB, and
finds the tenders closest to a phrase.

It is shared so the code can be read and discussed. The rest of the application is private.

## Where to start

| File | What it does |
|---|---|
| `src/Embedding/EmbeddingPipeline.php` | Batches, retries, stop time, and resuming a stopped run |
| `src/Embedding/VectorStore.php` | All the SQL, in one class |
| `src/Doctrine/VectorType.php` | The MariaDB `VECTOR(n)` column as a PHP list of floats |
| `src/Embedding/OllamaEmbedder.php` | The HTTP call to the model, with checks on every answer |
| `tests/Embedding/EmbeddingPipelineTest.php` | The behaviour, against a real MariaDB |

## Decisions

- **Vectors stay in MariaDB.** The application already uses it, so there is no second database to run and back up.
- **One class owns the vector tables.** The search engine can be replaced without touching the rest.
- **Hand-written SQL with bound parameters.** The ORM cannot map `VECTOR` columns.
- **Each distinct text is embedded once.** The model is the slow part, and many tenders repeat the same titles.
- **A run can stop and start again.** What is stored stays, and the next run skips it.
- **Raw vectors are kept.** The centred ones can be computed again at any time.

## Limits

- The search is exact, with no vector index. It reads every candidate row.
- `embedNotices()` checks its stop time between batches, so one slow request can run past it.
- The schema here is smaller than the real one. `schema.sql` says what was left out.

## How AI was used

I built this project with Claude Code. I decide the architecture, set the project rules, review the changes
and test before release.

## Run it

You need PHP 8.4 or later. The database tests also need MariaDB 11.7 or later; without `DATABASE_URL` they are
skipped. They only create temporary tables.

```
composer install
DATABASE_URL="mysql://user:password@127.0.0.1:3306/sample?charset=utf8mb4" composer qa
```

`composer qa` runs the code style check, PHPStan at level 8 and the tests.
