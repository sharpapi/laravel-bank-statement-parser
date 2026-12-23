![SharpAPI GitHub cover](https://sharpapi.com/sharpapi-github-laravel-bg.jpg "SharpAPI Laravel Client")

# Bank Statement Parser for Laravel with AI-powered SharpAPI

## 🏦 Turn bank statements into categorized JSON transactions with a balance check in your Accounting & Finance applications.

Supported statement files: **text PDF, scanned PDF, JPG, PNG, TIF photos or scans, and CSV exports**. Scans and photos go through OCR first.

[![Latest Version on Packagist](https://img.shields.io/packagist/v/sharpapi/laravel-bank-statement-parser.svg?style=flat-square)](https://packagist.org/packages/sharpapi/laravel-bank-statement-parser)
[![Total Downloads](https://img.shields.io/packagist/dt/sharpapi/laravel-bank-statement-parser.svg?style=flat-square)](https://packagist.org/packages/sharpapi/laravel-bank-statement-parser)

Check the details at SharpAPI's [Bank Statement Parser API](https://sharpapi.com/en/catalog/ai/accounting-finance/bank-statement-parser) page.

---

## Requirements

- PHP >= 8.1
- Laravel >= 10.48.29

---

## Installation

Follow these steps to install and set up the SharpAPI Laravel Bank Statement Parser package.

1. Install the package via `composer`:

```bash
composer require sharpapi/laravel-bank-statement-parser
```

2. Register at [SharpAPI.com](https://sharpapi.com/) to obtain your API key.

3. Set the API key in your `.env` file:

```bash
SHARP_API_KEY=your_api_key_here
```

4. **[OPTIONAL]** Publish the configuration file:

```bash
php artisan vendor:publish --tag=sharpapi-bank-statement-parser
```

---

## Key Features

- **PDF, scans, photos and CSV**: Text PDFs are read directly, scans and photos go through OCR, CSV exports are parsed row by row.
- **Categorized transactions**: Every transaction gets one of 21 built-in categories, or one of up to 50 of your own (for example your chart of accounts).
- **Balance check**: Transactions are reconciled against the printed opening, running and closing balances, with the pages that do not add up.
- **Robust Polling for Results**: Polling-based API response handling, waiting up to 900 s by default.
- **API Availability and Quota Check**: Check API availability and current usage quotas with `ping` and `quota` endpoints.

---

## Usage

Inject the `BankStatementParserService` class to access parsing. A scanned statement can take several minutes, so run the parse in a Laravel queued job, not in an HTTP request.

### Basic Workflow

1. **Submit the statement**: `parseBankStatement($filePath, $categories)` uploads the file and returns a status URL.
2. **Poll for results**: `fetchResults($statusUrl)` polls until the job succeeds or fails.
3. **Check and store the result**: check `reconciliation.balanced`, then store the result. It is deleted from SharpAPI after 7 days.

---

### Queued Job Example

```php
<?php

namespace App\Jobs;

use App\Models\StatementImport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;
use SharpAPI\BankStatementParser\BankStatementParserService;
use SharpAPI\Core\Enums\SharpApiJobStatusEnum;

class ParseBankStatement implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;      // a retry re-uploads the statement and uses quota again
    public int $timeout = 1020; // above the 900 s polling wait

    public function __construct(public StatementImport $import) {}

    public function handle(BankStatementParserService $parser): void
    {
        $statusUrl = $parser->parseBankStatement(
            storage_path('app/'.$this->import->file_path),
            ['Office Rent', 'Travel', 'Payroll', 'Software'] // OPTIONAL: your own categories
        );

        $job = $parser->fetchResults($statusUrl);

        if ($job->status !== SharpApiJobStatusEnum::SUCCESS->value) {
            throw new RuntimeException("Parsing failed (job {$job->id}).");
        }

        $result = json_decode($job->getResultJson(), true);

        foreach ($result['transactions'] as $transaction) {
            $this->import->transactions()->create([
                'date' => $transaction['date'],
                'description' => $transaction['description'],
                'counterparty' => $transaction['counterparty'],
                'amount' => $transaction['amount'], // money in positive, money out negative
                'category' => $transaction['category'],
            ]);
        }

        $this->import->update([
            'needs_review' => $result['reconciliation']['balanced'] !== true,
            'suspect_pages' => $result['reconciliation']['suspect_pages'],
        ]);
    }
}
```

Use `json_decode($job->getResultJson(), true)` to get plain nested arrays. `getResultArray()` converts only the top level.

---

## Supported Files and Limits

| | |
|---|---|
| **Formats** | text PDF, scanned PDF, `jpg`/`png`/`tif` photo or scan, `csv` export |
| **Size** | max 20 MB |
| **Pages** | max 50 (CSV: max 10,000 rows) |
| **Custom categories** | max 50 |

Files over these limits are refused with a 422 before a job is created.

---

## Result Fields

- `account`: `holder`, `bank`, `iban` (no spaces), `account_number`, `currency` (ISO 4217); each `null` when not printed.
- `period`: `from`, `to` (`YYYY-MM-DD` or `null`).
- `opening_balance`, `closing_balance`: numbers or `null`.
- `transactions[]`: `date` (`YYYY-MM-DD` or `null`), `description`, `counterparty`, `amount` (money in positive, money out negative), `currency`, `balance_after` (running balance as printed, or `null`), `category`, `category_confidence` (0 to 1), `page`.
- `reconciliation`: `balanced` (`true`, `false`, or `null` when the statement prints no balances), `balances_are_owed` (`true` when the balances are an amount owed, as on a credit card statement), `opening_balance`, `closing_balance`, `transactions_total`, `calculated_closing_balance`, `difference`, `suspect_pages`.
- `pages`, `text_source` (`pdf_text`, `ocr` or `csv`), `result_deleted_at`.

---

## Custom Categories

By default each transaction gets one of the built-in categories: `salary_income`, `sales_revenue`, `refunds`, `internal_transfer`, `transfers`, `payroll`, `rent_mortgage`, `utilities`, `groceries`, `restaurants`, `transport_fuel`, `travel`, `shopping`, `software_subscriptions`, `telecom_internet`, `insurance_healthcare`, `loans_interest`, `taxes`, `bank_fees`, `cash_withdrawal`, `other`.

Pass up to 50 of your own to replace that list:

```php
$statusUrl = $parser->parseBankStatement('/path/to/statement.csv', ['Office Rent', 'Travel', 'Payroll']);
```

The list is sent as a JSON string, and only when it is not empty. With your own categories, a transaction that fits none of them gets `category: null`.

---

## Reconciliation: `balanced: false` Is a Success

The parser checks the transactions against the printed opening, running and closing balances. Pages whose running balance breaks are read a second time before the result is returned. A statement that still does not add up **finishes with status `success`** and `reconciliation.balanced: false`; `fetchResults()` does not throw on it.

Always check `reconciliation.balanced` and `reconciliation.suspect_pages` before you book the transactions:

- `true`: the transactions add up to the closing balance.
- `false`: they do not; `difference` holds the gap and `suspect_pages` the pages to review.
- `null`: the statement prints no balances, so nothing could be checked.

---

## Results Are Deleted After 7 Days

The uploaded file, the extracted text and the result are erased 7 days after the job was created. After that the status endpoint returns `{"expired": true, ...}` with no transactions, and `fetchResults()` throws `SharpAPI\BankStatementParser\Exceptions\BankStatementResultExpiredException` ("Bank statement results are deleted after 7 days. Run the job again.") instead of returning an empty result. `$e->getJob()` returns the expired job.

Store the result in your database as soon as the job succeeds.

---

## Error Handling

Some uploads are refused before a job is created. They throw `SharpAPI\Core\Exceptions\ApiClientException` (from `sharpapi/php-core`, a subclass of Guzzle's `ClientException`), whose message is the API's own message:

- **402** with `reason: insufficient_quota` when about twice the statement's words exceed your remaining monthly quota (scans are estimated at 300 words a page). `getEstimatedWords()` and `getRemainingWords()` return both numbers.
- **422** for an unsupported or unreadable file, a CSV without rows, more than 50 pages or more than 50 categories.

```php
use SharpAPI\Core\Exceptions\ApiClientException;

try {
    $statusUrl = $parser->parseBankStatement($path, $categories);
} catch (ApiClientException $e) {
    if ($e->getStatusCode() === 402) {
        report("Needs {$e->getEstimatedWords()} words, {$e->getRemainingWords()} left.");
    } else {
        report($e->getMessage()); // e.g. the 422 reason
    }
}
```

Other cases:

- A **failed job** is returned, not thrown: check `$job->status`. If part of the statement cannot be read after three attempts the job fails and nothing is billed.
- A **polling timeout** throws `SharpAPI\Core\Exceptions\ApiException`.
- An **expired result** throws `BankStatementResultExpiredException` (see above).

---

## Optional Configuration

You can customize the configuration by setting the following environment variables in your `.env` file:

```bash
SHARP_API_KEY=your_api_key_here
SHARP_API_JOB_STATUS_POLLING_WAIT=900
SHARP_API_JOB_STATUS_USE_POLLING_INTERVAL=true
SHARP_API_JOB_STATUS_POLLING_INTERVAL=10
SHARP_API_BASE_URL=https://sharpapi.com/api/v1
```

### Polling Wait: 900 Seconds by Default

A 50-page scan goes through OCR before it is parsed, so `fetchResults()` waits up to **900 seconds** by default (other SharpAPI Laravel packages use 180 s). Keep your queued job's `$timeout` above it.

`SHARP_API_JOB_STATUS_POLLING_WAIT` is shared with other SharpAPI Laravel packages. If you set it in `.env` for them, publish this package's config and set `api_job_status_polling_wait` there to keep a longer wait for bank statements.

---

### Available Endpoints

#### Bank Statement Parsing

Uploads a bank statement and returns a status URL.

```php
$statusUrl = $parser->parseBankStatement('/path/to/statement.pdf');
$job = $parser->fetchResults($statusUrl);
```

#### Quota Check

Returns information about the subscription, including usage and remaining quota.

```php
$quotaInfo = $parser->quota();
```

#### API Lightweight Availability Check (Ping)

Checks the API availability and server timestamp.

```php
$pingResponse = $parser->ping();
```

---

## Bank Statement Data Format Example

```json
{
  "data": {
    "type": "api_job_result",
    "id": "5a113c4d-38e9-43e5-80f4-ec3fdea3420e",
    "attributes": {
      "status": "success",
      "type": "finance_parse_bank_statement",
      "result": {
        "account": { "holder": "Example Ltd", "bank": "Example Bank", "iban": null, "account_number": "12345678", "currency": "GBP" },
        "period": { "from": "2026-11-01", "to": "2026-11-30" },
        "opening_balance": 1520.00,
        "closing_balance": 1477.90,
        "transactions": [
          {
            "date": "2026-11-03",
            "description": "Cloud hosting",
            "counterparty": "Example Cloud Inc",
            "amount": -42.10,
            "currency": "GBP",
            "balance_after": 1477.90,
            "category": "software_subscriptions",
            "category_confidence": 0.94,
            "page": 1
          }
        ],
        "reconciliation": {
          "balanced": true,
          "balances_are_owed": false,
          "opening_balance": 1520.00,
          "closing_balance": 1477.90,
          "transactions_total": -42.10,
          "calculated_closing_balance": 1477.90,
          "difference": 0,
          "suspect_pages": []
        },
        "pages": 1,
        "text_source": "pdf_text",
        "result_deleted_at": "2026-12-30T10:00:00+00:00"
      }
    }
  }
}
```

---

## Billing

Words of the statement text plus words of the returned transactions (plus the per-job minimum). The raw OCR output is never billed, and a failed job is free.

---

## Links

Learn more about the [Bank Statement Parser API](https://sharpapi.com/en/catalog/ai/accounting-finance/bank-statement-parser) on SharpAPI.com.

SharpAPI is a product of [A2Z WEB PTE. LTD.](https://a2zweb.co/).

---

## Support & Feedback

For issues or suggestions, please:

- [Open an issue on GitHub](https://github.com/sharpapi/laravel-bank-statement-parser/issues)
- Join our [Telegram community](https://t.me/sharpapi_community)

---

## AI agents (Laravel Boost)

This package ships [Laravel Boost](https://github.com/laravel/boost) resources: a short guideline that is always loaded, and an on-demand `sharpapi-bank-statement-parser` skill covering statement parsing, custom categories, reconciliation checks, expired results, queued polling, refusals and test mocks. Boost 2 or newer is required. In your app:

```bash
composer require laravel/boost --dev
php artisan boost:install             # first time
php artisan boost:update --discover   # already using Boost
```

Select `sharpapi/laravel-bank-statement-parser` when Boost lists the packages it found.

---

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for a detailed list of changes.

---

## Credits

- [A2Z WEB LTD](https://github.com/a2zwebltd)
- [Dawid Makowski](https://github.com/makowskid)
- Enhance your [Laravel AI](https://sharpapi.com/) capabilities!

---

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.

---

## Follow Us

Stay updated with news, tutorials, and case studies:

- [SharpAPI on X (Twitter)](https://x.com/SharpAPI)
- [SharpAPI on YouTube](https://www.youtube.com/@SharpAPI)
- [SharpAPI on Vimeo](https://vimeo.com/SharpAPI)
- [SharpAPI on LinkedIn](https://www.linkedin.com/products/a2z-web-ltd-sharpapicom-automate-with-aipowered-api/)
- [SharpAPI on Facebook](https://www.facebook.com/profile.php?id=61554115896974)
