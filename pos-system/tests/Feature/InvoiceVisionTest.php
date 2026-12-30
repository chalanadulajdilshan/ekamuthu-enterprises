<?php

namespace Tests\Feature;

use App\Http\Middleware\BranchContext;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InvoiceVisionTest extends TestCase
{
    private array $finalTestDirectories;
    private string $normalLedger;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $testSuffix = bin2hex(random_bytes(8));
        $this->normalLedger = sys_get_temp_dir().DIRECTORY_SEPARATOR.'invoice-vision-normal-ledger-'.$testSuffix.'.jsonl';
        $this->finalTestDirectories = [
            sys_get_temp_dir().DIRECTORY_SEPARATOR.'invoice-vision-cache-'.$testSuffix,
            sys_get_temp_dir().DIRECTORY_SEPARATOR.'invoice-vision-guard-'.$testSuffix,
            sys_get_temp_dir().DIRECTORY_SEPARATOR.'invoice-vision-replay-'.$testSuffix,
        ];
        config([
            'invoice_ai.enabled' => true,
            'invoice_ai.allow_external' => true,
            'invoice_ai.single_request_final_test' => false,
            'invoice_ai.single_request_guard_path' => $this->finalTestDirectories[1],
            'invoice_ai.replay_archive_path' => $this->finalTestDirectories[2],
            'invoice_ai.provider' => 'openai',
            'invoice_ai.model' => null,
            'invoice_ai.openai_model' => 'gpt-5.4-mini',
            'invoice_ai.ledger' => tempnam(sys_get_temp_dir(), 'astra'),
            'invoice_ai.normal_ledger' => $this->normalLedger,
            'invoice_ai.normal_request_budget' => 100,
            'invoice_ai.retries' => 0,
            'invoice_ai.budget_usd' => 4,
            'invoice_ai.live_test.approved' => false,
            'invoice_ai.live_test.max_requests' => 3,
            'invoice_ai.live_test.max_usd' => 1.50,
            'invoice_ai.live_test.max_request_usd' => 0.50,
            'invoice_ai.live_test.guard_path' => $this->finalTestDirectories[1].DIRECTORY_SEPARATOR.'paid',
            'invoice_ai.keys.openai' => 'test-openai',
            'invoice_ai.keys.gemini' => 'test-gemini',
            'invoice_ai.keys.groq' => 'test-groq',
            'cache.stores.file.path' => $this->finalTestDirectories[0],
            'cache.stores.file.lock_path' => $this->finalTestDirectories[0],
        ]);
        $this->withoutMiddleware(BranchContext::class);
    }

    protected function tearDown(): void
    {
        if (is_file(config('invoice_ai.ledger'))) {
            unlink(config('invoice_ai.ledger'));
        }
        if (is_file($this->normalLedger)) {
            unlink($this->normalLedger);
        }
        foreach ($this->finalTestDirectories as $directory) {
            if (is_dir($directory)) {
                File::deleteDirectory($directory);
            }
        }
        parent::tearDown();
    }

    public function test_latest_private_archive_is_scoped_to_the_user_and_only_exposes_valid_astra_replays(): void
    {
        $archives = new \App\Services\InvoiceVision\ReplayArchive;
        $record = [
            'provider' => 'openai',
            'model' => 'gpt-6.3-astra',
            'prompt_version' => 'astra-extraction-v5.1',
            'schema_version' => 'supplier-document-v3',
            'raw_response_base64' => base64_encode('{"invoice":{}}'),
        ];
        $olderHash = hash('sha256', 'older-demo-document');
        $newerHash = hash('sha256', 'newer-demo-document');
        $otherUserHash = hash('sha256', 'other-user-document');

        $archives->save(1, $olderHash, $record);
        $this->travel(2)->seconds();
        $archives->save(1, $newerHash, $record);
        $archives->save(2, $otherUserHash, $record);

        $this->assertSame($newerHash, $archives->latestForUser(1)['document_hash']);
        $this->assertNull($archives->latestForUser(3));
    }

    public function test_offline_replay_is_available_when_live_single_request_mode_is_disabled(): void
    {
        $this->authenticate();
        config([
            'app.env' => 'local',
            'invoice_ai.single_request_final_test' => false,
        ]);
        $documentHash = hash('sha256', 'offline-replay-normal-local-mode');
        $selectedImageHash = hash('sha256', 'offline-replay-selected-image');
        $archives = new \App\Services\InvoiceVision\ReplayArchive;
        $archives->save(1, $documentHash, [
            'provider' => 'openai',
            'model' => 'gpt-6.3-astra',
            'prompt_version' => 'astra-extraction-v5.1',
            'schema_version' => 'supplier-document-v3',
            'selected_image_sha256' => $selectedImageHash,
            'raw_response_base64' => base64_encode(json_encode(
                $this->openAiResponse(json_encode($this->astraFixture(), JSON_THROW_ON_ERROR)),
                JSON_THROW_ON_ERROR,
            )),
        ]);

        $this->postJson(route('purchases.invoice-scan.replay'), ['document_hash' => $documentHash])
            ->assertOk()
            ->assertJsonPath('diagnostics.replayed_offline', true)
            ->assertJsonPath('diagnostics.requests', 0)
            ->assertJsonPath('diagnostics.single_request_final_test', false);
    }

    public function test_normal_paid_mode_remains_disabled_until_explicitly_enabled(): void
    {
        $this->authenticate();
        config([
            'app.env' => 'local',
            'invoice_ai.enabled' => true,
            'invoice_ai.allow_external' => true,
            'invoice_ai.normal_mode_enabled' => false,
            'invoice_ai.single_request_final_test' => false,
        ]);
        Http::fake();

        $this->scan()->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_normal_mode_accepts_configured_legacy_astra_and_uses_its_separate_budget_ledger(): void
    {
        $this->authenticate();
        config([
            'app.env' => 'local',
            'invoice_ai.normal_mode_enabled' => true,
            'invoice_ai.single_request_final_test' => false,
            'invoice_ai.provider' => 'openai',
            'invoice_ai.openai_model' => \App\Services\InvoiceVision\OpenAi::LEGACY_ASTRA_MODEL,
            'invoice_ai.normal_request_budget' => 1,
            'invoice_ai.max_output_tokens' => 12000,
        ]);
        Http::fake(['*' => Http::response($this->openAiResponse(
            json_encode($this->astraFixture(), JSON_THROW_ON_ERROR),
        ))]);

        $documentHash = hash('sha256', 'normal-mode-private-replay');
        $this->scan(['document_hash' => $documentHash])->assertOk()
            ->assertJsonPath('diagnostics.model', \App\Services\InvoiceVision\OpenAi::LEGACY_ASTRA_MODEL)
            ->assertJsonPath('diagnostics.requests', 1)
            ->assertJsonPath('diagnostics.replay_archive_saved', true);
        Http::assertSentCount(1);
        $this->assertFileExists($this->normalLedger);
        $this->assertSame('', file_get_contents(config('invoice_ai.ledger')));
        $this->scan(['document_hash' => hash('sha256', 'normal-mode-budget-exhausted')])
            ->assertStatus(503)
            ->assertJsonPath('limit.limit_type', 'normal_request_budget')
            ->assertJsonPath('limit.external_request_submitted', false);
        Http::assertSentCount(1);

        $archive = (new \App\Services\InvoiceVision\ReplayArchive)->load(1, $documentHash);
        $this->assertIsArray($archive);
        $this->assertSame($documentHash, $archive['document_hash']);
        $this->assertSame(hash_file('sha256', base_path('tests/fixtures/invoice-scanner/synthetic-hardware-invoice.png')),
            $archive['selected_image_sha256']);
        $this->assertSame('openai', $archive['provider']);
        $this->assertSame('gpt-6.2-astra', $archive['model']);
        $this->assertSame('astra-extraction-v5.2', $archive['prompt_version']);
        $this->assertSame('supplier-document-v3', $archive['schema_version']);
        $this->assertSame(112, $archive['provider_usage']['input_tokens']);
        $this->assertSame(75, $archive['provider_usage']['output_tokens']);
        $this->assertSame('https://api.openai.com/v1/responses', $archive['request_metadata']['endpoint']);
        $this->assertSame(1, $archive['request_metadata']['external_request_count']);
        $this->assertSame(1, $archive['request_metadata']['page_count']);
        $this->assertSame(12000, $archive['request_metadata']['max_output_tokens']);
        $rawResponse = base64_decode($archive['raw_response_base64'], true);
        $this->assertIsString($rawResponse);
        $providerResponse = json_decode($rawResponse, true, 64, JSON_THROW_ON_ERROR);
        $this->assertSame($archive['structured_output'], $providerResponse['output'][0]['content'][0]['text']);
        $this->assertSame($archive['normalized_invoice'],
            \App\Services\InvoiceVision\InvoiceSchema::decode($archive['structured_output'], 1, true));
        $this->assertSame('passed', $archive['validation']['schema_validation']);
        $this->assertSame('credit', $archive['normalized_invoice']['payment']['method']);
        $archivePath = $this->finalTestDirectories[2].DIRECTORY_SEPARATOR.$archive['archive_id'].'.json';
        $this->assertStringNotContainsString('test-openai', file_get_contents($archivePath));
    }

    public function test_original_detail_requires_confirmation_before_reserving_any_budget(): void
    {
        $this->authenticate();
        config(['invoice_ai.openai_model' => 'gpt-6.3-astra', 'invoice_ai.openai_image_detail' => 'original',
            'invoice_ai.original_detail_confirmed' => false]);
        Http::fake(['*' => Http::response(['error' => ['code' => 'invalid_request']], 400)]);
        $this->scan()->assertStatus(503);
        Http::assertNothingSent();
        $this->assertSame('', file_get_contents(config('invoice_ai.ledger')));
        config(['invoice_ai.original_detail_confirmed' => true]);
        $this->scan()->assertStatus(502);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['input'][0]['content'][0]['detail'] === 'original');
    }

    public function test_astra_cannot_inherit_rate_limit_retries_from_other_providers(): void
    {
        $this->authenticate();
        config(['invoice_ai.openai_model' => 'gpt-6.3-astra', 'invoice_ai.retries' => 2]);
        Http::fake(['*' => Http::response(['error' => ['code' => 'rate_limit_exceeded']], 429)]);
        $this->scan()->assertStatus(503)->assertSee('rate limit reached')
            ->assertJsonPath('limit.external_request_submitted', true);
        Http::assertSentCount(1);
    }

    public function test_astra_budget_counts_outstanding_holds_and_document_limits(): void
    {
        config(['invoice_ai.budget_usd' => 1.2, 'invoice_ai.max_output_tokens' => 12000,
            'invoice_ai.openai_image_detail' => 'high', 'invoice_ai.max_verifications' => 1,
            'invoice_ai.max_primary_attempts' => 5]);
        $first = new \App\Services\InvoiceVision\AstraBudget('a', false, 1);
        $first->reserve();
        try {
            (new \App\Services\InvoiceVision\AstraBudget('b', false, 1))->reserve();
            $this->fail('Outstanding hold ignored');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(503, $e->getStatusCode());
        }

        Http::fake(['*' => Http::response(['usage' => ['input_tokens' => 1000, 'output_tokens' => 100,
            'input_tokens_details' => ['cached_tokens' => 500, 'cache_write_tokens' => 100],
            'output_tokens_details' => ['reasoning_tokens' => 90]]])]);
        $this->assertSame(0.0084, $first->settle(Http::get('https://example.invalid'))['cumulative_usd']);
        $crop = new \App\Services\InvoiceVision\AstraBudget('a', true, 1);
        $crop->reserve();
        try {
            $crop->reserve();
            $this->fail('The per-document crop limit was not applied');
        } catch (\App\Services\InvoiceVision\AstraLimitException $error) {
            $this->assertSame('per_document_24h', $error->details['limit_type']);
            $this->assertSame(1, $error->details['current_count']);
            $this->assertSame(1, $error->details['maximum_count']);
            $this->assertFalse($error->details['external_request_submitted']);
            $this->assertNotNull($error->details['next_permitted_at']);
        }
    }

    public function test_normal_request_budget_blocks_an_additional_paid_reservation(): void
    {
        config(['invoice_ai.budget_usd' => 10, 'invoice_ai.normal_request_budget' => 1]);
        (new \App\Services\InvoiceVision\AstraBudget(
            'normal-first', false, 1, $this->normalLedger, 1,
        ))->reserve();

        try {
            (new \App\Services\InvoiceVision\AstraBudget(
                'normal-second', false, 1, $this->normalLedger, 1,
            ))->reserve();
            $this->fail('The cumulative normal-mode request budget was not applied');
        } catch (\App\Services\InvoiceVision\AstraLimitException $error) {
            $this->assertSame('normal_request_budget', $error->details['limit_type']);
            $this->assertSame(1, $error->details['current_count']);
            $this->assertSame(1, $error->details['maximum_count']);
            $this->assertFalse($error->details['external_request_submitted']);
        }
    }

    public function test_astra_pending_status_updates_do_not_reserve_or_charge_twice(): void
    {
        config(['invoice_ai.budget_usd' => 2.0, 'invoice_ai.max_output_tokens' => 12000]);
        Http::fake(['*' => Http::response(['usage' => ['input_tokens' => 15000, 'output_tokens' => 12000]])]);

        $settled = new \App\Services\InvoiceVision\AstraBudget('settled', false, 1);
        $settled->reserve();
        $settled->settle(Http::get('https://example.invalid'));

        $pending = new \App\Services\InvoiceVision\AstraBudget('pending', false, 1);
        $pending->reserve();
        $pending->markPendingReason('provider_dispatch_started');

        $events = array_map(fn ($line) => json_decode($line, true),
            file(config('invoice_ai.ledger'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
        $latestById = [];
        foreach ($events as $event) $latestById[$event['id']] = $event;
        $this->assertSame(0.6, $latestById[$events[0]['id']]['micro'] / 1000000);
        $this->assertSame('provider_dispatch_started', $latestById[$events[count($events) - 1]['id']]['reason']);
        $this->assertSame(2, count($latestById));
    }

    public function test_astra_allows_five_configured_primary_attempts_then_reports_next_eligible_time(): void
    {
        config(['invoice_ai.budget_usd' => 4.2, 'invoice_ai.max_primary_attempts' => 5]);
        $oldest = time();
        for ($attempt = 0; $attempt < 5; $attempt++) {
            (new \App\Services\InvoiceVision\AstraBudget('same-document', false, 1))->reserve();
        }

        try {
            (new \App\Services\InvoiceVision\AstraBudget('same-document', false, 1))->reserve();
            $this->fail('The configured per-document request limit was not applied');
        } catch (\App\Services\InvoiceVision\AstraLimitException $error) {
            $this->assertSame(429, $error->getStatusCode());
            $this->assertSame('per_document_24h', $error->details['limit_type']);
            $this->assertSame(5, $error->details['current_count']);
            $this->assertSame(5, $error->details['maximum_count']);
            $this->assertGreaterThanOrEqual($oldest + 86400, strtotime($error->details['next_permitted_at']));
            $this->assertSame(5, $error->details['pending_reservations']['count']);
            $this->assertFalse($error->details['external_request_submitted']);
            $this->assertStringContainsString('USD 0.1000', $error->getMessage());
        }
    }

    public function test_astra_counts_settled_successes_and_provider_rejections_without_counting_them_as_pending(): void
    {
        config(['invoice_ai.budget_usd' => 10, 'invoice_ai.max_primary_attempts' => 1]);
        Http::fake(['*' => Http::sequence()
            ->push(['usage' => ['input_tokens' => 1000, 'output_tokens' => 100]])
            ->push(['error' => ['code' => 'rate_limit_exceeded']], 429)]);

        foreach (['settled-success', 'provider-rejection'] as $document) {
            $attempt = new \App\Services\InvoiceVision\AstraBudget($document, false, 1);
            $attempt->reserve();
            $response = Http::get('https://example.invalid');
            if ($document === 'provider-rejection') $this->assertSame(429, $response->status());
            $attempt->settle($response);
            $events = array_map(fn ($line) => json_decode($line, true),
                file(config('invoice_ai.ledger'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
            $settlement = $events[count($events) - 1];
            $this->assertSame($document === 'settled-success' ? 'success' : 'provider_failure', $settlement['outcome']);
            $this->assertSame($response->status(), $settlement['http_status']);
            $this->assertContains($settlement['usage_source'], ['provider_response', 'unavailable']);

            try {
                (new \App\Services\InvoiceVision\AstraBudget($document, false, 1))->reserve();
                $this->fail('A completed provider attempt was not counted toward the document limit');
            } catch (\App\Services\InvoiceVision\AstraLimitException $error) {
                $this->assertSame('per_document_24h', $error->details['limit_type']);
                $this->assertSame(1, $error->details['current_count']);
                $this->assertSame(0, $error->details['pending_reservations']['count']);
            }
        }
        Http::assertSentCount(2);
    }

    public function test_astra_enforces_six_reservations_per_minute_across_documents(): void
    {
        config(['invoice_ai.budget_usd' => 10, 'invoice_ai.max_primary_attempts' => 5]);
        for ($attempt = 0; $attempt < 6; $attempt++) {
            (new \App\Services\InvoiceVision\AstraBudget('document-'.$attempt, false, 1))->reserve();
        }

        try {
            (new \App\Services\InvoiceVision\AstraBudget('seventh-document', false, 1))->reserve();
            $this->fail('The six requests per minute limit was not applied');
        } catch (\App\Services\InvoiceVision\AstraLimitException $error) {
            $this->assertSame('per_minute', $error->details['limit_type']);
            $this->assertSame(6, $error->details['current_count']);
            $this->assertSame(6, $error->details['maximum_count']);
            $this->assertGreaterThan(0, $error->details['retry_after_seconds']);
            $this->assertFalse($error->details['external_request_submitted']);
        }
    }

    private function ledgerEvents(): array
    {
        return array_map(fn ($line) => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            file(config('invoice_ai.ledger'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
    }

    public function test_astra_local_validation_and_guard_failures_leave_no_hold(): void
    {
        $this->authenticate();
        Http::fake();
        config(['invoice_ai.openai_model' => 'gpt-6.3-astra', 'invoice_ai.openai_reasoning_effort' => 'invalid']);
        $this->scan()->assertStatus(503)->assertSee('reasoning effort');
        config(['invoice_ai.openai_reasoning_effort' => 'high', 'invoice_ai.budget_usd' => 0.49,
            'invoice_ai.max_output_tokens' => 12000, 'invoice_ai.openai_image_detail' => 'high']);
        $this->scan()->assertStatus(503)->assertJsonPath('limit.external_request_submitted', false);
        Http::assertNothingSent();
        $this->assertSame([], $this->ledgerEvents());
    }

    public function test_astra_usage_settles_before_invoice_parsing_and_carries_request_ids(): void
    {
        $this->authenticate();
        config(['invoice_ai.openai_model' => 'gpt-6.3-astra']);
        Http::fake(['*' => Http::response($this->openAiResponse('{'), 200, ['x-request-id' => 'req_test'])]);
        $this->scan()->assertStatus(502);
        $events = $this->ledgerEvents();
        $last = end($events);
        $this->assertSame(3896, $last['micro']);
        $this->assertSame('provider_response', $last['usage_source']);
        $this->assertSame('req_test', $last['provider_request_id']);
        $this->assertSame('gpt-6.3-astra', $events[0]['model']);
        Http::assertSent(fn (Request $r) => $r->hasHeader('X-Client-Request-Id', $last['id']));
    }

    public function test_astra_duplicate_settlement_is_idempotent_and_late_updates_cannot_reopen_it(): void
    {
        Http::fake(['*' => Http::response($this->openAiResponse('ok'))]);
        $hold = new \App\Services\InvoiceVision\AstraBudget('single', false, 1);
        $hold->reserve();
        $copy = clone $hold;
        $response = Http::get('https://example.invalid');
        $first = $hold->settle($response);
        $this->assertSame($first, $copy->settle($response));
        $this->assertCount(2, $this->ledgerEvents());
        $this->expectException(\LogicException::class);
        $copy->markPendingReason('connection_failure_submission_unknown');
    }

    public function test_astra_interruption_and_malformed_usage_stay_reserved_and_block_new_attempts(): void
    {
        config(['invoice_ai.budget_usd' => 2.2, 'invoice_ai.max_output_tokens' => 12000,
            'invoice_ai.openai_image_detail' => 'high']);
        $a = new \App\Services\InvoiceVision\AstraBudget('interrupted', false, 1);
        $a->reserve();
        $a->markPendingReason('provider_dispatch_started');
        unset($a);
        $b = new \App\Services\InvoiceVision\AstraBudget('malformed', false, 1);
        $b->reserve();
        Http::fake(['*' => Http::response(['usage' => ['input_tokens' => 50, 'output_tokens' => 20,
            'input_tokens_details' => ['cached_tokens' => 'invalid']]], 500)]);
        $this->assertTrue($b->settle(Http::get('https://example.invalid'))['usage_unknown']);
        $before = $this->ledgerEvents();
        try {
            (new \App\Services\InvoiceVision\AstraBudget('blocked', false, 1))->reserve();
            $this->fail('Expected spending block');
        } catch (\App\Services\InvoiceVision\AstraLimitException $error) {
            $this->assertSame(2, $error->details['pending_reservations']['count']);
            $this->assertSame(1.96, $error->details['pending_reservations']['estimated_usd']);
            $this->assertSame($before, $this->ledgerEvents());
        }
    }

    public function test_astra_ambiguous_provider_error_keeps_hold_until_usage_is_known(): void
    {
        Http::fake(['*' => Http::sequence()
            ->pushStatus(503)
            ->push(['usage' => ['input_tokens' => 1000, 'output_tokens' => 100]], 500)
            ->pushStatus(429)]);
        $budget = new \App\Services\InvoiceVision\AstraBudget('failure', false, 1);
        $budget->reserve();
        $this->assertTrue($budget->settle(Http::get('https://example.invalid'))['usage_unknown']);
        $events = $this->ledgerEvents();
        $this->assertSame('provider_failure_usage_unavailable', end($events)['reason']);
        $this->assertSame(0.012, $budget->settle(Http::get('https://example.invalid'))['cumulative_usd']);
        $settled = $this->ledgerEvents();
        $this->assertSame('provider_failure', end($settled)['outcome']);
        try {
            $budget->settle(Http::get('https://example.invalid'));
            $this->fail('Conflicting settlement replaced verified usage.');
        } catch (\LogicException) {
            $this->assertSame($settled, $this->ledgerEvents());
        }
    }

    public function test_astra_zero_byte_dns_failure_does_not_retain_a_hold(): void
    {
        $this->authenticate();
        config(['invoice_ai.openai_model' => 'gpt-6.3-astra']);
        $cause = new \GuzzleHttp\Exception\ConnectException('DNS failure',
            new \GuzzleHttp\Psr7\Request('POST', 'https://example.invalid'), null,
            ['errno' => 6, 'request_size' => 0, 'size_upload' => 0.0, 'http_code' => 0, 'redirect_count' => 0]);
        Http::fake(fn () => throw new ConnectionException('connection failed', 0, $cause));
        $this->scan()->assertStatus(503)->assertSee('before submission');
        $events = $this->ledgerEvents();
        $this->assertSame('not_submitted', end($events)['outcome']);
        $this->assertSame(0, end($events)['micro']);
    }

    public function test_astra_timeout_retains_its_reservation_without_automatic_replay(): void
    {
        $this->authenticate();
        config(['invoice_ai.openai_model' => 'gpt-6.3-astra', 'invoice_ai.retries' => 2]);
        $providerCalls = 0;
        Http::fake(function () use (&$providerCalls) {
            $providerCalls++;
            throw new ConnectionException('provider connection details');
        });

        $this->scan(['document_hash' => str_repeat('a', 64)])->assertStatus(504)
            ->assertSee('submission and usage are unknown')
            ->assertSee('reservation is retained');

        $this->assertSame(1, $providerCalls);
        $events = array_map(fn ($line) => json_decode($line, true),
            file(config('invoice_ai.ledger'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
        $reservations = array_values(array_filter($events, fn ($event) => isset($event['time'], $event['document'])));
        $this->assertCount(3, $reservations);
        $this->assertCount(1, array_unique(array_column($reservations, 'id')));
        $this->assertSame('reserved_before_dispatch', $reservations[0]['reason']);
        $this->assertSame('provider_dispatch_started', $reservations[1]['reason']);
        $this->assertSame('connection_failure_submission_unknown', $reservations[2]['reason']);
        $this->assertCount(0, array_filter($events, fn ($event) => isset($event['input'], $event['output'])));
    }

    public function test_astra_multipage_and_failed_usage_are_budgeted(): void
    {
        $this->authenticate();
        config(['invoice_ai.openai_model' => 'gpt-6.3-astra', 'invoice_ai.budget_usd' => 1.8,
            'invoice_ai.max_output_tokens' => 12000, 'invoice_ai.openai_image_detail' => 'high']);
        Http::fake(['*' => Http::response(['status' => 'incomplete'])]);
        $this->scan([], 2)->assertStatus(502);
        $this->scan()->assertStatus(503)->assertJsonPath('limit.limit_type', 'spending')
            ->assertJsonPath('limit.external_request_submitted', false)
            ->assertSee('USD 0.5000')->assertSee('USD 0.9800');
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.openai.com/v1/responses'
            && count($r['input'][0]['content']) === 2 && $r['max_output_tokens'] === 12000
            && $r['service_tier'] === 'default');
    }

    public function test_astra_rejects_request_errors_without_replay_or_leaks(): void
    {
        $this->authenticate();
        config(['invoice_ai.model' => 'stale/groq', 'invoice_ai.openai_model' => 'gpt-6.3-astra', 'invoice_ai.retries' => 2]);
        Http::fake(['*' => Http::sequence()->push(['error' => ['message' => 'SECRET']], 400)
            ->pushStatus(403)->pushStatus(500)->push(['status' => 'incomplete'])]);
        foreach ([502, 503, 502, 502] as $status) {
            $this->scan()->assertStatus($status)->assertDontSee('SECRET');
        }
        Http::assertSentCount(4);
        Http::assertSent(fn (Request $request) => $request['model'] === 'gpt-6.3-astra');
    }

    private function authenticate(): void
    {
        $user = new User(['role' => 'admin', 'is_active' => true]);
        $user->id = 1;
        $this->actingAs($user);
    }

    private function fixture(): array
    {
        return json_decode(file_get_contents(base_path('tests/fixtures/invoice-scanner/vision-invoice.json')), true, 32, JSON_THROW_ON_ERROR);
    }

    private function astraFixture(): array
    {
        $data = $this->fixture();
        $data['document'] = [
            'type' => 'tax_invoice',
            'title' => 'TAX INVOICE',
            'tables' => [['source_page' => 1, 'headings' => ['CODE', 'QTY', 'RATE', 'DIS%'], 'row_count' => count($data['items'])]],
            'annotations' => [],
            'field_evidence' => [],
        ];
        foreach (['supplier' => ['website', 'registration_number'], 'customer' => ['vat_number'],
            'invoice' => ['customer_reference', 'sales_order_number', 'delivery_date', 'delivery_date_raw',
                'sales_representative', 'sales_representative_phone']] as $group => $fields) {
            foreach ($fields as $field) {
                $data[$group][$field] ??= null;
            }
        }
        foreach ($data['items'] as &$row) {
            $row['source_text'] ??= $row['description'] ?: 'Synthetic invoice row';
            $row['discount_unclassified'] ??= null;
            $row['annotations'] = [];
            foreach (['quantity', 'unit_price', 'discount_percentage', 'discount_amount', 'tax_percentage',
                'tax_amount', 'line_total', 'gross_unit_price', 'net_unit_price', 'gross_line_total', 'net_line_total'] as $field) {
                if (is_int($row[$field] ?? null) || is_float($row[$field] ?? null)) {
                    $row[$field] = (string) $row[$field];
                }
            }
        }
        unset($row);
        foreach (['subtotal', 'discount', 'total_discount', 'line_discounts', 'vat', 'other_tax', 'delivery',
            'additional_charges', 'rounding', 'grand_total', 'handwritten_total', 'handwritten_discount'] as $field) {
            if (is_int($data['financials'][$field] ?? null) || is_float($data['financials'][$field] ?? null)) {
                $data['financials'][$field] = (string) $data['financials'][$field];
            }
        }
        foreach (['amount_paid', 'outstanding_balance'] as $field) {
            if (is_int($data['payment'][$field] ?? null) || is_float($data['payment'][$field] ?? null)) {
                $data['payment'][$field] = (string) $data['payment'][$field];
            }
        }

        return $data;
    }

    private function selectedImageHash(): string
    {
        return hash_file('sha256', base_path('tests/fixtures/invoice-scanner/synthetic-hardware-invoice.png'));
    }

    private function enableFinalTestMode(string $token): void
    {
        config([
            'app.env' => 'local',
            'invoice_ai.single_request_final_test' => true,
            'invoice_ai.live_test.approved' => true,
            'invoice_ai.openai_model' => 'gpt-6.3-astra',
            'invoice_ai.budget_usd' => 10,
            'invoice_ai.retries' => 0,
            'invoice_ai.openai_reasoning_effort' => 'low',
        ]);
        $this->withSession(['invoice_ai.final_test_token' => $token]);
    }

    public function test_final_test_mode_requires_consent_and_one_page_then_archives_replays_and_blocks_duplicates(): void
    {
        $this->authenticate();
        $token = bin2hex(random_bytes(32));
        $this->enableFinalTestMode($token);
        $data = $this->astraFixture();
        Http::fake(['*' => Http::response($this->openAiResponse(json_encode($data, JSON_THROW_ON_ERROR)), 200,
            ['x-request-id' => 'req_final_test'])]);
        $documentHash = hash('sha256', 'synthetic-final-test-invoice');
        $selectedImageHash = $this->selectedImageHash();

        $this->scan(['document_hash' => $documentHash, 'consent' => '0'])->assertUnprocessable();
        $this->scan(['document_hash' => $documentHash, 'final_test_token' => str_repeat('0', 64)])->assertStatus(419);
        $this->scan(['document_hash' => $documentHash], 2)->assertUnprocessable()->assertJsonValidationErrors('pages');
        $this->scan(['document_hash' => $documentHash, 'transcribe' => 'field'])
            ->assertUnprocessable()->assertJsonValidationErrors('transcribe');
        Http::assertNothingSent();

        $this->scan(['document_hash' => $documentHash])->assertOk()
            ->assertJsonPath('diagnostics.single_request_final_test', true)
            ->assertJsonPath('diagnostics.external_request_count', 1)
            ->assertJsonPath('diagnostics.replay_archive_saved', true)
            ->assertJsonPath('diagnostics.prompt_version', 'astra-extraction-v5.2')
            ->assertJsonPath('diagnostics.schema_version', 'supplier-document-v3');
        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($selectedImageHash): bool {
            $url = $request['input'][0]['content'][0]['image_url'] ?? '';
            $separator = strpos($url, ',');
            $bytes = $separator === false ? false : base64_decode(substr($url, $separator + 1), true);

            return $request['model'] === 'gpt-6.3-astra'
                && $request['reasoning']['effort'] === 'low'
                && $request['text']['format']['strict'] === true
                && is_string($bytes)
                && hash_equals($selectedImageHash, hash('sha256', $bytes));
        });

        $archives = new \App\Services\InvoiceVision\ReplayArchive;
        $archive = $archives->load(1, $documentHash);
        $this->assertIsArray($archive);
        $this->assertSame($selectedImageHash, $archive['selected_image_sha256']);
        $this->assertSame('gpt-6.3-astra', $archive['model']);
        $this->assertSame('passed', $archive['validation']['schema_validation']);
        $this->assertStringNotContainsString('test-openai',
            file_get_contents($this->finalTestDirectories[2].DIRECTORY_SEPARATOR.$archive['archive_id'].'.json'));

        $review = [
            'selected_image_sha256' => $selectedImageHash,
            'reconciliation_status' => 'mismatch',
            'financial_values' => ['printed_grand_total' => '100.00', 'difference' => '3.00'],
            'actionable_tasks' => 1,
            'unresolved_items' => 1,
            'blocking_checks' => 1,
            'transfer_ready' => false,
            'extraction_method' => 'OpenAI Vision',
        ];
        $this->postJson(route('purchases.invoice-scan.replay.review'), [
            'document_hash' => $documentHash,
            'review' => $review,
        ])->assertOk()->assertJsonPath('saved', true);
        $this->assertFileExists($this->finalTestDirectories[2].DIRECTORY_SEPARATOR
            .$archive['archive_id'].'.reviews.jsonl');

        $this->postJson(route('purchases.invoice-scan.replay'), ['document_hash' => $documentHash])
            ->assertOk()->assertJsonPath('diagnostics.replayed_offline', true)
            ->assertJsonPath('diagnostics.requests', 0)
            ->assertJsonPath('diagnostics.external_request_count', 0)
            ->assertJsonPath('invoice.document.type', 'tax_invoice');
        $this->travel(61)->seconds();
        $beforeDuplicate = $this->ledgerEvents();
        $this->scan(['document_hash' => $documentHash])->assertStatus(409)
            ->assertJsonPath('final_test_attempted', true)
            ->assertJsonPath('external_request_count', 0);
        $this->assertSame($beforeDuplicate, $this->ledgerEvents());
        Http::assertSentCount(1);
    }

    public function test_final_test_budget_rejection_submits_nothing_and_does_not_consume_the_one_request_guard(): void
    {
        $this->authenticate();
        $this->enableFinalTestMode(bin2hex(random_bytes(32)));
        config(['invoice_ai.budget_usd' => 0.40]);
        Http::fake(['*' => Http::response($this->openAiResponse(json_encode($this->astraFixture(), JSON_THROW_ON_ERROR)))]);
        $documentHash = hash('sha256', 'budget-blocked-final-test');

        $this->scan(['document_hash' => $documentHash])->assertStatus(503)
            ->assertJsonPath('limit.limit_type', 'spending')
            ->assertJsonPath('limit.external_request_submitted', false)
            ->assertJsonPath('final_test_attempted', false)
            ->assertJsonPath('external_request_count', 0);
        Http::assertNothingSent();
        $this->assertFalse((new \App\Services\InvoiceVision\SingleRequestGuard)
            ->wasAttempted(1, $documentHash));

        config(['invoice_ai.budget_usd' => 0.83]);
        $this->scan(['document_hash' => $documentHash])->assertOk()
            ->assertJsonPath('diagnostics.external_request_count', 1);
        Http::assertSentCount(1);
    }

    public function test_final_test_provider_errors_incomplete_and_malformed_outputs_are_never_retried(): void
    {
        $this->authenticate();
        $this->enableFinalTestMode(bin2hex(random_bytes(32)));
        Http::fake(['*' => Http::sequence()
            ->push(['error' => ['code' => 'rate_limit_exceeded']], 429)
            ->push(['status' => 'incomplete'])
            ->push($this->openAiResponse('not valid JSON'))]);
        $cases = [
            ['provider-rejection', 503],
            ['incomplete-response', 502],
            ['malformed-response', 502],
        ];

        foreach ($cases as [$name, $status]) {
            $this->travel(61)->seconds();
            $documentHash = hash('sha256', $name);
            $this->scan(['document_hash' => $documentHash])->assertStatus($status)
                ->assertJsonPath('single_request_final_test', true)
                ->assertJsonPath('final_test_attempted', true)
                ->assertJsonPath('external_request_count', 1);
            $this->scan(['document_hash' => $documentHash])->assertStatus(409);
            $this->postJson(route('purchases.invoice-scan.replay'), ['document_hash' => $documentHash])
                ->assertStatus(422)->assertJsonMissingPath('invoice');
        }

        Http::assertSentCount(3);
    }

    public function test_astra_allows_the_full_provider_timeout_before_settlement(): void
    {
        $this->authenticate();
        $this->enableFinalTestMode(bin2hex(random_bytes(32)));
        config(['invoice_ai.timeout' => 300]);
        $payload = $this->openAiResponse(json_encode($this->astraFixture(), JSON_THROW_ON_ERROR));
        $observedLimit = null;
        Http::fake(function () use (&$observedLimit, $payload) {
            $observedLimit = (int) ini_get('max_execution_time');
            // Opt-in real delay for the Windows PHP timer regression, without any network traffic.
            if (getenv('INVOICE_SLOW_MOCK') === '1') {
                sleep(32);
            }
            return Http::response($payload, 200, ['x-request-id' => 'req_delayed_mock']);
        });

        $previous = (int) ini_get('max_execution_time');
        try {
            ini_set('max_execution_time', '30');
            if (! function_exists('set_time_limit')) {
                $this->scan()->assertStatus(503)->assertSee('PHP execution limit')->assertJsonPath('external_request_count', 0);
                Http::assertNothingSent();
                $this->assertSame([], $this->ledgerEvents());
                return;
            }
            $this->scan()->assertOk()->assertJsonPath('diagnostics.replay_archive_saved', true);
            $this->assertGreaterThan(300, $observedLimit);
            $this->assertSame(30, (int) ini_get('max_execution_time'));
            Http::assertSentCount(1);
            $events = $this->ledgerEvents();
            $this->assertCount(1, array_unique(array_column($events, 'id')));
            $this->assertSame('success', end($events)['outcome']);
        } finally {
            ini_set('max_execution_time', (string) $previous);
        }
    }

    public function test_interrupted_request_keeps_its_hold_and_does_not_create_a_replay_on_conflict(): void
    {
        $this->authenticate();
        $this->enableFinalTestMode(bin2hex(random_bytes(32)));
        $document = hash('sha256', 'interrupted-test-invoice');
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;
            throw new \RuntimeException('private-test-message');
        });
        \Illuminate\Support\Facades\Log::spy();
        $this->scan(['document_hash' => $document])->assertStatus(500)
            ->assertJsonPath('final_test_attempted', true)
            ->assertSee('check the private archive')
            ->assertDontSee('private-test-message');
        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')->once()
            ->with('Invoice extraction interrupted', \Mockery::on(fn ($data) =>
                array_keys($data) === ['error_type', 'file', 'line', 'attempt_marker']
                && $data['attempt_marker'] && ! str_contains(json_encode($data), 'private-test-message')));
        $events = $this->ledgerEvents();
        $this->assertSame('provider_dispatch_started', end($events)['reason']);
        $this->scan(['document_hash' => $document])->assertStatus(409)
            ->assertJsonPath('external_request_count', 0);
        $this->assertSame(1, $calls);
        $this->assertSame($events, $this->ledgerEvents());
        $this->assertFalse((new \App\Services\InvoiceVision\ReplayArchive)->exists(1, $document));
    }

    public function test_final_test_timeout_keeps_the_attempt_guard_and_never_replays_the_request(): void
    {
        $this->authenticate();
        $this->enableFinalTestMode(bin2hex(random_bytes(32)));
        $providerCalls = 0;
        Http::fake(function () use (&$providerCalls) {
            $providerCalls++;
            throw new ConnectionException('simulated timeout');
        });
        $documentHash = hash('sha256', 'timed-out-final-test');

        $this->scan(['document_hash' => $documentHash])->assertStatus(504)
            ->assertJsonPath('final_test_attempted', true)
            ->assertJsonPath('external_request_count', 1)
            ->assertSee('submission and usage are unknown');
        $this->scan(['document_hash' => $documentHash])->assertStatus(409);
        $this->assertSame(1, $providerCalls);
        $this->assertTrue((new \App\Services\InvoiceVision\SingleRequestGuard)
            ->wasAttempted(1, $documentHash));
    }

    private function scan(array $changes = [], int $pageCount = 1): TestResponse
    {
        $fixturePath = base_path('tests/fixtures/invoice-scanner/synthetic-hardware-invoice.png');
        $pages = array_map(fn () => new UploadedFile(
            $fixturePath, 'test.png', 'image/png', null, true,
        ), range(1, $pageCount));
        $values = [
            'document_hash' => hash('sha256', random_bytes(16)),
            'consent' => '1',
            'pages' => $pages,
        ];
        if (config('invoice_ai.single_request_final_test')) {
            $values['selected_image_hash'] = hash_file('sha256', $fixturePath);
            $values['final_test_token'] = session('invoice_ai.final_test_token');
        }

        return $this->post(route('purchases.invoice-scan.vision'), array_replace($values, $changes), [
            'Accept' => 'application/json',
        ]);
    }

    private function openAiResponse(string $text): array
    {
        return [
            'status' => 'completed',
            'output' => [['content' => [['type' => 'output_text', 'text' => $text]]]],
            'usage' => ['input_tokens' => 112, 'output_tokens_details' => ['reasoning_tokens' => 10], 'output_tokens' => 75],
        ];
    }

    private function groqResponse(string $text, string $finish = 'stop'): array
    {
        return [
            'choices' => [['finish_reason' => $finish, 'message' => ['content' => $text]]],
            'usage' => ['prompt_tokens' => 2080, 'completion_tokens' => 700],
        ];
    }

    public function test_groq_uses_image_data_json_mode_and_validates_before_returning(): void
    {
        $this->authenticate();
        config(['invoice_ai.provider' => 'groq']);
        Http::fake(['api.groq.com/*' => Http::response($this->groqResponse(json_encode($this->fixture())))]);
        $this->scan()->assertOk()->assertJsonPath('diagnostics.provider', 'groq')
            ->assertJsonPath('diagnostics.input_tokens', 2080)
            ->assertJsonPath('invoice.payment.method', 'credit');

        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer test-groq')
            && $request->url() === 'https://api.groq.com/openai/v1/chat/completions'
            && $request['model'] === 'qwen/qwen3.8-27b'
            && $request['response_format']['type'] === 'json_object'
            && str_starts_with($request['messages'][1]['content'][1]['image_url']['url'], 'data:image/png;base64,'));
    }

    public function test_optional_visual_transcription_uses_one_groq_request_and_preserves_source_cells(): void
    {
        $this->authenticate();
        config(['invoice_ai.provider' => 'groq', 'invoice_ai.visual_transcription' => true]);
        $fixture = file_get_contents(base_path('tests/fixtures/invoice-scanner/visual-invoice-transcription.json'));
        Http::fake(['*' => Http::response($this->groqResponse($fixture))]);

        $this->scan(['transcribe' => 'table'])->assertOk()
            ->assertJsonMissingPath('invoice')
            ->assertJsonPath('transcription.rows.0.0', '0007')
            ->assertJsonPath('transcription.rows.0.6', '55%')
            ->assertJsonPath('diagnostics.requests', 1);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => str_contains($request['messages'][0]['content'], 'Transcribe this table image verbatim'));
    }

    public function test_visual_transcription_validates_consent_configuration_and_single_crop_limit(): void
    {
        $this->authenticate();
        config(['invoice_ai.provider' => 'groq', 'invoice_ai.visual_transcription' => false]);
        $this->scan(['transcribe' => 'table'])->assertForbidden();
        config(['invoice_ai.visual_transcription' => true]);
        $this->scan(['transcribe' => 'summary', 'consent' => '0'])->assertUnprocessable();
        $this->scan(['transcribe' => 'summary'], 2)->assertUnprocessable()->assertJsonValidationErrors('pages');
        Http::assertNothingSent();
    }

    public function test_disputed_field_crop_uses_a_small_completion_budget_with_full_transcription_disabled(): void
    {
        $this->authenticate();
        config(['invoice_ai.provider' => 'groq', 'invoice_ai.visual_transcription' => false]);
        $fixture = [
            'processed_pages' => [1], 'headings' => [], 'rows' => [], 'annotations' => [], 'warnings' => [],
            'summary' => [['label' => null, 'amount' => '35%', 'handwritten' => false]],
        ];
        Http::fake(['*' => Http::response($this->groqResponse(json_encode($fixture, JSON_THROW_ON_ERROR)))]);

        $this->scan(['transcribe' => 'field', 'consent' => '0'])->assertUnprocessable();
        $this->scan(['transcribe' => 'field'], 2)->assertUnprocessable();
        $this->scan(['transcribe' => 'field'])->assertOk()
            ->assertJsonPath('transcription.summary.0.amount', '35%')
            ->assertJsonPath('diagnostics.region', 'field');
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['max_completion_tokens'] === 500);
    }

    public function test_visual_transcription_rejects_a_shifted_row_without_retrying(): void
    {
        $this->authenticate();
        config(['invoice_ai.provider' => 'groq', 'invoice_ai.visual_transcription' => true, 'invoice_ai.retries' => 2]);
        $fixture = json_decode(file_get_contents(base_path('tests/fixtures/invoice-scanner/visual-invoice-transcription.json')), true, 24, JSON_THROW_ON_ERROR);
        array_pop($fixture['rows'][0]);
        Http::fake(['*' => Http::response($this->groqResponse(json_encode($fixture, JSON_THROW_ON_ERROR)))]);

        $this->scan(['transcribe' => 'page'])->assertStatus(502)->assertJsonMissingPath('transcription');
        Http::assertSentCount(1);
    }

    public function test_groq_batches_pages_without_deduplicating_rows_or_accepting_conflicting_totals(): void
    {
        $this->authenticate();
        config(['invoice_ai.provider' => 'groq']);
        $first = $this->fixture();
        $first['processed_pages'] = [1, 2];
        $first['items'][] = array_replace($first['items'][0], ['source_page' => 2]);
        $last = $this->fixture();
        $last['financials']['grand_total'] = 999;
        Http::fake(['*' => Http::sequence()
            ->push($this->groqResponse(json_encode($first)))
            ->push($this->groqResponse(json_encode($last)))]);

        $this->scan(pageCount: 3)->assertOk()->assertJsonPath('invoice.processed_pages', [1, 2, 3])
            ->assertJsonPath('invoice.items.2.source_page', 3)
            ->assertJsonPath('invoice.financials.grand_total', null)
            ->assertJsonPath('invoice.batch_conflicts.0', 'financials.grand_total')
            ->assertJsonPath('diagnostics.requests', 2)->assertJsonPath('diagnostics.output_tokens', 1400);
        Http::assertSentCount(2);
    }

    public function test_groq_never_returns_a_partial_document_after_a_failed_batch(): void
    {
        $this->authenticate();
        config(['invoice_ai.provider' => 'groq']);
        $first = $this->fixture();
        $first['processed_pages'] = [1, 2];
        Http::fake(['*' => Http::sequence()
            ->push($this->groqResponse(json_encode($first)))
            ->pushStatus(429)]);
        $this->scan(pageCount: 3)->assertStatus(503)->assertJsonMissingPath('invoice')
            ->assertJsonPath('message', 'Groq pages 3–3 failed. Groq API rate limit reached.');
    }

    public function test_dense_groq_responses_keep_fifty_rows_ordered_across_five_pages(): void
    {
        $this->authenticate();
        config(['invoice_ai.provider' => 'groq']);
        $fixture = $this->fixture();
        $sequence = Http::sequence();
        foreach ([2, 2, 1] as $batch => $pageCount) {
            $document = $fixture;
            $document['processed_pages'] = range(1, $pageCount);
            $document['items'] = array_map(fn ($index) => array_replace($fixture['items'][0], [
                'product_code' => sprintf('D%03d', $batch * 20 + $index + 1),
                'row_number' => $index + 1,
                'source_page' => intdiv($index, 10) + 1,
            ]), range(0, $pageCount * 10 - 1));
            $sequence->push($this->groqResponse(json_encode($document, JSON_THROW_ON_ERROR)));
        }
        Http::fake(['*' => $sequence]);
        $response = $this->scan(pageCount: 5)->assertOk()
            ->assertJsonPath('invoice.processed_pages', [1, 2, 3, 4, 5])
            ->assertJsonPath('diagnostics.requests', 3)
            ->assertJsonCount(50, 'invoice.items');
        foreach ($response->json('invoice.items') as $index => $row) {
            $this->assertSame(sprintf('D%03d', $index + 1), $row['product_code']);
            $this->assertSame(intdiv($index, 10) + 1, $row['source_page']);
        }
    }

    public function test_groq_without_a_key_or_explicit_consent_sends_nothing(): void
    {
        $this->authenticate();
        config(['invoice_ai.provider' => 'groq', 'invoice_ai.keys.groq' => null]);
        $this->scan()->assertStatus(503)->assertJsonPath('message', 'Groq API key is missing. Configure GROQ_API_KEY in the POS .env file.');
        $this->scan(['consent' => '0'])->assertUnprocessable();
        config(['invoice_ai.allow_external' => false]);
        $this->scan()->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_groq_maps_upstream_errors_and_honors_a_long_retry_after(): void
    {
        $this->authenticate();
        config(['invoice_ai.provider' => 'groq', 'invoice_ai.retries' => 1]);
        Http::fake(['*' => Http::sequence()
            ->pushStatus(401)->pushStatus(404)->push([], 429, ['Retry-After' => '45.5'])
            ->push(['error' => ['code' => 'insufficient_quota']], 429)]);
        $this->scan()->assertJsonPath('message', 'Groq rejected the configured API key.');
        $this->scan()->assertJsonPath('message', 'The configured Groq Vision model is unavailable.');
        $this->scan()->assertJsonPath('message', 'Groq API rate limit reached.');
        $this->scan()->assertJsonPath('message', 'Groq API quota is exhausted.');
        Http::assertSentCount(4);
    }

    public function test_groq_rejects_invalid_schema_and_truncation(): void
    {
        $this->authenticate();
        config(['invoice_ai.provider' => 'groq']);
        Http::fake(['*' => Http::sequence()
            ->push($this->groqResponse('{'))->push($this->groqResponse('{}'))
            ->push($this->groqResponse(json_encode($this->fixture()), 'length'))]);
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->scan()->assertStatus(502)->assertJsonMissingPath('invoice');
        }
        Http::assertSentCount(3);
    }

    public function test_groq_timeout_stops_without_repeating_the_request(): void
    {
        $this->authenticate();
        config(['invoice_ai.provider' => 'groq', 'invoice_ai.retries' => 2]);
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;
            throw new ConnectionException('Internal connection details');
        });
        $this->scan()->assertStatus(504)->assertJsonPath('message', 'Groq connection failed or timed out.');
        $this->assertSame(1, $attempts);
    }

    public function test_openai_uses_vision_and_strict_schema_and_preserves_credit_as_extraction(): void
    {
        $this->authenticate();
        Http::fake(['api.openai.com/*' => Http::response($this->openAiResponse(json_encode($this->fixture())))]);
        $this->scan()->assertOk()->assertJsonPath('invoice.payment.method', 'credit')
            ->assertJsonPath('diagnostics.input_tokens', 112)->assertHeader('cache-control', 'no-store, private');
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer test-openai')
            && $request['model'] === 'gpt-5.4-mini'
            && $request['text']['format']['strict'] === true
            && $request['store'] === false
            && str_starts_with($request['input'][0]['content'][0]['image_url'], 'data:image/png;base64,'));
    }

    public function test_layout_response_preserves_unlabelled_amount_and_never_prompts_with_reference_answers(): void
    {
        $this->authenticate();
        config(['invoice_ai.openai_model' => 'gpt-6.3-astra']);
        $json = file_get_contents(base_path('tests/fixtures/invoice-scanner/layout-response.json'));
        Http::fake(['*' => Http::response($this->openAiResponse($json))]);
        $this->scan()->assertOk()->assertJsonCount(9, 'invoice.items')
            ->assertJsonPath('invoice.items.4.product_code', 'SYN-ITEM-005')
            ->assertJsonPath('invoice.financials.grand_total_label', null)
            ->assertJsonPath('invoice.financials.grand_total', '2405.75')
            ->assertJsonPath('invoice.supplier.name', null);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => str_contains($request['instructions'], 'document.tables')
            && ! str_contains($request['instructions'], 'SYN-INV-001')
            && ! str_contains($request['instructions'], '2405.75'));
    }

    public function test_astra_preserves_decimal_strings_and_row_markings_using_mocked_responses(): void
    {
        $this->authenticate();
        config(['invoice_ai.openai_model' => 'gpt-6.3-astra']);
        $data = $this->fixture();
        $data['document'] = ['type' => 'tax_invoice', 'title' => 'TAX INVOICE', 'annotations' => [], 'field_evidence' => [[
            'field' => 'invoice.number', 'row' => null, 'raw' => '00A1', 'source_page' => 1, 'status' => 'visible',
            'alternatives' => [], 'reason' => null,
        ]]];
        foreach (['items', 'financials', 'payment'] as $group) {
            $fields = \App\Services\InvoiceVision\InvoiceSchema::definition()['properties'][$group];
            $rows = $group === 'items' ? $data[$group] : [$data[$group]];
            $columns = $group === 'items' ? $fields['items']['properties'] : $fields['properties'];
            foreach ($rows as &$row) {
                foreach ($columns as $key => $schema) {
                    if (($schema['type'][0] ?? null) === 'number' && isset($row[$key])) {
                        $row[$key] = (string) $row[$key];
                    }
                }
                if ($group === 'items') {
                    $row['discount_unclassified'] ??= null;
                    $row['annotations'] = [];
                }
            }
            unset($row);
            $data[$group] = $group === 'items' ? $rows : $rows[0];
        }
        $data['items'][0]['annotations'][] = ['kind' => 'crossed_out', 'field' => 'product_code', 'raw' => '0042', 'source_page' => 1,
            'candidate' => null, 'nearby_field' => 'product_code', 'association_uncertain' => false, 'alternatives' => []];
        $data['items'][0]['annotations'][] = array_replace($data['items'][0]['annotations'][0], [
            'kind' => 'handwritten', 'field' => 'quantity_deduction', 'raw' => 'less one', 'candidate' => '1',
        ]);
        $data['document']['tables'] = [['source_page' => 1, 'headings' => ['CODE', 'QTY', 'DIS%'], 'row_count' => 1]];
        $data['financials']['total_quantity'] = '6.00';
        $data['financials']['total_discount_label'] = 'Total Discount Amount';
        $data['items'][0]['unit_price'] = '20.00';
        $invalid = $data;
        $invalid['items'][0]['annotations'][0]['source_page'] = 2;
        $invalidQuantity = $data;
        $invalidQuantity['items'][0]['quantity'] = '-1';
        $invalidDiscount = $data;
        $invalidDiscount['items'][0]['discount_percentage'] = '125';
        $repeatedRow = $data;
        $repeatedRow['items'][] = $data['items'][0];
        Http::fake(['*' => Http::sequence()->push($this->openAiResponse(json_encode($data)))
            ->push($this->openAiResponse(json_encode($invalid)))
            ->push($this->openAiResponse(json_encode($invalidQuantity)))
            ->push($this->openAiResponse(json_encode($invalidDiscount)))
            ->push($this->openAiResponse(json_encode($repeatedRow)))]);
        $this->scan()->assertOk()->assertJsonPath('diagnostics.reasoning_tokens', 10)->assertJsonPath('diagnostics.estimated_usd', 0.003896)
            ->assertJsonPath('diagnostics.prompt_version', 'astra-extraction-v5.2')
            ->assertJsonPath('diagnostics.schema_version', 'supplier-document-v3')
            ->assertJsonPath('invoice.document.tables.0.headings.2', 'DIS%')
            ->assertJsonPath('invoice.financials.total_quantity', '6.00')
            ->assertJsonPath('invoice.items.0.annotations.1.candidate', '1')
            ->assertJsonPath('invoice.document.type', 'tax_invoice')
            ->assertJsonPath('invoice.document.field_evidence.0.raw', '00A1')
            ->assertJsonPath('invoice.items.0.unit_price', '20.00')
            ->assertJsonPath('invoice.items.0.annotations.0.raw', '0042');
        for ($index = 0; $index < 4; $index++) {
            $this->scan()->assertStatus(502)->assertJsonMissingPath('invoice');
        }
        Http::assertSent(fn (Request $request) => $request['model'] === 'gpt-6.3-astra'
            && $request['reasoning']['effort'] === 'low' && $request['store'] === false
            && !isset($request['tools']) && $request['text']['format']['strict'] === true
            && str_contains($request['instructions'], 'map each printed table')
            && str_contains($request['instructions'], 'Never infer a printed discount from gross and net arithmetic'));
    }

    public function test_openai_refusal_cannot_be_returned_as_a_successful_extraction(): void
    {
        $this->authenticate();
        Http::fake(['*' => Http::response([
            'status' => 'completed',
            'output' => [['content' => [['type' => 'refusal', 'refusal' => 'test']]]],
        ])]);
        $this->scan()->assertStatus(502)->assertJsonMissingPath('invoice');
        Http::assertSentCount(1);
    }

    public function test_openai_field_crop_requires_opt_in_and_keeps_its_completion_budget_small(): void
    {
        $this->authenticate();
        config(['invoice_ai.openai_model' => 'gpt-6.3-astra']);
        $this->scan(['transcribe' => 'field'])->assertForbidden();
        Http::assertNothingSent();
        config(['invoice_ai.openai_targeted_verification' => true]);
        $data = [
            'raw' => '35%', 'value' => '35%', 'origin' => 'handwritten',
            'alternatives' => ['55%'], 'status' => 'ambiguous', 'sufficient_context' => true,
            'human_review_required' => false,
        ];
        Http::fake(['*' => Http::response($this->openAiResponse(json_encode($data)))]);
        $this->scan(['transcribe' => 'field', 'verification_field' => 'discount', 'expected_value' => 'SENTINEL-EXPECTED'])->assertOk()
            ->assertJsonPath('verification.field', 'discount')
            ->assertJsonPath('verification.value', '35%')
            ->assertJsonPath('verification.human_review_required', true)
            ->assertJsonPath('diagnostics.provider', 'openai');
        Http::assertSent(fn (Request $request) => $request['max_output_tokens'] === 2500
            && $request['reasoning']['effort'] === 'low'
            && str_contains($request['instructions'], 'Requested field category: discount')
            && ! str_contains($request->body(), 'SENTINEL-EXPECTED'));
    }

    public function test_openai_missing_key_requires_no_provider_call(): void
    {
        $this->authenticate();
        config(['invoice_ai.keys.openai' => null]);
        $this->scan()->assertStatus(503)->assertJsonPath('message',
            'OpenAI live extraction is not configured. Local extraction remains available.');
        Http::assertNothingSent();
    }

    public function test_openai_permissions_verification_and_billing_are_not_key_errors(): void
    {
        $this->authenticate();
        config(['invoice_ai.retries' => 2]);
        Http::fake(['*' => Http::sequence()
            ->push(['error' => ['message' => 'Missing scopes: SECRET']], 401)
            ->push(['error' => ['message' => 'Your organization must be verified SECRET']], 403)
            ->push(['error' => ['code' => 'credit_balance_exhausted']], 429)
            ->push(['error' => ['code' => 'organization_spend_limit_exceeded']], 429)]);
        foreach (['lacks permission', 'organization verification', 'spending limit', 'spending limit'] as $message) {
            $this->scan()->assertStatus(503)->assertSee($message)->assertDontSee('SECRET');
        }
        Http::assertSentCount(4);
    }

    public function test_openai_live_failure_shapes_are_distinguished_in_mocked_requests(): void
    {
        $this->authenticate();
        config(['invoice_ai.retries' => 2]);
        Http::fake(['*' => Http::sequence()
            ->push(['error' => ['code' => 'invalid_api_key']], 401)
            ->push(['error' => ['code' => 'insufficient_quota']], 429)
            ->push(['error' => ['code' => 'rate_limit_exceeded']], 429, ['Retry-After' => '60'])
            ->push(['error' => ['code' => 'model_not_found']], 404)
            ->push(['status' => 'incomplete', 'incomplete_details' => ['reason' => 'max_output_tokens']])]);
        $this->scan()->assertStatus(503)->assertJsonPath('message',
            'OpenAI rejected the API key. Replace OPENAI_API_KEY in the POS .env file.');
        $this->scan()->assertStatus(503)->assertJsonPath('message', 'Invoice AI provider quota is exhausted.');
        $this->scan()->assertStatus(503)->assertSee('OpenAI provider rate limit reached')
            ->assertJsonPath('limit.limit_type', 'external_provider_rate_limit')
            ->assertJsonPath('limit.external_request_submitted', true)
            ->assertJsonPath('limit.retry_after_seconds', 60);
        $this->scan()->assertStatus(503)->assertJsonPath('message',
            'The configured OpenAI invoice model is unavailable.');
        $this->scan()->assertStatus(502)->assertJsonPath('message',
            'OpenAI invoice output reached its token limit. Review fewer pages or use local extraction.');
        Http::assertSentCount(5);
    }

    public function test_gemini_preserves_page_order_repeated_products_and_unreadable_rows(): void
    {
        $this->authenticate();
        config(['invoice_ai.provider' => 'gemini']);
        $data = $this->fixture();
        $data['processed_pages'] = [1, 2];
        $data['items'][] = array_replace($data['items'][0], ['source_page' => 2, 'quantity' => null, 'requires_review' => true]);
        $data['invoice']['date_raw'] = '04/05/26';
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($data)]]]]],
            'usageMetadata' => ['promptTokenCount' => 200, 'candidatesTokenCount' => 100, 'thoughtsTokenCount' => 25],
        ])]);
        $this->scan(pageCount: 2)->assertOk()->assertJsonCount(2, 'invoice.items')
            ->assertJsonPath('invoice.items.1.source_page', 2)->assertJsonPath('invoice.items.1.quantity', null)
            ->assertJsonPath('invoice.invoice.date', null)->assertJsonPath('diagnostics.output_tokens', 125)
            ->assertJsonPath('diagnostics.http_status', 200);
        Http::assertSent(fn (Request $request) => $request->hasHeader('x-goog-api-key', 'test-gemini')
            && str_ends_with($request->url(), 'gemini-3.8-flash:generateContent')
            && $request['generationConfig']['responseMimeType'] === 'application/json'
            && count($request['contents'][0]['parts']) === 2);
    }

    public static function invalidOutputs(): array
    {
        return [
            'invalid JSON' => ['json'],
            'missing keys' => ['missing'],
            'unexpected keys' => ['extra'],
            'wrong type' => ['type'],
            'missing page' => ['page'],
        ];
    }

    #[DataProvider('invalidOutputs')]
    public function test_invalid_output_fails_without_replay(string $kind): void
    {
        $this->authenticate();
        $data = $this->fixture();
        switch ($kind) {
            case 'missing': unset($data['supplier']['name']); break;
            case 'extra': $data['items'][0]['database_id'] = 123; break;
            case 'type': $data['items'][0]['quantity'] = '6'; break;
            case 'page': $data['processed_pages'] = []; break;
        }
        Http::fake(['*' => Http::response($this->openAiResponse($kind === 'json' ? 'broken' : json_encode($data)))]);
        $this->scan()->assertStatus(502)->assertJsonPath('message', 'Invoice AI returned incomplete or invalid structured data.');
        Http::assertSentCount(1);
    }

    public function test_requires_authentication_permission_and_explicit_scan_consent(): void
    {
        $this->scan()->assertUnauthorized();
        $this->authenticate();
        config(['invoice_ai.allow_external' => false]);
        $this->scan()->assertForbidden();
        config(['invoice_ai.allow_external' => true]);
        $this->scan(['consent' => '0'])->assertUnprocessable()->assertJsonValidationErrors('consent');
        $this->scan(['pages' => [UploadedFile::fake()->createWithContent('image.png', 'plaintext')]])
            ->assertUnprocessable()->assertJsonValidationErrors('pages.0');
        config(['invoice_ai.max_pages' => 1]);
        $this->scan(pageCount: 2)->assertUnprocessable()->assertJsonValidationErrors('pages');
        Http::assertNothingSent();
    }

    public function test_maps_credential_quota_and_rate_limit_failures_without_leaking_provider_details(): void
    {
        $this->authenticate();
        Http::fake(['*' => Http::sequence()
            ->push(['error' => ['message' => 'credential details']], 401)
            ->push(['error' => ['code' => 'insufficient_quota']], 429)
            ->pushStatus(429)]);
        $this->scan()->assertStatus(503)->assertJsonPath('message', 'Invoice AI rejected its configured credentials.');
        $this->scan()->assertStatus(503)->assertJsonPath('message', 'Invoice AI provider quota is exhausted.');
        $this->scan()->assertStatus(503)->assertSee('OpenAI provider rate limit reached')
            ->assertJsonPath('limit.external_request_submitted', true);
    }

    public function test_groq_output_token_rate_limit_is_distinguished_from_quota_and_not_retried(): void
    {
        $this->authenticate();
        config(['invoice_ai.provider' => 'groq', 'invoice_ai.keys.groq' => 'test-key', 'invoice_ai.retries' => 2]);
        Http::fake(['*' => Http::response(['error' => [
            'code' => 'rate_limit_exceeded',
            'message' => 'Provider account quota for output tokens per minute (OTPM) reached.',
        ]], 429)]);

        $this->scan()->assertStatus(503)->assertJsonPath('message',
            'Groq output-token rate limit reached. Wait for the limit to reset before retrying AI extraction.');
        Http::assertSentCount(1);
    }

    public function test_connection_timeout_is_not_retried(): void
    {
        $this->authenticate();
        config(['invoice_ai.retries' => 2]);
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;
            throw new ConnectionException('secrets must not be returned');
        });
        $this->scan()->assertStatus(504)->assertJsonPath('message', 'Invoice AI connection failed or timed out.');
        $this->assertSame(1, $attempts);
    }

    public function test_gemini_free_tier_denial_is_distinguished_from_invalid_credentials(): void
    {
        $this->authenticate();
        config(['invoice_ai.provider' => 'gemini']);
        Http::fake(['*' => Http::response(['error' => [
            'status' => 'PERMISSION_DENIED',
            'message' => 'The Gemini API free tier is not available for this project.',
        ]], 403)]);
        $this->scan()->assertStatus(503)
            ->assertJsonPath('message', 'Gemini free tier is unavailable for the configured project (Google HTTP 403).');
        Http::assertSentCount(1);
    }

    public function test_certificate_failure_has_a_specific_sanitized_message(): void
    {
        $this->authenticate();
        Http::fake(fn () => throw new ConnectionException('cURL error 60: internal connection details'));
        $this->scan()->assertStatus(502)
            ->assertJsonPath('message', 'Invoice AI could not verify the provider HTTPS certificate.');
    }

    public function test_rate_limit_retry_is_bounded(): void
    {
        $this->authenticate();
        config(['invoice_ai.retries' => 1]);
        Http::fake(['*' => Http::sequence()->pushStatus(429)->pushStatus(429)]);
        $this->scan()->assertStatus(503);
        Http::assertSentCount(2);
    }

    public function test_an_identical_in_flight_scan_does_not_submit_to_provider_again(): void
    {
        $this->authenticate();
        $pageHash = hash_file('sha256', base_path('tests/fixtures/invoice-scanner/synthetic-hardware-invoice.png'));
        $lock = Cache::lock('invoice-vision:1:'.hash('sha256', $pageHash), 30);
        $this->assertTrue($lock->get());
        try {
            $this->scan()->assertConflict();
            Http::assertNothingSent();
        } finally {
            $lock->release();
        }
    }
}
