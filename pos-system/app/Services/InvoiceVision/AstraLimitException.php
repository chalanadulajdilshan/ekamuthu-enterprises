<?php

namespace App\Services\InvoiceVision;

use Symfony\Component\HttpKernel\Exception\HttpException;

final class AstraLimitException extends HttpException
{
    public function __construct(int $statusCode, string $message, public readonly array $details)
    {
        parent::__construct($statusCode, $message);
    }
}
