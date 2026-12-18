<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/**
 * Defines supported Gemini File Search Store embedding models and manages
 * workspace-scoped selection and active-store display helpers.
 */
class GeminiStoreEmbeddingModel {
    public const OPTION_NAME = 'geweb_aisearch_store_embedding_model';
    public const MODEL_MULTIMODAL = 'models/gemini-embedding-2';
    public const MODEL_TEXT = 'models/gemini-embedding-001';

    /**
     * Supported embedding models offered when creating a Gemini File Search Store.
     *
     * @return array<string,string>
     */
    public static function getSupportedOptions(): array {
        return [
            self::MODEL_MULTIMODAL => 'Gemini Embedding 2 (Multimodal — text, PDFs, images — recommended)',
            self::MODEL_TEXT => 'Gemini Embedding 001 (Text-only — Google default)',
        ];
    }

    /**
     * Normalize a submitted or stored embedding model identifier to `models/...`,
     * or empty string when unrecognized or blank.
     */
    public static function normalize(string $model): string {
        $trimmed = trim($model);
        if ($trimmed === self::MODEL_MULTIMODAL || $trimmed === 'gemini-embedding-2') {
            return self::MODEL_MULTIMODAL;
        }
        if ($trimmed === self::MODEL_TEXT || $trimmed === 'gemini-embedding-001') {
            return self::MODEL_TEXT;
        }

        return '';
    }

    /**
     * Return the workspace-configured embedding model for new File Search Stores.
     */
    public static function getConfigured(): string {
        $stored = (string) UserScope::getWorkspaceConfigOption(self::OPTION_NAME, '');
        $normalized = self::normalize($stored);
        return $normalized !== '' ? $normalized : self::MODEL_MULTIMODAL;
    }

    /**
     * Validate and save the workspace-configured embedding model for new stores.
     */
    public static function saveConfigured(string $model): string {
        $normalized = self::normalize($model);
        if ($normalized === '') {
            $normalized = self::MODEL_MULTIMODAL;
        }

        UserScope::updateWorkspaceConfigOption(self::OPTION_NAME, $normalized, false);
        return $normalized;
    }

    /**
     * Format a `models/...` embedding model resource name for compact UI display.
     */
    public static function formatShortLabel(string $model): string {
        $trimmed = trim($model);
        if ($trimmed === '') {
            return '—';
        }

        return strpos($trimmed, 'models/') === 0 ? substr($trimmed, 7) : $trimmed;
    }

    /**
     * Read the active store's embedding model from the cached store overview
     * without triggering a remote API call.
     */
    public static function findActiveStoreEmbeddingModel(AIProviderInterface $provider): string {
        $activeStore = trim($provider->getStoreData());
        if ($activeStore === '' || !$provider instanceof Gemini || !$provider->hasStoreOverviewCache()) {
            return '';
        }

        foreach ($provider->getStoreOverview(false) as $store) {
            if (is_array($store) && (($store['name'] ?? '') === $activeStore)) {
                return self::normalize((string) ($store['embedding_model'] ?? ''));
            }
        }

        return '';
    }

    /**
     * Render the Store Embedding Model settings row for the General settings table.
     */
    public static function renderSettingsRow(string $selectedModel, string $activeStoreEmbeddingModel = ''): void {
        echo '<tr>';
        echo '<th><label for="geweb_ai_search_store_embedding_model">Store Embedding Model:</label></th>';
        echo '<td>';
        echo '<select name="geweb_ai_search_store_embedding_model" id="geweb_ai_search_store_embedding_model" class="regular-text" style="max-width:460px;">';
        foreach (self::getSupportedOptions() as $value => $label) {
            echo '<option value="' . esc_attr($value) . '"' . ($selectedModel === $value ? ' selected="selected"' : '') . '>' . esc_html($label) . '</option>';
        }
        echo '</select>';
        if ($activeStoreEmbeddingModel !== '') {
            echo '<p class="description">Active store embedding model: <code>'
                . esc_html(self::formatShortLabel($activeStoreEmbeddingModel))
                . '</code>.</p>';
        }
        echo '<p class="description">Used when creating a new Gemini File Search Store. Google locks a store&#039;s embedding model at creation time, so changing this setting takes effect only after creating a new store and regenerating the library.</p>';
        echo '</td>';
        echo '</tr>';
    }
}
