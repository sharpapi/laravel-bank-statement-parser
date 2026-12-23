<?php

declare(strict_types=1);

namespace SharpAPI\BankStatementParser;

use GuzzleHttp\Exception\GuzzleException;
use InvalidArgumentException;
use SharpAPI\BankStatementParser\Exceptions\BankStatementResultExpiredException;
use SharpAPI\Core\Client\SharpApiClient;
use SharpAPI\Core\DTO\SharpApiJob;
use SharpAPI\Core\Enums\SharpApiJobStatusEnum;
use SharpAPI\Core\Exceptions\ApiClientException;
use SharpAPI\Core\Exceptions\ApiException;

/**
 * @api
 */
class BankStatementParserService extends SharpApiClient
{
    /**
     * Initializes a new instance of the class.
     *
     * @throws InvalidArgumentException if the API key is empty.
     */
    public function __construct()
    {
        parent::__construct(config('sharpapi-bank-statement-parser.api_key'));
        $this->setUseCustomInterval((bool) config('sharpapi-bank-statement-parser.api_job_status_use_polling_interval', false));
        $this->setApiBaseUrl(
            config(
                'sharpapi-bank-statement-parser.base_url',
                'https://sharpapi.com/api/v1'
            )
        );
        $this->setApiJobStatusPollingInterval(
            (int) config(
                'sharpapi-bank-statement-parser.api_job_status_polling_interval',
                10)
        );
        // A 50-page scan goes through OCR first, so the default wait is 900 s instead of 180 s.
        $this->setApiJobStatusPollingWait(
            (int) config(
                'sharpapi-bank-statement-parser.api_job_status_polling_wait',
                900)
        );
        $this->setUserAgent('SharpAPILaravelBankStatementParser/1.0.0');
    }

    /**
     * Uploads a bank statement and returns the async status URL.
     *
     * Supported files: text or scanned PDF, JPG/PNG/TIF photo or scan, or a CSV export;
     * max 20 MB and 50 pages (CSV: 10,000 rows).
     *
     * @param  string  $filePath  Local path of the statement.
     * @param  array<int, string>  $categories  Up to 50 of your own categories (e.g. your chart of accounts)
     *                                          that replace the built-in list. Sent only when not empty.
     * @return string The status URL to pass to fetchResults().
     *
     * @throws ApiClientException 402 when the quota cannot cover the statement (see getEstimatedWords() /
     *                            getRemainingWords()), 422 for an unsupported or unreadable file, a CSV
     *                            without rows, more than 50 pages or more than 50 categories.
     * @throws ApiException|GuzzleException
     *
     * @api
     */
    public function parseBankStatement(string $filePath, array $categories = []): string
    {
        $data = [];
        if ($categories !== []) {
            // Multipart fields are strings, so the list is sent as a JSON array string.
            $data['categories'] = json_encode(array_values($categories), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }

        $response = $this->makeRequest('POST', '/finance/parse_bank_statement', $data, $filePath);

        return $this->parseStatusUrl($response);
    }

    /**
     * Polls the job until it finishes.
     *
     * A failed job is returned, not thrown: check `$job->status`. A statement that does not
     * add up still succeeds with `reconciliation.balanced: false`, so check `balanced` and
     * `suspect_pages` in the result.
     *
     * @throws BankStatementResultExpiredException when the result was already deleted (7 days after the job was created).
     * @throws ApiException|GuzzleException
     *
     * @api
     */
    public function fetchResults(string $statusUrl): SharpApiJob
    {
        $job = parent::fetchResults($statusUrl);

        if ($job->status === SharpApiJobStatusEnum::SUCCESS->value && ($job->result->expired ?? false) === true) {
            throw new BankStatementResultExpiredException($job);
        }

        return $job;
    }
}
