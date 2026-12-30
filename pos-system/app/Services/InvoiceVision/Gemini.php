<?php

namespace App\Services\InvoiceVision;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use UnexpectedValueException;

class Gemini implements Provider
{
    public function request(PendingRequest $http, string $model, string $key, string $prompt, array $schema, array $pages): Response
    {
        $images = array_map(fn ($page) => ['inlineData' => [
            'mimeType' => $page['mime'], 'data' => $page['data'],
        ]], $pages);

        return $http->withHeaders(['x-goog-api-key' => $key])
            ->post('https://generativelanguage.googleapis.com/v1beta/models/'.rawurlencode($model).':generateContent', [
                'systemInstruction' => ['parts' => [['text' => $prompt]]],
                'contents' => [['role' => 'user', 'parts' => $images]],
                'generationConfig' => [
                    'responseMimeType' => 'application/json',
                    'responseJsonSchema' => $schema,
                    'maxOutputTokens' => 20000,
                ],
            ]);
    }

    public function output(array $response): array
    {
        $candidate = $response['candidates'][0] ?? [];
        if (($candidate['finishReason'] ?? null) !== 'STOP') {
            throw new UnexpectedValueException('Incomplete vision response.');
        }
        $text = '';
        foreach ($candidate['content']['parts'] ?? [] as $part) {
            if (empty($part['thought']) && is_string($part['text'] ?? null)) {
                $text .= $part['text'];
            }
        }

        return [$text, [
            'input_tokens' => (int) ($response['usageMetadata']['promptTokenCount'] ?? 0),
            'output_tokens' => (int) ($response['usageMetadata']['candidatesTokenCount'] ?? 0)
                + (int) ($response['usageMetadata']['thoughtsTokenCount'] ?? 0),
        ]];
    }
}
