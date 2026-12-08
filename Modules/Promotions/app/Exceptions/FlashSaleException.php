<?php

namespace Modules\Promotions\Exceptions;

use RuntimeException;

/**
 * A flash-sale pool request that cannot be honoured.
 *
 * `code()` values mirror the API contract: FLASH_POOL_EXHAUSTED (422) and
 * FLASH_USER_LIMIT_REACHED (422).
 */
class FlashSaleException extends RuntimeException
{
    public const POOL_EXHAUSTED = 'FLASH_POOL_EXHAUSTED';

    public const USER_LIMIT_REACHED = 'FLASH_USER_LIMIT_REACHED';

    private string $errorCode;

    public static function poolExhausted(int $requested, int $available): self
    {
        $exception = new self("Only {$available} of {$requested} units remain in this flash-sale pool.");
        $exception->errorCode = self::POOL_EXHAUSTED;

        return $exception;
    }

    public static function userLimitReached(int $limit): self
    {
        $exception = new self("This flash sale is limited to {$limit} unit(s) per customer.");
        $exception->errorCode = self::USER_LIMIT_REACHED;

        return $exception;
    }

    public function errorCode(): string
    {
        return $this->errorCode ?? self::POOL_EXHAUSTED;
    }
}
