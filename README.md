# Laravel Rosetta demo: one job, three workers

Use [Rosetta](https://github.com/kirschbaum-development/laravel-rosetta) to run
the same Laravel job in PHP, Go and Rust. Pick a worker in the dashboard, then
compare how long it takes to find duplicates among 20,000 generated contacts.
You can check that all three produce exactly the same pairs and scores.

![Dashboard showing PHP, Go and Rust matching times for 17,312,117 comparisons](dashboard.jpg)

## Quick start

Install PHP 8.3+ with PhpRedis, PDO PostgreSQL and PDO SQLite, Composer,
Go 1.27, Rust 1.99+ with Cargo, and Docker Compose v2. The scripts use Bash.
Compose runs PostgreSQL and Redis. The three apps run on your machine.

```bash
git clone https://github.com/kirschbaum-development/laravel-rosetta-demo.git
cd laravel-rosetta-demo
docker compose up -d --wait
bin/setup
bin/demo
```

Open <http://localhost:8800>. Choose **Find duplicates in PHP**, wait for
`finished`, then repeat for **Go** and **Rust**. Compare the **Matching**
column in History. For a shorter first run, use `CRM_CONTACTS=1500 bin/setup`
instead of `bin/setup`.

Press Ctrl-C to stop the dashboard and workers. Restart with `bin/demo`
to keep your history. `docker compose stop` stops the services;
`docker compose up -d --wait` starts them again.

## How it works

Only [the PHP app](apps/php/composer.json) needs Rosetta. `bin/setup` installs
the [Packagist release](https://packagist.org/packages/kirschbaum-development/laravel-rosetta)
with Composer. You don't need a checkout of the package.

The [controller](apps/php/app/Http/Controllers/DuplicatesController.php)
creates a run in PostgreSQL. The button chooses the Redis queue (`php`, `go`
or `rust`), while the job name and payload stay the same:

```php
FindDuplicateContacts::dispatch($runId)->onQueue($engine)->send();
```

1. The [PHP job](apps/php/app/Jobs/FindDuplicateContacts.php) implements `PortableJob`.
   Rosetta maps `$runId` to `run_id` in the `find-duplicate-contacts` job.
   Only the run ID travels in the job data, for example `{"run_id":42}`.
2. The [PHP handler](apps/php/app/Providers/AppServiceProvider.php),
   [Go worker](apps/go/jobs/find_duplicate_contacts.go) or
   [Rust worker](apps/rust/src/jobs/find_duplicate_contacts.rs) claims the run
   and loads the same contacts from PostgreSQL.
3. The worker compares names starting with the same letter and saves pairs
   scoring at least 0.93 on Jaro–Winkler similarity. The dashboard reads the
   results from PostgreSQL. See the matching code in
   [PHP](apps/php/app/Crm/DuplicateFinder.php), [Go](apps/go/crm/duplicates.go)
   and [Rust](apps/rust/src/crm/mod.rs).

## Local services and data

The [Compose file](compose.yaml) binds only to loopback. To run without Docker,
start disposable PostgreSQL at `127.0.0.1:15432` as `postgres` without a password
and Redis at `127.0.0.1:16379` with databases 6 (demo) and 13 (parity) available.

**Setup reseeds the CRM**, replacing contacts, runs and pairs. Reserve
`rosetta_crm`, `rosetta_go`, `rosetta_rust` and their `_test` counterparts
for this example. Wait for queued and running jobs to finish before rerunning
setup. The seeder refuses to replace active demo runs. Contact IDs restart
for reproducible comparisons; run IDs keep increasing so old queue messages
cannot pick up a new search.

### Database setup

`bin/setup` migrates the workers against fixed local URLs. PHP records its
framework migrations in SQLite and the CRM migration in PostgreSQL. To run
just those migrations from `apps/php` after setup, use both commands:

```bash
php artisan migrate --database=sqlite --path=database/migrations/sqlite
php artisan migrate --database=crm --path=database/migrations/2026_12_07_000001_create_crm_tables.php
```

Use `APP_ENV=local` with `rosetta_crm` for the demo. The migration and seed
guards check the effective host and database, including `CRM_DATABASE_URL`
overrides. Only loopback hosts are accepted. Leave URL query options unset.

## Benchmark

The latest run for each worker in the screenshot above used the default seed:

| Worker | Matching time | Duplicate pairs | Checksum |
| --- | ---: | ---: | ---: |
| PHP | 86.208 s | 181,231 | 892659851 |
| Go | 2.980 s | 181,231 | 892659851 |
| Rust | 3.063 s | 181,231 | 892659851 |

These are single runs. Matching excludes queue wait, database reads and writes.
To benchmark on your own machine:

The deterministic seed creates 20,000 contacts and 17,312,117 candidate
pairs. For a quick smoke test use `CRM_CONTACTS=1500 bin/setup` instead.

1. Run one worker at a time. Warm each up once, then take the median of
   three runs per language on the same machine with the same seed.
2. Compare **Matching** for the algorithm alone. **Total** includes queue
   wait, reads and writes; timestamps have second-level precision. The
   dashboard shows the last 12 runs.
3. Compare duplicate counts and checksums. The reference seed produced
   181,231 matches and checksum `892659851`. The checksum covers ordered
   pair IDs, not scores. Use the parity suite for an exact comparison.

To verify the full dataset, open `docker compose exec postgres psql -U postgres -d rosetta_crm` and substitute the three finished run IDs from History below. `matching_pairs` should be 181,231 and `differences` should be zero. This compares both contact IDs and the stored score, including missing or repeated pairs.

```sql
WITH results AS (
    SELECT contact_id, duplicate_id, score, COUNT(*) AS copies,
           COUNT(DISTINCT dedupe_run_id) AS runs
    FROM duplicate_pairs
    WHERE dedupe_run_id IN (1, 2, 3)
    GROUP BY contact_id, duplicate_id, score
)
SELECT COUNT(*) FILTER (WHERE runs = 3 AND copies = 3) AS matching_pairs,
       COUNT(*) FILTER (WHERE runs <> 3 OR copies <> 3) AS differences
FROM results;
```

## Check parity

After setup, from the repository root:

```bash
cd apps/php
vendor/bin/phpunit
ROSETTA_WORKER_GO="$PWD/../go/worker-go" \
ROSETTA_WORKER_RUST="$PWD/../rust/target/release/rust-app" \
vendor/bin/phpunit -c phpunit.parity.xml
```

The [parity suite](apps/php/tests/Parity/FindDuplicateContactsParityTest.php)
reseeds `rosetta_crm_test` with 1,500 contacts plus three known cases. It
compares run metadata, every ordered pair and the stored score against PHP,
then checks failure handling for an empty name. Omit the two binary overrides
to rebuild from source. Run the worker unit tests with `go test ./...` in
`apps/go` and `cargo test --locked --release --lib` in `apps/rust`.

For an isolated test run, set `CRM_DB_DATABASE=rosetta_custom_crm_test`,
`GO_TEST_DATABASE_URL` and `RUST_TEST_DATABASE_URL` before invoking PHPUnit.
Use separate local `rosetta_*_test` databases and migrate the two worker
databases first. In `testing`, the demo database itself is rejected. If
`CRM_DATABASE_URL` is set, its resolved credentials, host, port and database
also determine the CRM connection passed to both workers.
