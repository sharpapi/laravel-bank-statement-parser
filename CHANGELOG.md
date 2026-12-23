# Changelog

## v1.0.0 - 2026-12-23

- Initial release: Laravel client for SharpAPI Bank Statement Parser (`POST /finance/parse_bank_statement`).
- `BankStatementParserService::parseBankStatement($filePath, $categories = [])` uploads a PDF, scan, photo or CSV statement; custom categories are sent as a JSON string only when given.
- `fetchResults()` throws `BankStatementResultExpiredException` when the result was already deleted (7 days after the job was created) instead of returning an empty result. A statement that does not add up (`reconciliation.balanced: false`) is still returned as a success.
- `SHARP_API_JOB_STATUS_POLLING_WAIT` defaults to 900 s (a 50-page scan goes through OCR first).
- Requires `sharpapi/php-core` ^1.5.0: 402 and 422 refusals surface as `SharpAPI\Core\Exceptions\ApiClientException` with the API message and, for 402, `getEstimatedWords()` / `getRemainingWords()`.
- Ships Laravel Boost resources: a short core guideline (`resources/boost/guidelines/core.blade.php`) and the `sharpapi-bank-statement-parser` skill.
- Pest + Orchestra Testbench test suite.
