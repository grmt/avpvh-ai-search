<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

class SourceReferenceAjaxController {
    // One request may not fan out into unbounded lookups.
    private const MAX_BATCH_ITEMS = 50;
    private const MAX_URL_CHARS = 2048;
    private const MAX_KEY_CHARS = 200;
    private const MAX_TEXT_CHARS = 4000;

    private ManagedSourceReferenceResolver $resolver;
    private MarkdownContextReconstructor $markdownContextReconstructor;

    public function __construct(ManagedSourceReferenceResolver $resolver, ?MarkdownContextReconstructor $markdownContextReconstructor = null) {
        $this->resolver = $resolver;
        $this->markdownContextReconstructor = $markdownContextReconstructor ?? new MarkdownContextReconstructor();
    }

    public function ajaxResolveSourceReferences(): void {
        check_ajax_referer('geweb_ai_search_search', 'nonce');
        GuestRateLimiter::enforceRequestsForUser(get_current_user_id());

        if (!FrontendAiAccess::currentUserCanUseGeminiFrontend()) {
            wp_send_json_error(['message' => FrontendAiAccess::getFrontendDisabledMessage()], 403);
        }

        $rawUrls = isset($_POST['urls']) && is_array($_POST['urls']) ? wp_unslash($_POST['urls']) : [];
        $resolved = [];
        $urls = array_unique(array_filter(array_map(
            static fn($rawUrl): string => is_string($rawUrl) ? trim(substr($rawUrl, 0, self::MAX_URL_CHARS)) : '',
            $rawUrls
        )));

        foreach (array_slice($urls, 0, self::MAX_BATCH_ITEMS) as $url) {

            $reference = $this->resolver->resolve($url);
            if (empty($reference)) {
                continue;
            }

            $resolved[$url] = $reference;
        }

        wp_send_json_success([
            'references' => $resolved,
        ]);
    }

    public function ajaxReconstructSourceContexts(): void {
        check_ajax_referer('geweb_ai_search_search', 'nonce');
        GuestRateLimiter::enforceRequestsForUser(get_current_user_id());

        if (!FrontendAiAccess::currentUserCanUseGeminiFrontend()) {
            wp_send_json_error(['message' => FrontendAiAccess::getFrontendDisabledMessage()], 403);
        }

        $rawItems = isset($_POST['items']) && is_array($_POST['items']) ? wp_unslash($_POST['items']) : [];
        $items = [];

        foreach (array_slice($rawItems, 0, self::MAX_BATCH_ITEMS) as $rawItem) {
            if (!is_array($rawItem)) {
                continue;
            }

            $item = [
                'key' => isset($rawItem['key']) ? sanitize_text_field(substr((string) $rawItem['key'], 0, self::MAX_KEY_CHARS)) : '',
                'url' => isset($rawItem['url']) ? esc_url_raw(substr((string) $rawItem['url'], 0, self::MAX_URL_CHARS)) : '',
                'source_url' => isset($rawItem['sourceUrl']) ? esc_url_raw(substr((string) $rawItem['sourceUrl'], 0, self::MAX_URL_CHARS)) : '',
                'text' => isset($rawItem['text']) ? sanitize_textarea_field(mb_substr((string) $rawItem['text'], 0, self::MAX_TEXT_CHARS)) : '',
            ];
            // Identical items are reconstructed once.
            $items[hash('sha256', (string) wp_json_encode($item))] = $item;
        }

        wp_send_json_success([
            'contexts' => $this->markdownContextReconstructor->reconstructBatch(array_values($items)),
        ]);
    }
}
