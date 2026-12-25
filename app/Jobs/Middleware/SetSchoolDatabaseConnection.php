<?php

namespace App\Jobs\Middleware;

use App\Services\SchoolDatabaseManager;
use Closure;

class SetSchoolDatabaseConnection
{
    public function __construct(
        private readonly ?string $database = null,
        private readonly ?string $connection = null,
        private readonly bool $verifySchema = true,
    ) {}

    public function handle(object $job, Closure $next): void
    {
        $databaseManager = app(SchoolDatabaseManager::class);
        $targetDatabase = $this->database ?? (property_exists($job, 'schoolDatabase') ? $job->schoolDatabase : null);
        $connectionName = $this->connection ?? (property_exists($job, 'databaseConnection') ? $job->databaseConnection : null);

        if (! is_string($targetDatabase) || $targetDatabase === '') {
            $next($job);

            return;
        }

        if (! $databaseManager->isSchoolConnection($connectionName)) {
            $next($job);

            return;
        }

        $databaseManager->runOnDatabase(
            $targetDatabase,
            static function () use ($job, $next): void {
                $next($job);
            },
            $connectionName,
            $this->verifySchema,
        );
    }
}
