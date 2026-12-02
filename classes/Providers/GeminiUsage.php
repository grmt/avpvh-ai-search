<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/** Shared token normalization and cost estimates for direct and broker calls. */
class GeminiUsage {
    private const PRICING = [
        'gemini-3.7-flash' => [
            'input' => 0.75,
            'output' => 3.75,
        ],
        'gemini-3.6-flash' => [
            'input' => 0.75,
            'output' => 3.75,
        ],
        'gemini-3.5-flash-lite' => [
            'input' => 0.30,
            'output' => 2.50,
        ],
        'gemini-2.5-flash' => [
            'input' => 0.30,
            'output' => 2.50,
        ],
        'gemini-2.5-pro' => [
            'input' => 1.25,
            'output' => 10.00,
        ],
    ];

    public static function extract(array $response): array {
        $raw = is_array($response['usageMetadata'] ?? null) ? $response['usageMetadata'] : [];
        $fields = ['input_tokens' => 'promptTokenCount', 'output_tokens' => 'candidatesTokenCount', 'thought_tokens' => 'thoughtsTokenCount', 'total_tokens' => 'totalTokenCount', 'cached_tokens' => 'cachedContentTokenCount', 'tool_tokens' => 'toolUsePromptTokenCount'];
        $usage = [];
        foreach ($fields as $field => $source) {
            if (is_numeric($raw[$source] ?? null) && (int) $raw[$source] > 0) {
                $usage[$field] = (int) $raw[$source];
            }
        }
        return $usage;
    }
    public static function cost(array $usage, string $model): ?float {
        $pricing = self::PRICING[$model] ?? null;
        if ($usage === [] || $pricing === null) {
            return null;
        }
        $input = max(0, (int) ($usage['input_tokens'] ?? 0));
        $output = max(0, (int) ($usage['output_tokens'] ?? 0)) + max(0, (int) ($usage['thought_tokens'] ?? 0));
        return ($input * $pricing['input'] + $output * $pricing['output']) / 1000000;
    }
    public static function meta(array $response, string $model): array {
        $usage = self::extract($response);
        return ['model' => $model, 'usage' => $usage, 'estimated_cost_usd' => self::cost($usage, $model)];
    }
}
