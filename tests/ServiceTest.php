<?php

declare(strict_types=1);

use SharpAPI\BankStatementParser\BankStatementParserService;

it('waits up to 900 seconds by default', function () {
    expect((new BankStatementParserService)->getApiJobStatusPollingWait())->toBe(900);
});

it('reads the polling settings from config', function () {
    config([
        'sharpapi-bank-statement-parser.api_job_status_polling_wait' => 1200,
        'sharpapi-bank-statement-parser.api_job_status_polling_interval' => 7,
    ]);

    $service = new BankStatementParserService;

    expect($service->getApiJobStatusPollingWait())->toBe(1200)
        ->and($service->getApiJobStatusPollingInterval())->toBe(7);
});

it('reads the base URL from config', function () {
    config(['sharpapi-bank-statement-parser.base_url' => 'https://mock.sharpapi.test/api/v1']);

    expect((new BankStatementParserService)->getApiBaseUrl())->toBe('https://mock.sharpapi.test/api/v1');
});

it('leaves the custom polling interval off by default', function () {
    expect((new BankStatementParserService)->isUseCustomInterval())->toBeFalse();
});

it('applies the use-polling-interval flag from config', function () {
    config(['sharpapi-bank-statement-parser.api_job_status_use_polling_interval' => true]);

    expect((new BankStatementParserService)->isUseCustomInterval())->toBeTrue();
});

it('throws a clear exception when the API key is missing', function () {
    config(['sharpapi-bank-statement-parser.api_key' => null]);

    new BankStatementParserService;
})->throws(InvalidArgumentException::class, 'SHARP_API_KEY');
