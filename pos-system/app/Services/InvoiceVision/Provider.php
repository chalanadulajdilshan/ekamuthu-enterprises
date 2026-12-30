<?php

namespace App\Services\InvoiceVision;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

interface Provider
{
    public function request(PendingRequest $http, string $model, string $key, string $prompt, array $schema, array $pages): Response;

    /** @return array{0: string, 1: array} */
    public function output(array $response): array;
}
