<?php

namespace App\Http\Controllers;

use App\Services\InvoiceVision\Extractor;
use App\Services\InvoiceVision\IndependentReading;
use App\Services\InvoiceVision\AstraLimitException;
use App\Services\InvoiceVision\InvoiceSchema;
use App\Services\InvoiceVision\OpenAi;
use App\Services\InvoiceVision\ReplayArchive;
use App\Services\InvoiceVision\SingleRequestGuard;
use App\Services\InvoiceVision\VisualTranscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class InvoiceVisionController extends Controller
{
    public function __invoke(Request $request, Extractor $extractor, SingleRequestGuard $guard): JsonResponse
    {
        // Native fatal traces can otherwise include the API key and invoice arguments.
        ini_set('zend.exception_ignore_args', '1');
        ini_set('display_errors', '0');
        $singleRequestMode = (bool) config('invoice_ai.single_request_final_test');
        $normalModeEnabled = (bool) config('invoice_ai.normal_mode_enabled');
        if ($singleRequestMode && $normalModeEnabled) {
            return response()->json(['message' => 'Choose either normal AI mode or single-request final-test mode, not both.'], 503)
                ->header('Cache-Control', 'no-store');
        }
        abort_unless(config('invoice_ai.enabled') && config('invoice_ai.allow_external'), 403, 'External invoice extraction is disabled.');
        $normalModelSupported = config('app.env') === 'testing'
            || (config('invoice_ai.provider') === 'openai'
                && is_string(config('invoice_ai.openai_model'))
                && OpenAi::usesAstra(config('invoice_ai.openai_model')));
        if (! $singleRequestMode && ! $normalModeEnabled && config('app.env') !== 'testing') {
            abort(403, 'Normal paid invoice extraction is disabled.');
        }
        if (! $singleRequestMode && $normalModeEnabled && ! $normalModelSupported) {
            return response()->json([
                'message' => 'Normal paid mode currently requires the configured OpenAI Astra model.',
            ], 503)->header('Cache-Control', 'no-store');
        }
        if ($singleRequestMode && (config('app.env') !== 'local'
            || config('invoice_ai.provider') !== 'openai'
            || config('invoice_ai.openai_model') !== OpenAi::ASTRA_MODEL)) {
            return response()->json([
                'message' => 'Single-request final-test mode is available only for the configured Astra model in the local environment.',
            ], 503)->header('Cache-Control', 'no-store');
        }
        $maxBytes = config('invoice_ai.max_bytes');
        $validated = $request->validate([
            'document_hash' => ($singleRequestMode ? 'required' : 'sometimes|required').'|regex:/^[a-f0-9]{64}$/D',
            'selected_image_hash' => ($singleRequestMode ? 'required' : 'prohibited').'|regex:/^[a-f0-9]{64}$/D',
            'final_test_token' => $singleRequestMode ? 'required|string|size:64' : 'prohibited',
            'consent' => 'required|accepted',
            'transcribe' => $singleRequestMode ? 'prohibited' : 'sometimes|required|in:'.implode(',', VisualTranscription::REGIONS),
            'verification_field' => $singleRequestMode ? 'prohibited' : 'sometimes|required|in:'.implode(',', IndependentReading::FIELDS),
            'pages' => 'required|array|list|min:1|max:'.($singleRequestMode ? 1 : config('invoice_ai.max_pages')),
            'pages.*' => 'required|file|mimetypes:image/jpeg,image/png|max:'.intdiv($maxBytes, 1024),
        ]);
        if ($singleRequestMode) {
            $sessionToken = $request->session()->get('invoice_ai.final_test_token');
            if (! is_string($sessionToken) || ! hash_equals($sessionToken, $validated['final_test_token'])) {
                return response()->json(['message' => 'Reload the scanner to authorize its single-request final test.'], 419)
                    ->header('Cache-Control', 'no-store');
            }
        }
        $region = $validated['transcribe'] ?? null;
        if ($region !== null && count($validated['pages']) !== 1) {
            throw ValidationException::withMessages(['pages' => 'Visual transcription accepts one selected image region at a time.']);
        }
        $total = 0;
        foreach ($validated['pages'] as $index => $page) {
            $total += $page->getSize();
            $dimensions = @getimagesize($page->getPathname());
            if ($total > $maxBytes || ! $dimensions || $dimensions[0] * $dimensions[1] > 40000000) {
                throw ValidationException::withMessages([
                    'pages.'.$index => 'Invoice pages exceed the size or resolution limit, or could not be decoded.',
                ]);
            }
            if ($singleRequestMode) {
                $actualImageHash = hash_file('sha256', $page->getPathname());
                if (! is_string($actualImageHash) || ! hash_equals($validated['selected_image_hash'], $actualImageHash)) {
                    throw ValidationException::withMessages([
                        'selected_image_hash' => 'The selected image fingerprint does not match the image sent to the server.',
                    ]);
                }
            }
        }

        try {
            return response()->json($extractor->extract($validated['pages'], (int) $request->user()->id, $region,
                $validated['verification_field'] ?? 'other', $validated['document_hash'] ?? null,
                $validated['selected_image_hash'] ?? null))
                ->header('Cache-Control', 'no-store');
        } catch (AstraLimitException $error) {
            $attempted = (bool) ($error->details['external_request_submitted'] ?? false);
            return response()->json([
                'message' => $error->getMessage(),
                'limit' => $error->details,
                ...($singleRequestMode ? [
                    'single_request_final_test' => true,
                    'final_test_attempted' => $attempted,
                    'external_request_count' => $attempted ? 1 : 0,
                ] : []),
            ], $error->getStatusCode())
                ->header('Cache-Control', 'no-store');
        } catch (HttpException $error) {
            $attempted = $singleRequestMode && is_string($validated['document_hash'] ?? null)
                && $guard->wasAttempted((int) $request->user()->id, $validated['document_hash']);
            // A previous attempt consumes the permit, but a local conflict sends nothing.
            $conflict = $error->getStatusCode() === 409;
            if ($singleRequestMode && $conflict) {
                logger()->notice('Invoice request blocked before dispatch', [
                    'status' => 409, 'attempt_marker' => $attempted,
                    'fingerprint_prefix' => substr($validated['document_hash'], 0, 12),
                    'external_request_count' => 0,
                ]);
            }
            return response()->json([
                'message' => $error->getMessage(),
                ...($singleRequestMode ? [
                    'single_request_final_test' => true,
                    'final_test_attempted' => $attempted,
                    'external_request_count' => $attempted && ! $conflict ? 1 : 0,
                ] : []),
            ], $error->getStatusCode())
                ->header('Cache-Control', 'no-store');
        } catch (\Throwable $error) {
            $attempted = $singleRequestMode && $guard->wasAttempted((int) $request->user()->id, $validated['document_hash']);
            logger()->error('Invoice extraction interrupted', [
                'error_type' => get_class($error),
                'file' => basename($error->getFile()),
                'line' => $error->getLine(),
                'attempt_marker' => $attempted,
            ]);

            return response()->json([
                'message' => 'Invoice extraction stopped unexpectedly. Keep the original and check the private archive and spending ledger before any further action.',
                'final_test_attempted' => $attempted,
            ], 500)->header('Cache-Control', 'no-store');
        }
    }

    public function replay(Request $request, ReplayArchive $archives): JsonResponse
    {
        abort_unless(config('app.env') === 'local', 404, 'Offline invoice replay is unavailable.');
        $validated = $request->validate([
            'document_hash' => 'required|regex:/^[a-f0-9]{64}$/D',
        ]);
        $record = $archives->load((int) $request->user()->id, $validated['document_hash']);
        if ($record === null || ! is_string($record['raw_response_base64'] ?? null)) {
            return response()->json(['message' => 'No replayable private response exists for this invoice.'], 404)
                ->header('Cache-Control', 'no-store');
        }
        if (! in_array($record['model'] ?? null, [OpenAi::ASTRA_MODEL, OpenAi::LEGACY_ASTRA_MODEL], true)
            || ! in_array($record['prompt_version'] ?? null, ['astra-extraction-v5.1', 'astra-extraction-v5.2'], true)
            || ($record['schema_version'] ?? null) !== 'supplier-document-v3'
            || ! is_string($record['selected_image_sha256'] ?? null)
            || ! preg_match('/\A[a-f0-9]{64}\z/D', $record['selected_image_sha256'])) {
            return response()->json(['message' => 'The private response archive has unsupported model or schema metadata.'], 422)
                ->header('Cache-Control', 'no-store');
        }

        try {
            $raw = base64_decode($record['raw_response_base64'], true);
            if (! is_string($raw)) {
                throw new \UnexpectedValueException('The saved response encoding is invalid.');
            }
            $body = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
            if (! is_array($body)) {
                throw new \UnexpectedValueException('The saved provider response is not a JSON object.');
            }
            [$text] = (new OpenAi)->output($body);
            $invoice = InvoiceSchema::decode($text, 1, true);
        } catch (\JsonException|\UnexpectedValueException $error) {
            return response()->json(['message' => 'The private response could not be replayed as a valid invoice.'], 422)
                ->header('Cache-Control', 'no-store');
        }

        return response()->json([
            'invoice' => $invoice,
            'diagnostics' => [
                'provider' => 'openai',
                'model' => $record['model'],
                'prompt_version' => $record['prompt_version'],
                'schema_version' => $record['schema_version'],
                'pages' => 1,
                'requests' => 0,
                'external_request_count' => 0,
                'single_request_final_test' => (bool) config('invoice_ai.single_request_final_test'),
                'replayed_offline' => true,
                'selected_image_sha256' => $record['selected_image_sha256'],
                'replay_archive_id' => $record['archive_id'],
                'elapsed_ms' => $record['request_metadata']['elapsed_ms'] ?? null,
                'input_tokens' => $record['provider_usage']['input_tokens'] ?? null,
                'output_tokens' => $record['provider_usage']['output_tokens'] ?? null,
            ],
        ])->header('Cache-Control', 'no-store');
    }

    public function saveReview(Request $request, ReplayArchive $archives): JsonResponse
    {
        abort_unless(config('app.env') === 'local', 404, 'Offline invoice review archival is unavailable.');
        $validated = $request->validate([
            'document_hash' => 'required|regex:/^[a-f0-9]{64}$/D',
            'review' => 'required|array',
            'review.selected_image_sha256' => 'required|regex:/^[a-f0-9]{64}$/D',
            'review.reconciliation_status' => 'required|in:matched,mismatch,incomplete,unknown',
            'review.financial_values' => 'required|array',
            'review.financial_values.*' => 'nullable|string|max:80',
            'review.actionable_tasks' => 'required|integer|min:0|max:1000',
            'review.unresolved_items' => 'required|integer|min:0|max:1000',
            'review.blocking_checks' => 'required|integer|min:0|max:1000',
            'review.transfer_ready' => 'required|boolean',
            'review.extraction_method' => 'required|string|max:80',
        ]);
        $record = $archives->load((int) $request->user()->id, $validated['document_hash']);
        if ($record === null || ! hash_equals(
            (string) ($record['selected_image_sha256'] ?? ''),
            $validated['review']['selected_image_sha256'],
        )) {
            return response()->json(['message' => 'The private response archive does not match this invoice image.'], 404)
                ->header('Cache-Control', 'no-store');
        }

        try {
            $archives->saveReview((int) $request->user()->id, $validated['document_hash'], $validated['review']);
        } catch (\JsonException|\RuntimeException) {
            return response()->json(['message' => 'The private offline review snapshot could not be saved.'], 503)
                ->header('Cache-Control', 'no-store');
        }

        return response()->json(['saved' => true])->header('Cache-Control', 'no-store');
    }
}
