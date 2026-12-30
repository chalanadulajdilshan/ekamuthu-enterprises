<?php

namespace App\Services\InvoiceVision;

use Symfony\Component\HttpKernel\Exception\HttpException;

final class PaidRequestGuard
{
    public function reserve(string $documentHash, int $estimatedMicrodollars): string
    {
        $directory = (string) config('invoice_ai.live_test.guard_path',
            storage_path('app/private/invoice-live-request-guard'));
        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new HttpException(503, 'The live-request guard is unavailable. No paid request was submitted.');
        }

        $path = $directory.DIRECTORY_SEPARATOR.'reservations.jsonl';
        $lockPath = $directory.DIRECTORY_SEPARATOR.'reservations.lock';
        $lock = @fopen($lockPath, 'c');
        if (! is_resource($lock) || ! flock($lock, LOCK_EX)) {
            if (is_resource($lock)) fclose($lock);
            throw new HttpException(503, 'The live-request guard could not be locked. No paid request was submitted.');
        }

        try {
            $count = 0;
            $micro = 0;
            if (is_file($path)) {
                foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                    $row = json_decode($line, true);
                    if (! is_array($row) || ! is_int($row['estimated_microdollars'] ?? null)) {
                        throw new HttpException(503, 'The live-request guard ledger is invalid. No paid request was submitted.');
                    }
                    if (($row['dispatched'] ?? false) === true) {
                        $count++;
                        $micro += $row['estimated_microdollars'];
                    }
                }
            }

            $maximumRequests = max(1, (int) config('invoice_ai.live_test.max_requests', 3));
            $maximumMicrodollars = (int) round(max(0, (float) config('invoice_ai.live_test.max_usd', 1.50)) * 1000000);
            $maximumRequestMicrodollars = (int) round(max(0, (float) config('invoice_ai.live_test.max_request_usd', 0.50)) * 1000000);
            if ($count >= $maximumRequests) {
                throw new HttpException(429, 'The paid-request limit has been reached. No paid request was submitted.');
            }
            if ($estimatedMicrodollars > $maximumRequestMicrodollars) {
                throw new HttpException(503, 'The request estimate exceeds the per-request paid budget. No paid request was submitted.');
            }
            if ($micro + $estimatedMicrodollars > $maximumMicrodollars) {
                throw new HttpException(503, 'The remaining paid-request budget is insufficient for this request. No paid request was submitted.');
            }

            $id = bin2hex(random_bytes(16));
            $row = json_encode([
                'id' => $id,
                'document_hash' => $documentHash,
                'reserved_at' => now()->toIso8601String(),
                'estimated_microdollars' => $estimatedMicrodollars,
                'dispatched' => false,
            ], JSON_THROW_ON_ERROR).PHP_EOL;
            $handle = @fopen($path, 'ab');
            if (! is_resource($handle) || fwrite($handle, $row) !== strlen($row) || ! fflush($handle)) {
                if (is_resource($handle)) fclose($handle);
                throw new HttpException(503, 'The live-request guard could not reserve the request. No paid request was submitted.');
            }
            fclose($handle);
            return $id;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function markDispatched(string $reservationId): void
    {
        $directory = (string) config('invoice_ai.live_test.guard_path',
            storage_path('app/private/invoice-live-request-guard'));
        $path = $directory.DIRECTORY_SEPARATOR.'reservations.jsonl';
        $lockPath = $directory.DIRECTORY_SEPARATOR.'reservations.lock';
        $lock = @fopen($lockPath, 'c');
        if (! is_resource($lock) || ! flock($lock, LOCK_EX)) {
            if (is_resource($lock)) fclose($lock);
            throw new HttpException(503, 'The live-request guard could not record dispatch. No paid request was submitted.');
        }

        try {
            $rows = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            $updated = false;
            foreach ($rows as &$line) {
                $row = json_decode($line, true);
                if (is_array($row) && ($row['id'] ?? null) === $reservationId) {
                    $row['dispatched'] = true;
                    $row['dispatched_at'] = now()->toIso8601String();
                    $line = json_encode($row, JSON_THROW_ON_ERROR);
                    $updated = true;
                }
            }
            unset($line);
            if (! $updated) {
                throw new HttpException(503, 'The live-request reservation could not be finalized. No paid request was submitted.');
            }
            $handle = @fopen($path, 'wb');
            if (! is_resource($handle)) {
                throw new HttpException(503, 'The live-request guard could not be updated. No paid request was submitted.');
            }
            $contents = implode(PHP_EOL, $rows).PHP_EOL;
            if (fwrite($handle, $contents) !== strlen($contents) || ! fflush($handle)) {
                fclose($handle);
                throw new HttpException(503, 'The live-request guard could not be updated. No paid request was submitted.');
            }
            fclose($handle);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
