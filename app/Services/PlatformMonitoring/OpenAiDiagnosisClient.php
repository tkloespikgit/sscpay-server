<?php

namespace App\Services\PlatformMonitoring;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;

final class OpenAiDiagnosisClient
{
    public const TIMEOUT_SECONDS = 15;

    private const URL = 'https://api.openai.com/v1/responses';

    /** @return array{confidence: string, summary: string, next_step: string, evidence_ids: list<string>}|null */
    public function diagnose(#[\SensitiveParameter] string $key, string $model, array $input): ?array
    {
        $ids = array_column($input['evidence'], 'id');
        $fields = [
            'confidence' => ['type' => 'string', 'enum' => ['possible', 'insufficient']],
            'summary' => ['type' => 'string'],
            'next_step' => ['type' => 'string'],
            'evidence_ids' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => $ids]],
        ];
        $payload = [
            'model' => $model,
            'store' => false,
            'max_output_tokens' => 1600,
            'instructions' => 'Triage a SSCPay monitoring alert. Use only the supplied structured evidence. '
                .'Explain the possible cause and one read-only investigation step in the requested language. '
                .'Cite evidence IDs. Never claim certainty, invent orders or claim to have inspected a host. '
                .'Stale readings may suggest collection gaps but cannot establish the current business impact. '
                .'Use insufficient if the evidence cannot support a cause. Do not suggest changes to funds or executing commands.',
            'input' => json_encode($input, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'text' => [
                'format' => [
                    'type' => 'json_schema',
                    'name' => 'sscpay_alert_diagnosis',
                    'strict' => true,
                    'schema' => [
                        'type' => 'object',
                        'properties' => $fields,
                        'required' => array_keys($fields),
                        'additionalProperties' => false,
                    ],
                ],
            ],
        ];

        if ($model === 'gpt-6.1-terra') {
            $payload['reasoning'] = ['effort' => 'low'];
        }

        try {
            $response = Http::acceptJson()->withToken($key)->connectTimeout(3)->timeout(self::TIMEOUT_SECONDS)
                ->withoutRedirecting()->post(self::URL, $payload);
        } catch (ConnectionException) {
            return null;
        }

        if (! $response->successful() || $response->json('status') !== 'completed') {
            return null;
        }

        $content = collect($response->json('output'))->where('type', 'message')->where('role', 'assistant')
            ->flatMap(fn (array $message): array => is_array($message['content'] ?? null) ? $message['content'] : []);
        $text = $content->firstWhere('type', 'output_text')['text'] ?? null;
        if ($content->contains('type', 'refusal') || ! is_string($text)) {
            return null;
        }

        $result = json_decode($text, true, 16);
        if (! is_array($result)) {
            return null;
        }

        $validator = Validator::make($result, [
            'confidence' => ['required', 'in:possible,insufficient'],
            'summary' => ['required', 'string', 'max:600'],
            'next_step' => ['required', 'string', 'max:600'],
            'evidence_ids' => ['required', 'array', 'list', 'max:8'],
            'evidence_ids.*' => ['required', 'string', 'in:'.implode(',', $ids), 'distinct'],
        ]);

        return $validator->passes() ? $validator->validated() : null;
    }
}
