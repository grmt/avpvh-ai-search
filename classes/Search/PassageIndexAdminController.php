<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/**
 * Admin AJAX for the passage search index: its status, and a rebuild that
 * runs in small steps so no request runs into a time limit.
 */
class PassageIndexAdminController {
    private const NONCE_ACTION = 'geweb_ai_search_admin_actions';

    /** @var callable():PassageIndex */
    private $indexFactory;

    /** @param (callable():PassageIndex)|null $indexFactory */
    public function __construct(?callable $indexFactory = null) {
        $this->indexFactory = $indexFactory ?? static fn(): PassageIndex => new PassageIndex();
    }

    public function registerHooks(): void {
        add_action('wp_ajax_geweb_passage_index_status', [$this, 'ajaxStatus']);
        add_action('wp_ajax_geweb_passage_index_rebuild_step', [$this, 'ajaxRebuildStep']);
        add_action('wp_ajax_geweb_passage_index_create_search_key', [$this, 'ajaxCreateSearchKey']);
    }

    public function ajaxStatus(): void {
        $this->authorize();
        if (!MeilisearchConnection::isConfigured()) {
            wp_send_json_success(['configured' => false, 'message' => __('Meilisearch is not configured on this site.', 'avpvh-ai-search')]);
        }
        try {
            $index = ($this->indexFactory)();
            $stats = $index->stats();
            $searchAccess = $stats !== null ? $index->searchAccess() : 'no_index';
        } catch (\Throwable $error) {
            wp_send_json_success(['configured' => true, 'message' => $error->getMessage()]);
        }
        wp_send_json_success([
            'configured' => true,
            'exists' => $stats !== null,
            'documents' => (int) ($stats['documents'] ?? 0),
            'indexing' => !empty($stats['indexing']),
            'search_access' => $searchAccess,
        ]);
    }

    public function ajaxRebuildStep(): void {
        $this->authorize();
        $phase = isset($_POST['phase']) ? sanitize_key(wp_unslash($_POST['phase'])) : 'start';
        $cursor = isset($_POST['cursor']) ? sanitize_text_field(wp_unslash($_POST['cursor'])) : '';
        if (!in_array($phase, ['start', 'posts', 'files'], true)) {
            wp_send_json_error(['message' => 'Unknown step.'], 400);
        }
        try {
            $step = ($this->indexFactory)()->rebuildStep($phase, $cursor);
        } catch (\Throwable $error) {
            wp_send_json_error(['message' => $error->getMessage()], 500);
        }
        wp_send_json_success($step);
    }

    public function ajaxCreateSearchKey(): void {
        $this->authorize();
        try {
            $index = ($this->indexFactory)();
            $index->createSearchKey();
            $searchAccess = $index->searchAccess();
        } catch (\Throwable $error) {
            wp_send_json_error(['message' => $error->getMessage()], 500);
        }
        wp_send_json_success(['search_access' => $searchAccess]);
    }

    private function authorize(): void {
        check_ajax_referer(self::NONCE_ACTION, 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Insufficient permissions.', 'avpvh-ai-search')], 403);
        }
    }
}
