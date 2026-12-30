<?php

namespace App\Services\InvoiceVision;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use UnexpectedValueException;

class Groq implements Provider
{
    public const DEFAULT_MODEL = 'qwen/qwen3.8-27b';

    // Keep a two-image request within reach of the documented free token limit.
    public const PAGES_PER_REQUEST = 2;

    public function request(PendingRequest $http, string $model, string $key, string $prompt, array $schema, array $pages,
        ?int $maxCompletionTokens = null): Response
    {
        $images = array_map(fn ($page) => [
            'type' => 'image_url',
            'image_url' => ['url' => 'data:'.$page['mime'].';base64,'.$page['data']],
        ], $pages);
        $pageCount = count($images);
        $pageNumbers = json_encode(range(1, $pageCount), JSON_THROW_ON_ERROR);
        $pageInstruction = "This request contains exactly {$pageCount} image(s). The only valid page numbers are {$pageNumbers}. "
            ."If you inspected every supplied image, set processed_pages to exactly {$pageNumbers}. Never add extra pages. "
            .'Include each schema key and use null for absent values. A printed discount or tax amount never establishes a percentage, even when it is zero. '
            .'Do not sum individual row discounts into a document field unless a separate total is printed. Report only source ambiguities in warnings.';

        return $http->withToken($key)->post('https://api.groq.com/openai/v1/chat/completions', [
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => $prompt."\n".$pageInstruction."\nReturn a JSON object matching this schema: ".json_encode($schema, JSON_THROW_ON_ERROR)],
                ['role' => 'user', 'content' => [
                    ['type' => 'text', 'text' => "Extract the {$pageCount} supplied invoice image(s) as JSON. Use only page numbers {$pageNumbers}."],
                    ...$images,
                ]],
            ],
            'response_format' => ['type' => 'json_object'],
            'reasoning_effort' => 'none',
            'temperature' => 0,
            'max_completion_tokens' => $maxCompletionTokens ?? (count($pages) > 1 ? 2300 : 3900),
        ]);
    }

    public function output(array $response): array
    {
        $choice = $response['choices'][0] ?? [];
        $content = $choice['message']['content'] ?? null;
        if (($choice['finish_reason'] ?? null) !== 'stop'
            || ! is_string($content) || trim($content) === ''
            || ! empty($choice['message']['refusal'])) {
            throw new UnexpectedValueException('Incomplete Groq Vision response.');
        }

        return [$content, [
            'input_tokens' => (int) ($response['usage']['prompt_tokens'] ?? 0),
            'output_tokens' => (int) ($response['usage']['completion_tokens'] ?? 0),
        ]];
    }
}
