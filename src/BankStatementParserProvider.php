<?php

declare(strict_types=1);

namespace SharpAPI\BankStatementParser;

use Illuminate\Support\ServiceProvider;

/**
 * @api
 */
class BankStatementParserProvider extends ServiceProvider
{
    /**
     * Bootstrap the application services.
     */
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/sharpapi-bank-statement-parser.php' => config_path('sharpapi-bank-statement-parser.php'),
            ], 'sharpapi-bank-statement-parser');
        }
    }

    /**
     * Register the application services.
     */
    public function register(): void
    {
        // Merge the package configuration with the app configuration.
        $this->mergeConfigFrom(
            __DIR__.'/../config/sharpapi-bank-statement-parser.php', 'sharpapi-bank-statement-parser'
        );
    }
}
