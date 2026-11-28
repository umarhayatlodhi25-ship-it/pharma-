<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\URL;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        if (file_exists(app_path('helpers.php'))) {
            require_once app_path('helpers.php');
        }

        \Illuminate\Database\Connection::resolverFor('pgsql', function ($connection, $database, $prefix = '', array $config = []) {
            return new \App\Database\PostgresConnection($connection, $database, $prefix, $config);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (app()->environment('production') && env('FORCE_HTTPS', false)) {
            URL::forceScheme('https');
        }

        \Illuminate\Support\Facades\Event::listen(function (\Illuminate\Database\Events\ConnectionEstablished $event) {
            if ($event->connection->getDriverName() === 'pgsql') {
                $event->connection->getPdo()->setAttribute(\PDO::ATTR_EMULATE_PREPARES, true);
            }
        });

        // Schema changes for medicines.deleted_at and product_audit_logs are
        // handled exclusively by their migrations. Do not execute DDL while
        // booting normal HTTP requests, especially on serverless deployments.

        // Share account profile only with views that actually use it.
        // Loading it for every view (including public login pages) establishes
        // a database connection and runs an unnecessary singleton lookup.
        \Illuminate\Support\Facades\View::composer([
            'livewire.pos.pos-counter',
            'admin.sales.receipt',
            'admin.purchases.pdf',
            'admin.purchases.print',
        ], function ($view) {
            try {
                if (\Illuminate\Support\Facades\Schema::hasTable('account_profiles')) {
                    $view->with('accountProfile', account_profile());
                }
            } catch (\Throwable $e) {
                // Ignore during early migrations / setups
            }
        });
    }
}