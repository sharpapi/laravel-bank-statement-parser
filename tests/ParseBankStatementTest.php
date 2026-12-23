<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use SharpAPI\BankStatementParser\BankStatementParserService;
use SharpAPI\BankStatementParser\Exceptions\BankStatementResultExpiredException;
use SharpAPI\Core\Client\SharpApiClient;
use SharpAPI\Core\Exceptions\ApiClientException;
use SharpAPI\Core\Exceptions\ApiException;

const STATUS_URL = 'https://sharpapi.com/api/v1/finance/parse_bank_statement/job/status/abc-123';

/**
 * A service whose private core Guzzle client is swapped for a mocked one.
 *
 * @param  array<int, Response>  $responses
 */
function mockedService(array $responses, array &$history = []): BankStatementParserService
{
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));

    $service = new BankStatementParserService;
    (new ReflectionClass(SharpApiClient::class))->getProperty('client')
        ->setValue($service, new Client(['handler' => $stack]));

    return $service;
}

function jobResponse(string $status, mixed $result): Response
{
    return new Response(200, [], json_encode([
        'data' => [
            'id' => 'abc-123',
            'type' => 'api_job_result',
            'attributes' => [
                'status' => $status,
                'type' => 'finance_parse_bank_statement',
                'result' => $result,
            ],
        ],
    ]));
}

beforeEach(function () {
    $this->statementPath = sys_get_temp_dir().'/sharpapi-statement-'.uniqid().'.csv';
    file_put_contents($this->statementPath, "date,description,amount\n2026-11-03,Cloud hosting,-42.10\n");
    $this->history = [];
});

afterEach(function () {
    @unlink($this->statementPath);
});

it('uploads the statement as multipart and returns the status URL', function () {
    $service = mockedService([new Response(202, [], json_encode(['status_url' => STATUS_URL]))], $this->history);

    expect($service->parseBankStatement($this->statementPath))->toBe(STATUS_URL);

    $request = $this->history[0]['request'];
    $body = (string) $request->getBody();

    expect($request->getMethod())->toBe('POST')
        ->and((string) $request->getUri())->toBe('https://sharpapi.com/api/v1/finance/parse_bank_statement')
        ->and($request->getHeaderLine('Content-Type'))->toStartWith('multipart/form-data')
        ->and($request->getHeaderLine('User-Agent'))->toBe('SharpAPILaravelBankStatementParser/1.0.0')
        ->and($body)->toContain('name="file"; filename="'.basename($this->statementPath).'"')
        ->and($body)->toContain('Cloud hosting')
        ->and($body)->not->toContain('name="categories"');
});

it('sends categories as a JSON string when given', function () {
    $service = mockedService([new Response(202, [], json_encode(['status_url' => STATUS_URL]))], $this->history);

    $service->parseBankStatement($this->statementPath, ['Travel', 'Payroll', 'Café']);

    expect((string) $this->history[0]['request']->getBody())
        ->toMatch('/name="categories".*?\r\n\r\n\["Travel","Payroll","Café"\]\r\n/s');
});

it('surfaces a 402 refusal with both quota numbers', function () {
    $service = mockedService([new Response(402, [], json_encode([
        'message' => 'Parsing this statement needs about 5000 words, but only 1200 words are left in your monthly quota.',
        'reason' => 'insufficient_quota',
        'estimated_words' => 5000,
        'remaining_words' => 1200,
    ]))]);

    try {
        $service->parseBankStatement($this->statementPath);
        $this->fail('Expected an ApiClientException.');
    } catch (ApiClientException $e) {
        expect($e->getStatusCode())->toBe(402)
            ->and($e->getMessage())->toStartWith('Parsing this statement needs about 5000 words')
            ->and($e->getReason())->toBe('insufficient_quota')
            ->and($e->getEstimatedWords())->toBe(5000)
            ->and($e->getRemainingWords())->toBe(1200);
    }
});

it('surfaces a 422 refusal with the API message', function () {
    $service = mockedService([new Response(422, [], json_encode(['message' => 'The statement has more than 50 pages.']))]);

    $service->parseBankStatement($this->statementPath);
})->throws(ApiClientException::class, 'The statement has more than 50 pages.');

it('returns a failed job instead of throwing', function () {
    $job = mockedService([jobResponse('failed', null)])->fetchResults(STATUS_URL);

    expect($job->status)->toBe('failed')
        ->and($job->id)->toBe('abc-123');
});

it('throws when the result has expired', function () {
    $service = mockedService([jobResponse('success', [
        'expired' => true,
        'message' => 'This result was deleted after the retention period of this endpoint. Run the job again to get a new result.',
    ])]);

    try {
        $service->fetchResults(STATUS_URL);
        $this->fail('Expected a BankStatementResultExpiredException.');
    } catch (BankStatementResultExpiredException $e) {
        expect($e)->toBeInstanceOf(ApiException::class)
            ->and($e->getMessage())->toBe('Bank statement results are deleted after 7 days. Run the job again.')
            ->and($e->getJob()->id)->toBe('abc-123');
    }
});

it('returns an unbalanced statement as a success', function () {
    $job = mockedService([jobResponse('success', [
        'transactions' => [
            ['date' => '2026-11-03', 'description' => 'Cloud hosting', 'amount' => -42.1, 'category' => 'software_subscriptions'],
        ],
        'reconciliation' => ['balanced' => false, 'difference' => 12.5, 'suspect_pages' => [2]],
    ])])->fetchResults(STATUS_URL);

    $result = json_decode((string) $job->getResultJson(), true);

    expect($job->status)->toBe('success')
        ->and($result['reconciliation']['balanced'])->toBeFalse()
        ->and($result['reconciliation']['suspect_pages'])->toBe([2])
        ->and($result['transactions'][0]['amount'])->toBe(-42.1);
});
