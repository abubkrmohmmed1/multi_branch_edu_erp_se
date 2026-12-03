<?php

namespace App\Services\Ai;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Multi-provider LLM router with automatic failover and per-provider cooldowns.
 * Priority default: gemini -> gemma -> groq -> openrouter.
 */
class MultiProviderRouter
{
    public const PRIMARY_COOLDOWN_KEY = 'ai_primary_cooldown_until';

    public function dispatchText(
        string $systemPrompt,
        string $userPrompt,
        int $maxOutputTokens = 2048,
        int $timeout = 25,
        ?array $priorityOverride = null
    ): array {
        $providers = $this->resolvePriority($priorityOverride);
        $lastError = null;

        foreach ($providers as $provider) {
            if ($this->isProviderInCooldown($provider)) {
                continue;
            }

            if (!$this->hasCredentials($provider)) {
                continue;
            }

            try {
                return match ($provider) {
                    'gemini' => $this->callGemini($systemPrompt, [['text' => $userPrompt]], $maxOutputTokens, $timeout),
                    'gemma' => $this->callGemma($systemPrompt, $userPrompt, $maxOutputTokens, $timeout),
                    'groq' => $this->callOpenAiCompatible(
                        provider: 'groq',
                        baseUrl: (string) config('services.ai.groq.base_url', 'https://api.groq.com/openai/v1'),
                        apiKey: (string) config('services.ai.groq.api_key'),
                        model: (string) config('services.ai.groq.model', 'qwen/qwen3.8-27b'),
                        systemPrompt: $systemPrompt,
                        userPrompt: $userPrompt,
                        maxOutputTokens: $maxOutputTokens,
                        timeout: $timeout
                    ),
                    'openrouter' => $this->callOpenAiCompatible(
                        provider: 'openrouter',
                        baseUrl: (string) config('services.ai.openrouter.base_url', 'https://openrouter.ai/api/v1'),
                        apiKey: (string) config('services.ai.openrouter.api_key'),
                        model: (string) config('services.ai.openrouter.model', 'openrouter/free'),
                        systemPrompt: $systemPrompt,
                        userPrompt: $userPrompt,
                        maxOutputTokens: $maxOutputTokens,
                        timeout: $timeout
                    ),
                    default => throw new RuntimeException("Unknown AI provider: {$provider}"),
                };
            } catch (\Throwable $e) {
                $lastError = $e;
                Log::warning('AI provider failed, attempting next in priority', [
                    'provider' => $provider,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($lastError !== null) {
            throw $lastError;
        }

        throw new RuntimeException('لا يوجد مزود ذكاء اصطناعي متاح حالياً.');
    }

    public function callGemini(string $systemPrompt, array $parts, int $maxOutputTokens, int $timeout): array
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(120);
        }

        $apiKey = (string) config('services.gemini.api_key');
        if ($apiKey === '') {
            throw new RuntimeException('مفتاح GEMINI_API_KEY غير مهيأ على الخادم.');
        }

        $primaryModel = (string) config('services.gemini.model', 'gemini-flash-lite-latest');
        $baseUrl = rtrim((string) config('services.gemini.base_url', 'https://generativelanguage.googleapis.com/v1beta'), '/');

        $bodyPayload = [
            'system_instruction' => [
                'parts' => [['text' => $systemPrompt]],
            ],
            'contents' => [['parts' => $parts]],
            'generationConfig' => [
                'temperature' => 0.25,
                'maxOutputTokens' => $maxOutputTokens,
                'responseMimeType' => 'application/json',
            ],
        ];

        $fallbackModel = 'gemini-flash-lite-latest';
        $cooldownUntil = Cache::get(self::PRIMARY_COOLDOWN_KEY);
        $primaryInCooldown = $cooldownUntil !== null && now()->timestamp < (int) $cooldownUntil;

        $modelsToTry = ($primaryModel === $fallbackModel || $primaryInCooldown)
            ? [$fallbackModel]
            : [$primaryModel, $fallbackModel];

        $response = null;
        $usedModel = $modelsToTry[0];
        $lastException = null;

        foreach ($modelsToTry as $idx => $model) {
            $usedModel = $model;
            $attemptTimeout = ($idx === 0 && count($modelsToTry) > 1) ? min($timeout, 15) : $timeout;
            // Security: Pass API key strictly via header (x-goog-api-key), NEVER in URL query string.
            $endpoint = "{$baseUrl}/models/{$model}:generateContent";

            try {
                $response = Http::connectTimeout(8)
                    ->timeout($attemptTimeout)
                    ->withOptions(['verify' => $this->resolveCaBundle()])
                    ->withHeaders([
                        'x-goog-api-key' => $apiKey,
                        'Content-Type' => 'application/json',
                    ])
                    ->post($endpoint, $bodyPayload);
                $lastException = null;
            } catch (\Throwable $e) {
                $lastException = $e;
                Log::warning('Gemini request transport failure', ['model' => $model, 'error' => $e->getMessage()]);
                if ($idx === 0 && count($modelsToTry) > 1) {
                    Cache::put(self::PRIMARY_COOLDOWN_KEY, now()->addMinutes(5)->timestamp, 300);
                    continue;
                }
                $this->putProviderCooldown('gemini');
                break;
            }

            if ($response->successful()) {
                break;
            }

            if ($idx === 0 && count($modelsToTry) > 1 && in_array($response->status(), [404, 503], true)) {
                Log::warning('Gemini primary model unavailable, trying fallback', [
                    'model' => $model,
                    'status' => $response->status(),
                ]);
                Cache::put(self::PRIMARY_COOLDOWN_KEY, now()->addMinutes(5)->timestamp, 300);
                continue;
            }

            if (in_array($response->status(), [429, 503], true)) {
                $this->putProviderCooldown('gemini');
            }

            break;
        }

        if ($lastException !== null || $response === null) {
            throw new RuntimeException('تعذر الاتصال بخدمة الذكاء الاصطناعي أو انتهت المهلة أثناء المعالجة.');
        }

        if ($response->status() === 429 || $response->serverError()) {
            throw new RuntimeException('مزود الذكاء الاصطناعي مشغول أو تجاوز الحد المؤقت (' . $response->status() . ').');
        }

        if (!$response->successful()) {
            throw new RuntimeException('رفض مزود الذكاء الاصطناعي الطلب (HTTP ' . $response->status() . ').');
        }

        $body = $response->json();
        $rawText = (string) data_get($body, 'candidates.0.content.parts.0.text', '');

        return [
            'payload' => $this->extractJson($rawText),
            'model' => $usedModel,
            'prompt_tokens' => (int) data_get($body, 'usageMetadata.promptTokenCount', 0),
            'output_tokens' => (int) data_get($body, 'usageMetadata.candidatesTokenCount', 0),
        ];
    }

    private function callGemma(string $systemPrompt, string $userPrompt, int $maxOutputTokens, int $timeout): array
    {
        $apiKey = (string) config('services.gemini.api_key');
        $model = (string) config('services.ai.gemma_model', 'gemma-3-27b-it');
        $baseUrl = rtrim((string) config('services.gemini.base_url', 'https://generativelanguage.googleapis.com/v1beta'), '/');
        $endpoint = "{$baseUrl}/models/{$model}:generateContent";

        $combinedPrompt = "{$systemPrompt}\n\n{$userPrompt}";
        $bodyPayload = [
            'contents' => [['parts' => [['text' => $combinedPrompt]]]],
            'generationConfig' => [
                'temperature' => 0.25,
                'maxOutputTokens' => $maxOutputTokens,
            ],
        ];

        try {
            $response = Http::connectTimeout(8)
                ->timeout($timeout)
                ->withOptions(['verify' => $this->resolveCaBundle()])
                ->withHeaders([
                    'x-goog-api-key' => $apiKey,
                    'Content-Type' => 'application/json',
                ])
                ->post($endpoint, $bodyPayload);
        } catch (\Throwable $e) {
            $this->putProviderCooldown('gemma');
            throw new RuntimeException('تعذر الاتصال بنموذج Gemma: ' . $e->getMessage());
        }

        if (in_array($response->status(), [429, 503], true)) {
            $this->putProviderCooldown('gemma');
        }

        if (!$response->successful()) {
            throw new RuntimeException('رفض مزود Gemma الطلب (HTTP ' . $response->status() . ').');
        }

        $body = $response->json();
        $rawText = (string) data_get($body, 'candidates.0.content.parts.0.text', '');

        return [
            'payload' => $this->extractJson($rawText),
            'model' => $model,
            'prompt_tokens' => (int) data_get($body, 'usageMetadata.promptTokenCount', 0),
            'output_tokens' => (int) data_get($body, 'usageMetadata.candidatesTokenCount', 0),
        ];
    }

    private function callOpenAiCompatible(
        string $provider,
        string $baseUrl,
        string $apiKey,
        string $model,
        string $systemPrompt,
        string $userPrompt,
        int $maxOutputTokens,
        int $timeout
    ): array {
        $endpoint = rtrim($baseUrl, '/') . '/chat/completions';

        try {
            $response = Http::connectTimeout(8)
                ->timeout($timeout)
                ->withOptions(['verify' => $this->resolveCaBundle()])
                ->withToken($apiKey)
                ->withHeaders(['Content-Type' => 'application/json'])
                ->post($endpoint, [
                    'model' => $model,
                    'messages' => [
                        ['role' => 'system', 'content' => $systemPrompt],
                        ['role' => 'user', 'content' => $userPrompt],
                    ],
                    'temperature' => 0.25,
                    'max_tokens' => $maxOutputTokens,
                ]);
        } catch (\Throwable $e) {
            $this->putProviderCooldown($provider);
            throw new RuntimeException("تعذر الاتصال بمزود {$provider}: " . $e->getMessage());
        }

        if (in_array($response->status(), [429, 503], true)) {
            $this->putProviderCooldown($provider);
        }

        if (!$response->successful()) {
            throw new RuntimeException("رفض مزود {$provider} الطلب (HTTP {$response->status()}).");
        }

        $body = $response->json();
        $rawText = (string) data_get($body, 'choices.0.message.content', '');

        return [
            'payload' => $this->extractJson($rawText),
            'model' => $model,
            'prompt_tokens' => (int) data_get($body, 'usage.prompt_tokens', 0),
            'output_tokens' => (int) data_get($body, 'usage.completion_tokens', 0),
        ];
    }

    public function extractJson(string $raw): array
    {
        $clean = trim($raw);
        // Strip UTF-8 BOM if present
        $clean = preg_replace('/^\xEF\xBB\xBF/', '', $clean) ?? $clean;
        // Strip reasoning/thinking blocks emitted by models like Qwen3 / DeepSeek
        $clean = preg_replace('/<think>[\s\S]*?<\/think>/i', '', $clean) ?? $clean;
        $clean = trim($clean);

        // If a markdown fenced block exists anywhere in the output, prefer its contents
        if (preg_match('/```(?:json)?\s*([\s\S]*?)\s*```/i', $clean, $matches)) {
            $clean = trim($matches[1]);
        } else {
            $clean = preg_replace('/^```(?:json)?\s*/i', '', $clean) ?? $clean;
            $clean = preg_replace('/\s*```$/', '', $clean) ?? $clean;
            $clean = trim($clean);
        }

        $decoded = $this->decodeJsonLenient($clean);
        if ($decoded !== null) {
            return $decoded;
        }

        // Fallback: extract outermost JSON object or array if model wrapped JSON in prose
        $firstBrace = strpos($clean, '{');
        $firstBracket = strpos($clean, '[');

        if ($firstBracket !== false && ($firstBrace === false || $firstBracket < $firstBrace)) {
            $lastBracket = strrpos($clean, ']');
            if ($lastBracket !== false && $lastBracket > $firstBracket) {
                $slice = substr($clean, $firstBracket, $lastBracket - $firstBracket + 1);
                $decoded = $this->decodeJsonLenient($slice);
                if ($decoded !== null) {
                    return $decoded;
                }
            }
        }

        if ($firstBrace !== false) {
            $lastBrace = strrpos($clean, '}');
            if ($lastBrace !== false && $lastBrace > $firstBrace) {
                $slice = substr($clean, $firstBrace, $lastBrace - $firstBrace + 1);
                $decoded = $this->decodeJsonLenient($slice);
                if ($decoded !== null) {
                    return $decoded;
                }
            }
        }

        throw new RuntimeException('تعذر تحليل استجابة الذكاء الاصطناعي بصيغة JSON.');
    }

    private function decodeJsonLenient(string $json): ?array
    {
        $decoded = json_decode($json, true);
        if (is_array($decoded)) {
            return array_is_list($decoded) ? ['_list' => $decoded] : $decoded;
        }

        // Retry after removing trailing commas before } or ]
        $noTrailingCommas = preg_replace('/,\s*([}\]])/', '$1', $json);
        if (is_string($noTrailingCommas) && $noTrailingCommas !== $json) {
            $decoded = json_decode($noTrailingCommas, true);
            if (is_array($decoded)) {
                return array_is_list($decoded) ? ['_list' => $decoded] : $decoded;
            }
        }

        return null;
    }

    public function resolveCaBundle(): bool|string
    {
        $configured = config('services.gemini.ca_bundle');
        if (is_string($configured) && $configured !== '' && file_exists($configured)) {
            return $configured;
        }

        $candidates = array_filter([
            'C:\\Program Files\\Git\\mingw64\\etc\\ssl\\certs\\ca-bundle.crt',
            ini_get('curl.cainfo') ?: null,
            'C:\\xampp\\apache\\bin\\curl-ca-bundle.crt',
            'C:\\xampp\\php\\extras\\ssl\\cacert.pem',
        ]);

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && $candidate !== '' && file_exists($candidate)) {
                return $candidate;
            }
        }

        return true;
    }

    private function resolvePriority(?array $override): array
    {
        if ($override !== null && count($override) > 0) {
            return array_values(array_filter(array_map('trim', $override)));
        }

        $raw = (string) config('services.ai.priority', 'gemini,gemma,groq,openrouter');
        return array_values(array_filter(array_map('trim', explode(',', $raw))));
    }

    private function hasCredentials(string $provider): bool
    {
        return match ($provider) {
            'gemini', 'gemma' => (string) config('services.gemini.api_key') !== '',
            'groq' => (string) config('services.ai.groq.api_key') !== '',
            'openrouter' => (string) config('services.ai.openrouter.api_key') !== '',
            default => false,
        };
    }

    private function isProviderInCooldown(string $provider): bool
    {
        $until = Cache::get("ai_provider_cooldown_{$provider}");
        return $until !== null && now()->timestamp < (int) $until;
    }

    private function putProviderCooldown(string $provider): void
    {
        Cache::put("ai_provider_cooldown_{$provider}", now()->addMinutes(5)->timestamp, 300);
    }
}
