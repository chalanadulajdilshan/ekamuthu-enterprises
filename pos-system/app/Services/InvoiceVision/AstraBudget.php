<?php

namespace App\Services\InvoiceVision;

use Illuminate\Http\Client\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

// Record usage before dispatch so interrupted requests remain auditable.
final class AstraBudget
{
    private string $id;
    private array $reservation;

    public function __construct(
        private string $document,
        private bool $crop,
        private int $pages,
        private ?string $ledgerPath = null,
        private ?int $requestBudget = null,
    ) {}

    public function reserve(): string
    {
        $tokens = min(config('invoice_ai.max_output_tokens'), $this->crop ? 2500 : 25000);
        // Estimate for prompt/schema plus images, allowing for cache writes.
        $large = in_array(config('invoice_ai.openai_image_detail'), ['auto', 'high', 'original'], true);
        $input = ($this->crop ? 4000 : 18000) + $this->pages * ($large ? 32000 : 5000);
        $hold = $input * 10 * ($input > 272000 ? 2 : 1) + $tokens * ($input > 272000 ? 60 : 40);
        $reservation = [
            'time' => time(),
            'model' => config('invoice_ai.openai_model'),
            'document' => $this->document,
            'crop' => $this->crop,
            'pages' => $this->pages,
            'micro' => $hold,
            'reason' => 'reserved_before_dispatch',
        ];
        $id = bin2hex(random_bytes(16));
        $this->record($reservation, $id);
        $this->reservation = $reservation;
        return $this->id = $id;
    }

    public function markPendingReason(string $reason): void
    {
        if (! isset($this->reservation)) {
            throw new \LogicException('An Astra reservation must exist before recording its status.');
        }

        $this->record([...$this->reservation, 'reason' => $reason]);
    }

    public function connectionFailed(\Illuminate\Http\Client\ConnectionException $error): bool
    {
        // A timeout or an exception message alone cannot prove non-submission.
        $cause = $error->getPrevious();
        $stats = $cause instanceof \GuzzleHttp\Exception\ConnectException ? $cause->getHandlerContext() : [];
        if (in_array($stats['errno'] ?? null, [5, 6, 7], true)
            && ($stats['redirect_count'] ?? null) === 0 && ($stats['request_size'] ?? null) === 0
            && in_array($stats['size_upload'] ?? null, [0, 0.0], true) && ($stats['http_code'] ?? null) === 0) {
            $this->record(['micro' => 0, 'outcome' => 'not_submitted', 'transport_errno' => $stats['errno']]);
            return false;
        }
        $this->markPendingReason('connection_failure_submission_unknown');
        return true;
    }

    public function settle(Response $response): array
    {
        $usage = $response->json('usage');
        $requestId = $response->header('x-request-id');
        $metadata = ['http_status' => $response->status()];
        if (is_string($requestId) && preg_match('/\A[a-zA-Z0-9_-]{1,128}\z/', $requestId)) {
            $metadata['provider_request_id'] = $requestId;
        }
        $input = $usage['input_tokens'] ?? null;
        $output = $usage['output_tokens'] ?? null;
        if (! is_int($input) || $input <= 0 || ! is_int($output) || $output < 0) {
            if ($usage === null && in_array($response->status(), [400, 401, 403, 404, 429], true)) {
                $this->record([
                    'micro' => 0,
                    'outcome' => 'provider_failure',
                    ...$metadata,
                    'usage_source' => 'unavailable',
                ]);
            } else {
                $this->record([...$this->reservation, ...$metadata, 'reason' => $usage !== null
                    ? 'provider_usage_invalid'
                    : ($response->successful() ? 'provider_success_usage_unavailable' : 'provider_failure_usage_unavailable')]);
                return ['usage_unknown' => true];
            }

            return [];
        }
        $cached = $usage['input_tokens_details']['cached_tokens'] ?? 0;
        $writes = $usage['input_tokens_details']['cache_write_tokens'] ?? 0;
        if (! is_array($usage['input_tokens_details'] ?? []) || ! is_int($cached) || ! is_int($writes)
            || min($cached, $writes) < 0 || $cached + $writes > $input
            || $input > 1000000000 || $output > 1000000000) {
            $this->record([...$this->reservation, ...$metadata, 'reason' => 'provider_usage_invalid']);
            return ['usage_unknown' => true];
        }
        // Integer tenths of a microdollar, rounded up once.
        $micro = intdiv((($input - $cached - $writes) * 80 + $cached * 4 + $writes * 100)
            * ($input > 272000 ? 2 : 1) + 9, 10) + $output * ($input > 272000 ? 60 : 40);
        $reasoning = $usage['output_tokens_details']['reasoning_tokens'] ?? null;
        $total = $this->record([
            ...compact('micro', 'input', 'output', 'reasoning', 'cached', 'writes'),
            'outcome' => $response->successful() ? 'success' : 'provider_failure',
            ...$metadata,
            'usage_source' => 'provider_response',
        ]);
        return ['estimated_usd' => $micro / 1000000, 'cumulative_usd' => $total / 1000000,
            'reasoning_tokens' => $reasoning];
    }

    private function record(array $event, ?string $newId = null): int
    {
        $id = $newId ?? $this->id;
        $unavailable = new HttpException(503, 'Cannot record local Astra usage. Check the private usage ledger.');
        $file = @fopen($this->ledgerPath ?? config('invoice_ai.ledger', storage_path('app/private/astra-usage.jsonl')), 'a+b');
        if (! $file) {
            throw $unavailable;
        }
        try {
            if (! flock($file, LOCK_EX) || ! rewind($file)) {
                throw $unavailable;
            }
            $amounts = [];
            $attempts = [];
            $reservations = [];
            $previous = null;
            while (($line = fgets($file)) !== false) {
                $row = json_decode($line, true);
                if (! is_string($row['id'] ?? null) || ! is_int($row['micro'] ?? null) || $row['micro'] < 0) {
                    throw $unavailable;
                }
                $amounts[$row['id']] = $row['micro'];
                if ($row['id'] === $id) $previous = $row;
                if (isset($row['time'], $row['document'], $row['crop'])) {
                    $attempts[$row['id']] = $row;
                    $reservations[$row['id']] = $row;
                } else {
                    unset($reservations[$row['id']]);
                }
            }
            if (! feof($file)) {
                throw $unavailable;
            }
            $total = array_sum($amounts);
            if ($newId === null) {
                if (! $previous) throw $unavailable;
                if (! isset($reservations[$id])) {
                    unset($previous['id'], $previous['recorded_at']);
                    if ($previous === $event) return $total;
                    throw new \LogicException('Cannot change a finalized Astra settlement.');
                }
            } else {
                if ($previous) throw $unavailable;
                $now = time();
                $recent = [];
                foreach ($attempts as $reservation) {
                    $timestamp = $reservation['time'];
                    if ($timestamp > $now - 60) {
                        $recent[] = $timestamp;
                    }
                }
                if (count($recent) >= 6) {
                    $this->throwRateLimit($recent);
                }
                $documentAttempts = array_filter($attempts, fn ($attempt) => $attempt['document'] === $event['document']
                    && (bool) $attempt['crop'] === (bool) $event['crop']
                    && $attempt['time'] > $now - 86400);
                $maximumAttempts = $this->crop
                    ? max(0, (int) config('invoice_ai.max_verifications', 0))
                    : max(1, (int) config('invoice_ai.max_primary_attempts', 5));
                if (count($documentAttempts) >= $maximumAttempts) {
                    $pendingForDocument = array_filter($reservations, fn ($reservation) => $reservation['document'] === $this->document
                        && (bool) $reservation['crop'] === $this->crop);
                    $pendingMicro = array_sum(array_intersect_key($amounts, $pendingForDocument));
                    $attemptTimes = array_column($documentAttempts, 'time');
                    $next = $attemptTimes ? min($attemptTimes) + 86400 : null;
                    $budgetMicro = (int) round(max(0, (float) config('invoice_ai.budget_usd', 4.0)) * 1000000);
                    $remainingMicro = max(0, $budgetMicro - $total);
                    $limitName = $this->crop ? 'verification' : 'primary request';
                    throw new AstraLimitException(429,
                        'The per-invoice '.$limitName.' limit has been reached. '
                            .sprintf('USD %.4f remains in the cumulative budget. No external request was submitted.',
                                $remainingMicro / 1000000),
                        [
                            'limit_type' => 'per_document_24h',
                            'current_count' => count($documentAttempts),
                            'maximum_count' => $maximumAttempts,
                            'next_permitted_at' => $next === null ? null : date(DATE_ATOM, $next),
                            'retry_after_seconds' => $next === null ? null : max(0, $next - $now),
                            'pending_reservations' => [
                                'count' => count($pendingForDocument),
                                'estimated_usd' => $pendingMicro / 1000000,
                            ],
                            'external_request_submitted' => false,
                        ]);
                }
                if ($this->requestBudget !== null && count($attempts) >= max(0, $this->requestBudget)) {
                    throw new AstraLimitException(503,
                        'The cumulative normal-mode request limit has been reached. No external request was submitted.',
                        [
                            'limit_type' => 'normal_request_budget',
                            'current_count' => count($attempts),
                            'maximum_count' => max(0, $this->requestBudget),
                            'external_request_submitted' => false,
                        ]);
                }
                $budgetMicro = (int) round(max(0, (float) config('invoice_ai.budget_usd', 4.0)) * 1000000);
                if ($total + $event['micro'] > $budgetMicro) {
                    $pendingMicro = array_sum(array_intersect_key($amounts, $reservations));
                    $remainingMicro = max(0, $budgetMicro - $total);
                    throw new AstraLimitException(503,
                        sprintf('The estimated request cost USD %.4f exceeds the remaining budget USD %.4f. No external request was submitted.',
                            $event['micro'] / 1000000, $remainingMicro / 1000000),
                        [
                            'limit_type' => 'spending',
                            'budget_usd' => $budgetMicro / 1000000,
                            'current_usd' => $total / 1000000,
                            'remaining_usd' => $remainingMicro / 1000000,
                            'estimated_usd' => $event['micro'] / 1000000,
                            'pending_reservations' => [
                                'count' => count($reservations),
                                'estimated_usd' => $pendingMicro / 1000000,
                            ],
                            'external_request_submitted' => false,
                        ]);
                }
                if (isset($this->id)) throw new \LogicException('Use one Astra reservation per request.');
            }
            $amounts[$id] = $event['micro'];
            $line = json_encode(['id' => $id, 'recorded_at' => time(), ...$event], JSON_THROW_ON_ERROR)."\n";
            if (fwrite($file, $line) !== strlen($line) || ! fflush($file)) {
                throw $unavailable;
            }
            return array_sum($amounts);
        } finally {
            fclose($file);
        }
    }

    private function throwRateLimit(array $recent): never
    {
        sort($recent);
        $next = $recent[count($recent) - 6] + 60;
        throw new AstraLimitException(429, 'Invoice AI rate limit reached. Retry after '.date('Y-m-d H:i:s T', $next).'. No external request was submitted.', [
            'limit_type' => 'per_minute',
            'current_count' => count($recent),
            'maximum_count' => 6,
            'next_permitted_at' => date(DATE_ATOM, $next),
            'retry_after_seconds' => max(0, $next - time()),
            'external_request_submitted' => false,
        ]);
    }
}
