<?php

namespace Msdev2\Shopify\Services;

use RuntimeException;

class OfflineTokenException extends RuntimeException
{
    public const REAUTHORIZE = 'reauthorize';
    public const RETRY = 'retry';
    public const CONFIGURATION = 'configuration';

    public function __construct(string $message, private string $reason, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public function reason(): string
    {
        return $this->reason;
    }
}
