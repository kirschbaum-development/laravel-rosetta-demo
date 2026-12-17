<?php

namespace App\Providers;

use App\Crm\DemoDatabase;
use App\Jobs\FindDuplicateContacts;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Rosetta\Facades\Rosetta;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (config('app.cloud_demo')) {
            config([
                'database.connections.crm' => config('database.connections.pgsql'),
                'session.driver' => 'cookie',
                'session.secure' => true,
                'cache.default' => 'redis',
                'database.redis.cache.database' => 0,
                'queue.failed.driver' => 'null',
            ]);
        }

        Rosetta::handleHere(FindDuplicateContacts::class);
        Event::listen(CommandStarting::class, DemoDatabase::beforeMigration(...));
    }
}
