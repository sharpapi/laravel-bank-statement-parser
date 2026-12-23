<?php

declare(strict_types=1);

namespace SharpAPI\BankStatementParser\Exceptions;

use SharpAPI\Core\DTO\SharpApiJob;
use SharpAPI\Core\Exceptions\ApiException;

/**
 * The job finished, but its result was erased: SharpAPI deletes bank statement
 * results and their extracted text 7 days after the job was created. Submit the
 * statement again to get a new result, and store results on your side.
 *
 * @api
 */
class BankStatementResultExpiredException extends ApiException
{
    public function __construct(private readonly SharpApiJob $job)
    {
        parent::__construct('Bank statement results are deleted after 7 days. Run the job again.');
    }

    /**
     * The expired job, as returned by the status endpoint.
     *
     * @api
     */
    public function getJob(): SharpApiJob
    {
        return $this->job;
    }
}
