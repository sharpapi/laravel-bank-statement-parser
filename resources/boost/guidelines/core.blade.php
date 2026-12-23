## SharpAPI Bank Statement Parser (sharpapi/laravel-bank-statement-parser); details in the `sharpapi-bank-statement-parser` skill
- Run `parseBankStatement()` and `fetchResults()` only in a queued job with `$timeout` above SHARP_API_JOB_STATUS_POLLING_WAIT (900 s default: scans go through OCR) and `$tries = 1`: a retry re-uploads the file and burns quota.
- `fetchResults()` already blocks and polls until success or failed: call it once, never in a `while (pending)` loop.
- A failed job does not throw: check `$job->status === SharpApiJobStatusEnum::SUCCESS->value` (`SharpAPI\Core\Enums`).
- `reconciliation.balanced === false` is still a success: check it and `suspect_pages` before booking transactions.
- Results are deleted 7 days after the job: a later `fetchResults()` throws `BankStatementResultExpiredException`. Store the result right away.
- 402 (quota) and 422 (file refused) throw `SharpAPI\Core\Exceptions\ApiClientException`; retrying the same file will not help.
