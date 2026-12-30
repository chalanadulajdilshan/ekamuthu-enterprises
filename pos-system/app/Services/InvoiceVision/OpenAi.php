<?php

namespace App\Services\InvoiceVision;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use UnexpectedValueException;

class OpenAi implements Provider
{
    public const ASTRA_MODEL = 'gpt-6.3-astra';
    public const LEGACY_ASTRA_MODEL = 'gpt-6.2-astra';

    public static function usesAstra(string $model): bool
    {
        return in_array($model, [self::ASTRA_MODEL, self::LEGACY_ASTRA_MODEL], true)
            || str_starts_with($model, self::ASTRA_MODEL.'-')
            || str_starts_with($model, self::LEGACY_ASTRA_MODEL.'-');
    }

    public static function validateDetail(string $model, array $pages): void
    {
        $detail = config('invoice_ai.openai_image_detail');
        if ($detail === 'original') {
            if ($model !== self::ASTRA_MODEL || ! config('invoice_ai.original_detail_confirmed')) {
                throw new HttpException(503, 'Confirm original detail support for the exact Astra model before enabling it.');
            }
            foreach ($pages as $page) {
                $size = @getimagesizefromstring(base64_decode($page['data'], true));
                if (! $size || max($size[0], $size[1]) > 65535 || ceil($size[0] / 32) * ceil($size[1] / 32) > 30000) {
                    throw new HttpException(422, 'Image exceeds the pilot original detail limit. Use high detail.');
                }
            }
        }
    }

    public function request(PendingRequest $http, string $model, string $key, string $prompt, array $schema, array $pages,
        ?int $maxCompletionTokens = null): Response
    {
        $astra = self::usesAstra($model);
        $effort = config('invoice_ai.openai_reasoning_effort');
        $detail = config('invoice_ai.openai_image_detail');
        if (! in_array($detail, ['low', 'high', 'auto', 'original'], true)
            || ($astra && ! in_array($effort, ['low', 'medium', 'high', 'xhigh', 'max'], true))) {
            throw new HttpException(503, 'OpenAI invoice image detail or reasoning effort is invalid.');
        }
        $images = array_map(fn ($page) => [
            'type' => 'input_image', 'detail' => $detail,
            'image_url' => 'data:'.$page['mime'].';base64,'.$page['data'],
        ], $pages);

        return $http->withToken($key)->post('https://api.openai.com/v1/responses', [
            'model' => $model,
            'store' => false,
            ...($astra ? ['service_tier' => 'default'] : []),
            'instructions' => $prompt,
            'input' => [['role' => 'user', 'content' => $images]],
            'max_output_tokens' => $maxCompletionTokens ?? ($astra ? config('invoice_ai.max_output_tokens') : 20000),
            ...($astra ? ['reasoning' => ['effort' => $maxCompletionTokens === null ? $effort : 'low']] : []),
            'text' => ['format' => ['type' => 'json_schema', 'name' => 'invoice', 'strict' => true, 'schema' => $schema]],
        ]);
    }

    public function output(array $response): array
    {
        if (($response['status'] ?? null) === 'incomplete' && ($response['incomplete_details']['reason'] ?? null) === 'max_output_tokens') {
            throw new HttpException(502, 'OpenAI invoice output reached its token limit. Review fewer pages or use local extraction.');
        }
        if (($response['status'] ?? null) === 'completed') {
            $texts = [];
            foreach ($response['output'] ?? [] as $item) {
                if (isset($item['status']) && $item['status'] !== 'completed') {
                    throw new UnexpectedValueException('Incomplete output item.');
                }
                foreach ($item['content'] ?? [] as $part) {
                    if (($part['type'] ?? null) === 'refusal') {
                        throw new HttpException(502, 'OpenAI declined to extract this document.');
                    }
                    if (($part['type'] ?? null) === 'output_text' && is_string($part['text'] ?? null)) {
                        $texts[] = $part['text'];
                    }
                }
            }
            if (count($texts) === 1 && trim($texts[0]) !== '') {
                return [$texts[0], [
                    'input_tokens' => (int) ($response['usage']['input_tokens'] ?? 0),
                    'output_tokens' => (int) ($response['usage']['output_tokens'] ?? 0),
                ]];
            }
        }

        throw new UnexpectedValueException('Incomplete vision response.');
    }
}
