<?php

namespace App\Services\InvoiceVision;

use Symfony\Component\HttpKernel\Exception\HttpException;

final class SingleRequestGuard
{
    public function acquire(int $userId, string $documentHash): array
    {
        $directory = config('invoice_ai.single_request_guard_path',
            storage_path('app/private/invoice-vision-final-test'));
        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new HttpException(503, 'The single-request safety guard is unavailable. No provider request was submitted.');
        }

        $key = $this->key($userId, $documentHash);
        $handle = @fopen($directory.DIRECTORY_SEPARATOR.$key.'.lock', 'c');
        if (! is_resource($handle)) {
            throw new HttpException(503, 'The single-request safety guard is unavailable. No provider request was submitted.');
        }
        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new HttpException(409, 'A final-test request for this invoice is already in progress. Do not submit it again.');
        }

        $permit = [
            'handle' => $handle,
            'marker' => $directory.DIRECTORY_SEPARATOR.$key.'.json',
        ];
        if (is_file($permit['marker'])) {
            $this->release($permit);
            throw new HttpException(409, 'The one-request final-test attempt for this invoice has already been used. Do not submit it again.');
        }

        return $permit;
    }

    public function markAttempted(array $permit, array $metadata): void
    {
        $handle = @fopen($permit['marker'], 'x+b');
        if (! is_resource($handle)) {
            throw new HttpException(503, 'The final-test request guard could not be recorded. No retry will be made.');
        }

        try {
            $contents = json_encode([
                'dispatched_at' => now()->toIso8601String(),
                ...$metadata,
            ], JSON_THROW_ON_ERROR);
            if (fwrite($handle, $contents) !== strlen($contents) || ! fflush($handle)) {
                throw new HttpException(503, 'The final-test request guard could not be recorded. No retry will be made.');
            }
        } finally {
            fclose($handle);
        }
    }

    public function wasAttempted(int $userId, string $documentHash): bool
    {
        $path = config('invoice_ai.single_request_guard_path',
            storage_path('app/private/invoice-vision-final-test'));
        return is_file($path.DIRECTORY_SEPARATOR.$this->key($userId, $documentHash).'.json');
    }

    public function release(array $permit): void
    {
        if (is_resource($permit['handle'] ?? null)) {
            flock($permit['handle'], LOCK_UN);
            fclose($permit['handle']);
        }
    }

    private function key(int $userId, string $documentHash): string
    {
        return hash_hmac('sha256', $userId.':'.$documentHash, (string) config('app.key'));
    }
}
