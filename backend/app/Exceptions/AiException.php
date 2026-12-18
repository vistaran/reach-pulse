<?php

namespace App\Exceptions;

use RuntimeException;

class AiException extends RuntimeException
{
    public function __construct(
        string $message,
        public string $kind = 'failed',
        public bool $transient = false,
        public int $retryAfter = 20
    ) {
        parent::__construct($message);
    }
}
