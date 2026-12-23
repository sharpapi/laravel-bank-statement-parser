---
name: sharpapi-bank-statement-parser
description: Parse bank statements (PDF, scans, photos, CSV) into categorized transactions with a balance check using sharpapi/laravel-bank-statement-parser (BankStatementParserService::parseBankStatement, fetchResults, SharpApiJob, BankStatementResultExpiredException, config/sharpapi-bank-statement-parser.php). Use when importing bank transactions, mapping them to your own categories or chart of accounts, checking reconciliation.balanced / suspect_pages, running the parse in a queued job, handling quota (402) or file (422) refusals, expired results, or mocking the parser in tests.
---

# SharpAPI Bank Statement Parser

## When to use this skill

- Turning an uploaded bank statement into transactions (date, description, counterparty, signed amount, category) plus account details and balances.
- Mapping transactions to the app's own categories (e.g. a chart of accounts).
- Deciding whether a parsed statement can be booked (`reconciliation.balanced`, `suspect_pages`).
- Writing the queued job that submits the file and waits for the result.
- Handling a 402/422 refusal, a failed job, an expired result or a polling timeout.
- Mocking the parser in feature tests.

Supported files: text PDF, scanned PDF, `jpg`/`png`/`tif` photo or scan, `csv` export. Max 20 MB, 50 pages, CSV max 10,000 rows, max 50 custom categories. Anything else is refused with a 422 before a job exists.

## Install / config

1. `composer require sharpapi/laravel-bank-statement-parser`. The provider `SharpAPI\BankStatementParser\BankStatementParserProvider` is auto-discovered. Requires `sharpapi/php-core` ≥ 1.5.0 (pulled in automatically).
2. `.env`:
   ```dotenv
   SHARP_API_KEY=your-api-key
   # optional
   SHARP_API_BASE_URL=https://sharpapi.com/api/v1
   SHARP_API_JOB_STATUS_POLLING_WAIT=900          # max seconds fetchResults() blocks (900 by default for this package)
   SHARP_API_JOB_STATUS_POLLING_INTERVAL=10       # seconds between polls...
   SHARP_API_JOB_STATUS_USE_POLLING_INTERVAL=false # ...only used when true; otherwise the API's Retry-After wins
   ```
   `SHARP_API_JOB_STATUS_POLLING_WAIT` is shared with other SharpAPI Laravel packages (default 180 there). Setting it in `.env` changes this package too; to keep 900 s here, publish the config and set `api_job_status_polling_wait` directly.
3. Optional: `php artisan vendor:publish --tag=sharpapi-bank-statement-parser` publishes `config/sharpapi-bank-statement-parser.php` (keys `api_key`, `base_url`, `api_job_status_polling_wait`, `api_job_status_polling_interval`, `api_job_status_use_polling_interval`).

There is no facade and no container binding. `BankStatementParserService` has a no-argument constructor that reads the config, so inject it (preferred, mockable) or `new` it. A missing key throws `InvalidArgumentException` when the service is constructed.

## API

```php
use SharpAPI\BankStatementParser\BankStatementParserService;

public function parseBankStatement(string $filePath, array $categories = []): string // returns a status URL
public function fetchResults(string $statusUrl): SharpAPI\Core\DTO\SharpApiJob
```

- `$filePath`: a local, readable file path. The client reads it with `file_get_contents()` and uploads it as multipart, sending `basename($filePath)` as the filename, so keep the real extension (`.pdf`, `.csv`, ...).
- `$categories`: up to 50 strings that replace the built-in categories. Sent as a JSON string, only when not empty. A transaction that fits none of them gets `category: null`.
- `fetchResults()` polls until the job is `success` or `failed`. It throws `SharpAPI\BankStatementParser\Exceptions\BankStatementResultExpiredException` (extends `SharpAPI\Core\Exceptions\ApiException`) when the result was already deleted; `$e->getJob()` returns the job. The DTO has `id`, `type` (`'finance_parse_bank_statement'`), `status` (string) and `result` (`?stdClass`), plus `getResultJson()`, `getResultArray()`, `getResultObject()`. `quota()` and `ping()` are inherited.

Built-in categories: `salary_income`, `sales_revenue`, `refunds`, `internal_transfer`, `transfers`, `payroll`, `rent_mortgage`, `utilities`, `groceries`, `restaurants`, `transport_fuel`, `travel`, `shopping`, `software_subscriptions`, `telecom_internet`, `insurance_healthcare`, `loans_interest`, `taxes`, `bank_fees`, `cash_withdrawal`, `other`.

Result shape (shortened):

```json
{
  "account": { "holder": "Example Ltd", "bank": "Example Bank", "iban": null, "account_number": "12345678", "currency": "GBP" },
  "period": { "from": "2026-11-01", "to": "2026-11-30" },
  "opening_balance": 1520.00,
  "closing_balance": 1477.90,
  "transactions": [
    { "date": "2026-11-03", "description": "Cloud hosting", "counterparty": "Example Cloud Inc", "amount": -42.10, "currency": "GBP",
      "balance_after": 1477.90, "category": "software_subscriptions", "category_confidence": 0.94, "page": 1 }
  ],
  "reconciliation": { "balanced": true, "balances_are_owed": false, "opening_balance": 1520.00, "closing_balance": 1477.90,
    "transactions_total": -42.10, "calculated_closing_balance": 1477.90, "difference": 0, "suspect_pages": [] },
  "pages": 1,
  "text_source": "pdf_text",
  "result_deleted_at": "2026-12-30T10:00:00+00:00"
}
```

- `amount`: money in positive, money out negative. `date` and `balance_after` may be `null`. Every `account` field may be `null`.
- `reconciliation.balanced`: `true`, `false`, or `null` when the statement prints no balances. `balances_are_owed` is `true` for credit-card style statements (purchases raise the balance).
- `text_source`: `pdf_text`, `ocr` or `csv`.

## Recipe: queued job

```php
namespace App\Jobs;

use App\Models\StatementImport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use SharpAPI\BankStatementParser\BankStatementParserService;
use SharpAPI\Core\Enums\SharpApiJobStatusEnum;
use SharpAPI\Core\Exceptions\ApiClientException;

class ParseBankStatement implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;              // a retry re-uploads the statement and burns quota
    public int $timeout;
    public bool $failOnTimeout = true;

    public function __construct(public StatementImport $import)
    {
        // fetchResults() may block for the whole polling wait; add headroom for the upload.
        $this->timeout = (int) config('sharpapi-bank-statement-parser.api_job_status_polling_wait', 900) + 120;
    }

    public function handle(BankStatementParserService $parser): void
    {
        $path = Storage::disk('local')->path($this->import->file_path); // local and readable by the worker

        try {
            $statusUrl = $parser->parseBankStatement($path, $this->import->categories ?? []);
        } catch (ApiClientException $e) {
            // 402: quota too low ($e->getEstimatedWords(), $e->getRemainingWords()); 422: file refused.
            $this->import->update(['status' => 'refused', 'error' => $e->getMessage()]);

            return;
        }

        $this->import->update(['status_url' => $statusUrl]);

        $job = $parser->fetchResults($statusUrl); // blocks until success or failed

        if ($job->status !== SharpApiJobStatusEnum::SUCCESS->value) {
            throw new RuntimeException("SharpAPI bank statement parsing failed (job {$job->id}).");
        }

        $data = json_decode($job->getResultJson(), true);

        $this->import->update([
            'result' => $data,                                   // results are deleted after 7 days: store them now
            'needs_review' => $data['reconciliation']['balanced'] !== true,
            'suspect_pages' => $data['reconciliation']['suspect_pages'] ?? [],
        ]);
    }
}
```

- Files on S3 or another remote disk: copy to a local temp file first, keep the original extension in its name, and delete it in a `finally` block.
  ```php
  $tmp = sys_get_temp_dir().'/'.Str::uuid().'_'.basename($key);
  file_put_contents($tmp, Storage::disk('s3')->get($key));
  try { $statusUrl = $parser->parseBankStatement($tmp); } finally { @unlink($tmp); }
  ```
- Need retries? Save `$statusUrl` right after `parseBankStatement()` (as above). On a retry, skip the upload and call only `fetchResults()` on the saved URL; it only reads the job status. Within 7 days of the upload, that is.
- The queue connection's `retry_after` must be greater than the job `$timeout`, and a Horizon supervisor's `timeout` at least as large, or the job runs twice.

## Gotchas

1. **`balanced: false` is a success.** A statement that does not add up after the second read of its broken pages still finishes with `status === 'success'`; nothing throws. Check `reconciliation.balanced` (and `difference`, `suspect_pages`) before booking. `null` means no balances were printed, so nothing was checked.
2. **Results expire after 7 days.** The file, extracted text and result are erased; the status endpoint then returns `{"expired": true, ...}` and `fetchResults()` throws `BankStatementResultExpiredException` ("Bank statement results are deleted after 7 days. Run the job again."). Persist the result as soon as the job succeeds; never rely on re-fetching an old status URL.
3. **`fetchResults()` already blocks and polls** (up to `api_job_status_polling_wait`, 900 s by default, honouring the API's `Retry-After`). Call it once. Never wrap it in `while ($job->status === 'pending')`.
4. **A failed job does not throw.** It returns a `SharpApiJob` with `status === 'failed'`. Compare `$job->status` with `SharpApiJobStatusEnum::SUCCESS->value`. A failed job is not billed.
5. **Never call `fetchResults()` in an HTTP request.** A scan can take minutes. Use a queued job whose `$timeout` exceeds the polling wait, with `$tries = 1`.
6. **Refusals come before a job exists** and throw `SharpAPI\Core\Exceptions\ApiClientException` (a Guzzle `ClientException`): 402 with `getReason() === 'insufficient_quota'`, `getEstimatedWords()`, `getRemainingWords()`; 422 with the API's plain-English message (`getMessage()`) for an unsupported or unreadable file, a CSV without rows, more than 50 pages or more than 50 categories. Retrying the same file gives the same answer.
7. **Use `json_decode($job->getResultJson(), true)` for arrays.** `getResultArray()` casts only the top level; nested transactions stay `stdClass`.
8. **Local readable path only.** A Storage key, an S3 path or an `UploadedFile` does not work, and the request's temp upload is gone by the time a queued job runs. A missing file surfaces as an `ErrorException` from `file_get_contents()`.
9. Other errors: a polling timeout throws `SharpAPI\Core\Exceptions\ApiException` ("Polling timed out ..."); a 429 on submit is tried 3 times in total, then throws `ApiException` with code 429.

## Testing

php-core sends requests with its own Guzzle client, so **`Http::fake()` does not intercept them**. Mock the service instead (works when the code resolves it from the container, e.g. `handle(BankStatementParserService $parser)`):

```php
use Mockery\MockInterface;
use SharpAPI\BankStatementParser\BankStatementParserService;
use SharpAPI\Core\DTO\SharpApiJob;

it('flags an unbalanced statement for review', function () {
    $this->mock(BankStatementParserService::class, function (MockInterface $mock) {
        $mock->shouldReceive('parseBankStatement')->once()->andReturn('https://sharpapi.com/api/v1/job/status/job-1');
        $mock->shouldReceive('fetchResults')->once()->andReturn(new SharpApiJob(
            id: 'job-1',
            type: 'finance_parse_bank_statement',
            status: 'success',
            result: json_decode(json_encode([
                'transactions' => [['date' => '2026-11-03', 'description' => 'Cloud hosting', 'amount' => -42.1, 'category' => 'software_subscriptions']],
                'reconciliation' => ['balanced' => false, 'difference' => 12.5, 'suspect_pages' => [2]],
            ])),
        ));
    });

    // dispatch the job synchronously and assert on the model
});
```

Cover the other paths too: `status: 'failed', result: new stdClass`; `->andThrow(new BankStatementResultExpiredException($job))` for an expired result. `$this->mock()` does not run the constructor, so tests need no API key; code that resolves the real service does (`config(['sharpapi-bank-statement-parser.api_key' => 'test-key'])`).
