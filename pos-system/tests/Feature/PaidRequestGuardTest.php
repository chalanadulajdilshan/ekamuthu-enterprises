<?php

namespace Tests\Feature;

use App\Services\InvoiceVision\PaidRequestGuard;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PaidRequestGuardTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'invoice-paid-guard-'.bin2hex(random_bytes(6));
        config([
            'invoice_ai.live_test.max_requests' => 3,
            'invoice_ai.live_test.max_usd' => 1.50,
            'invoice_ai.live_test.max_request_usd' => 0.50,
            'invoice_ai.live_test.guard_path' => $this->directory,
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function test_guard_is_persistent_and_blocks_request_limit(): void
    {
        config(['invoice_ai.live_test.max_requests' => 2]);
        $guard = new PaidRequestGuard;
        $ledger = $this->directory;
        File::deleteDirectory($ledger);

        $first = $guard->reserve(str_repeat('a', 64), 470000);
        $guard->markDispatched($first);
        $second = $guard->reserve(str_repeat('b', 64), 470000);
        $guard->markDispatched($second);

        try {
            $guard->reserve(str_repeat('c', 64), 470000);
            $this->fail('The persistent request limit should block the third reservation.');
        } catch (HttpException $error) {
            $this->assertSame(429, $error->getStatusCode());
        }

        $this->assertFileExists($ledger.DIRECTORY_SEPARATOR.'reservations.jsonl');
        File::deleteDirectory($ledger);
    }

    public function test_guard_blocks_budget_overrun(): void
    {
        config(['invoice_ai.live_test.max_usd' => 0.50]);
        $guard = new PaidRequestGuard;
        $ledger = $this->directory;
        File::deleteDirectory($ledger);
        $first = $guard->reserve(str_repeat('a', 64), 470000);
        $guard->markDispatched($first);

        try {
            $guard->reserve(str_repeat('b', 64), 470000);
            $this->fail('The persistent budget limit should block an overrun.');
        } catch (HttpException $error) {
            $this->assertSame(503, $error->getStatusCode());
        }

        File::deleteDirectory($ledger);
    }

    public function test_guard_blocks_per_request_overrun(): void
    {
        config(['invoice_ai.live_test.max_request_usd' => 0.49]);
        $guard = new PaidRequestGuard;
        $ledger = $this->directory;
        File::deleteDirectory($ledger);

        try {
            $guard->reserve(str_repeat('a', 64), 500000);
            $this->fail('The per-request paid limit should block the estimate.');
        } catch (HttpException $error) {
            $this->assertSame(503, $error->getStatusCode());
        }

        File::deleteDirectory($ledger);
    }

    public function test_blocked_before_dispatch_reservation_does_not_consume_request_limit(): void
    {
        config(['invoice_ai.live_test.max_requests' => 1]);
        $guard = new PaidRequestGuard;
        $ledger = $this->directory;
        File::deleteDirectory($ledger);
        $guard->reserve(str_repeat('a', 64), 500000);

        $guard->reserve(str_repeat('b', 64), 500000);

        $this->assertFileExists($this->directory.DIRECTORY_SEPARATOR.'reservations.jsonl');
        File::deleteDirectory($ledger);
    }
}
