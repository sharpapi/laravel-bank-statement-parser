<?php

declare(strict_types=1);

namespace SharpAPI\BankStatementParser\Tests;

use Illuminate\Foundation\Application;
use Orchestra\Testbench\TestCase as Orchestra;
use SharpAPI\BankStatementParser\BankStatementParserProvider;

abstract class TestCase extends Orchestra
{
    /**
     * @param  Application  $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [BankStatementParserProvider::class];
    }

    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('sharpapi-bank-statement-parser.api_key', 'test-key');
    }
}
