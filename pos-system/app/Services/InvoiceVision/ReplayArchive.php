<?php

namespace App\Services\InvoiceVision;

use RuntimeException;
use Illuminate\Support\Facades\Log;

final class ReplayArchive
{
    public function exists(int $userId, string $documentHash): bool
    {
        $directory = config('invoice_ai.replay_archive_path',
            storage_path('app/private/invoice-vision-replays'));
        return is_file($directory.DIRECTORY_SEPARATOR.$this->id($userId, $documentHash).'.json');
    }

    public function save(int $userId, string $documentHash, array $record): string
    {
        $directory = config('invoice_ai.replay_archive_path',
            storage_path('app/private/invoice-vision-replays'));
        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Private invoice response archive is unavailable.');
        }

        $id = $this->id($userId, $documentHash);
        $path = $directory.DIRECTORY_SEPARATOR.$id.'.json';
        if (is_file($path)) {
            throw new RuntimeException('A private response archive already exists for this invoice.');
        }

        $record = [
            'version' => 1,
            'archive_id' => $id,
            'user_id' => $userId,
            'document_hash' => $documentHash,
            'saved_at' => now()->toIso8601String(),
            ...$record,
        ];
        $contents = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $temporary = $path.'.tmp-'.bin2hex(random_bytes(8));
        $written = @file_put_contents($temporary, $contents, LOCK_EX);
        if ($written !== strlen($contents)) {
            @unlink($temporary);
            throw new RuntimeException('Private invoice response archive could not be written.');
        }
        @chmod($temporary, 0600);
        if (! @rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException('Private invoice response archive could not be finalized.');
        }

        return $id;
    }

    public function load(int $userId, string $documentHash): ?array
    {
        $path = config('invoice_ai.replay_archive_path',
            storage_path('app/private/invoice-vision-replays')).DIRECTORY_SEPARATOR
            .$this->id($userId, $documentHash).'.json';
        if (! is_file($path)) {
            return null;
        }
        $contents = @file_get_contents($path);
        if (! is_string($contents)) {
            throw new RuntimeException('Private invoice response archive could not be read.');
        }
        $record = json_decode($contents, true, 64, JSON_THROW_ON_ERROR);
        if (! is_array($record) || ($record['version'] ?? null) !== 1
            || ($record['user_id'] ?? null) !== $userId
            || ! hash_equals($documentHash, (string) ($record['document_hash'] ?? ''))) {
            throw new RuntimeException('Private invoice response archive is invalid.');
        }

        return $record;
    }

    public function latestForUser(int $userId): ?array
    {
        $directory = config('invoice_ai.replay_archive_path',
            storage_path('app/private/invoice-vision-replays'));
        if (! is_dir($directory)) {
            return null;
        }

        $paths = glob($directory.DIRECTORY_SEPARATOR.'*.json');
        if ($paths === false) {
            throw new RuntimeException('Private invoice response archive could not be listed.');
        }

        $latest = null;
        foreach ($paths as $path) {
            $contents = @file_get_contents($path);
            if (! is_string($contents)) {
                Log::warning('Unreadable private invoice response archive skipped.', [
                    'archive' => basename($path),
                ]);
                continue;
            }

            try {
                $record = json_decode($contents, true, 64, JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                Log::warning('Invalid private invoice response archive skipped.', [
                    'archive' => basename($path),
                    'exception' => $exception->getMessage(),
                ]);
                continue;
            }

            if (! is_array($record)
                || ($record['version'] ?? null) !== 1
                || ($record['user_id'] ?? null) !== $userId
                || ! is_string($record['document_hash'] ?? null)
                || ! preg_match('/^[a-f0-9]{64}$/', $record['document_hash'])
                || ! hash_equals($this->id($userId, $record['document_hash']).'.json', basename($path))
                || ! is_string($record['archive_id'] ?? null)
                || ! hash_equals($this->id($userId, $record['document_hash']), $record['archive_id'])
                || ($record['provider'] ?? null) !== 'openai'
                || ! in_array($record['model'] ?? null, ['gpt-6.2-astra', 'gpt-6.3-astra'], true)
                || ! in_array($record['prompt_version'] ?? null, ['astra-extraction-v5.1', 'astra-extraction-v5.2'], true)
                || ($record['schema_version'] ?? null) !== 'supplier-document-v3'
                || ! is_string($record['raw_response_base64'] ?? null)
                || base64_decode($record['raw_response_base64'], true) === false
                || ! is_string($record['saved_at'] ?? null)) {
                continue;
            }

            if ($latest === null || strcmp($record['saved_at'], $latest['saved_at']) > 0) {
                $latest = [
                    'archive_id' => $record['archive_id'],
                    'document_hash' => $record['document_hash'],
                    'saved_at' => $record['saved_at'],
                    'model' => $record['model'],
                ];
            }
        }

        return $latest;
    }

    public function saveReview(int $userId, string $documentHash, array $review): void
    {
        if (! $this->exists($userId, $documentHash)) {
            throw new RuntimeException('No private invoice response archive exists for this review.');
        }

        $directory = config('invoice_ai.replay_archive_path',
            storage_path('app/private/invoice-vision-replays'));
        $path = $directory.DIRECTORY_SEPARATOR.$this->id($userId, $documentHash).'.reviews.jsonl';
        $contents = json_encode([
            'saved_at' => now()->toIso8601String(),
            'review' => $review,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n";
        $file = @fopen($path, 'ab');
        if (! is_resource($file)) {
            throw new RuntimeException('Private invoice review could not be opened.');
        }
        try {
            if (! flock($file, LOCK_EX) || fwrite($file, $contents) !== strlen($contents) || ! fflush($file)) {
                throw new RuntimeException('Private invoice review could not be saved.');
            }
        } finally {
            fclose($file);
        }
        @chmod($path, 0600);
    }

    private function id(int $userId, string $documentHash): string
    {
        return hash_hmac('sha256', $userId.':'.$documentHash, (string) config('app.key'));
    }
}
