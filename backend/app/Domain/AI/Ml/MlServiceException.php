<?php

namespace App\Domain\AI\Ml;

use RuntimeException;

/**
 * Something the ML service couldn't do. `reason`:
 *   not_configured  no ML_SERVICE_URL in .env
 *   unavailable     timeout / connection refused / 5xx (the service is down or busy)
 *   not_trained     the company has no model yet (404 MODEL_NOT_TRAINED)
 *   not_enough_data too few past vouchers to learn from (422 NOT_ENOUGH_DATA)
 *   error           any other answer
 */
class MlServiceException extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
