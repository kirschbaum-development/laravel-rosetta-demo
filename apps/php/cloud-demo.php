<?php

// CLI only. Create the isolated Cloud fixture once, without invoking the
// destructive local seeder or changing its local-only migration guards.
use Database\Seeders\ContactSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/vendor/autoload.php';
$app = require __DIR__.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// This script runs outside Artisan. Make Cloud fail the command on exceptions.
set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, 'Cloud demo command failed: '.$error::class.PHP_EOL);
    report($error);
    exit(1);
});

$db = DB::connection('crm');
if (! config('app.cloud_demo') || ! $app->environment('production')
    || $db->getDriverName() !== 'pgsql' || $db->getDatabaseName() !== 'rosetta_smoke'
    || $db->selectOne('select current_database() as name')->name !== 'rosetta_smoke') {
    throw new RuntimeException('Expected the isolated Cloud demo database.');
}

if (($argv[1] ?? '') === 'init') {
    $db->transaction(function () use ($db) {
        $db->statement('SELECT pg_advisory_xact_lock(853211)');
        $schema = $db->getSchemaBuilder();
        if ($schema->hasTable('contacts')) {
            if (! $schema->hasTable('dedupe_runs') || ! $schema->hasTable('duplicate_pairs')
                || $db->table('contacts')->count() !== 20000) {
                throw new RuntimeException('Unexpected existing CRM data.');
            }

            return;
        }
        $migration = require __DIR__.'/database/migrations/2026_12_07_000001_create_crm_tables.php';
        $migration->up();
        (new ContactSeeder)->insertContacts($db, 20000);
    });
    echo 'Contacts: '.$db->table('contacts')->count().PHP_EOL;
    exit;
}

if (($argv[1] ?? '') !== 'verify' || count($argv) !== 5) {
    throw new RuntimeException('Use init or verify PHP_ID RUST_ID GO_ID.');
}

$ids = array_map('intval', array_slice($argv, 2));
$runs = $db->table('dedupe_runs')->whereIn('id', $ids)->get()->keyBy('id');
foreach (['php', 'rust', 'go'] as $index => $engine) {
    $run = $runs->get($ids[$index]);
    if ($run?->engine !== $engine || $run->status !== 'finished' || (int) $run->contacts !== 20000
        || (int) $run->compared !== 17312117 || (int) $run->duplicates !== 181231 || (int) $run->checksum !== 892659851) {
        throw new RuntimeException("Unexpected {$engine} result.");
    }
    echo "{$engine} #{$run->id} matching: {$run->compute_ms} ms".PHP_EOL;
}
$result = $db->selectOne(<<<'SQL'
    WITH results AS (
        SELECT contact_id, duplicate_id, score, count(*) AS copies, count(DISTINCT dedupe_run_id) AS runs
        FROM duplicate_pairs WHERE dedupe_run_id IN (?, ?, ?)
        GROUP BY contact_id, duplicate_id, score
    )
    SELECT count(*) FILTER (WHERE runs = 3 AND copies = 3) AS matching_pairs,
           count(*) FILTER (WHERE runs <> 3 OR copies <> 3) AS differences
    FROM results
    SQL, $ids);
echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
exit((int) $result->matching_pairs === 181231 && (int) $result->differences === 0 ? 0 : 1);
