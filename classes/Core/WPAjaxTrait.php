<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

trait WPAjaxTrait {
    private const MAX_TEMPORARY_PROMPT_CHARS = 8000;
    public function ajaxSearch(): void {
        check_ajax_referer('geweb_ai_search_search', 'nonce');
        GuestRateLimiter::enforceRequestsForUser(get_current_user_id());

        $query = sanitize_text_field(wp_unslash($_POST['query'] ?? ''));
        $query_len = strlen($query);

        if ($query_len > 50 || $query_len < 3) {
            wp_send_json_error();
        }

        $results = [];
        $wpQuery = new \WP_Query([
            'post_type' => get_option('geweb_aisearch_post_types', ['post']),
            'post_status' => 'publish',
            'has_password' => false,
            'posts_per_page' => 10,
            's' => $query
        ]);
        if ($wpQuery->have_posts()) {
            while ($wpQuery->have_posts()) {
                $wpQuery->the_post();
                if (!SourcePostAccess::currentUserCanRead(get_the_ID())) {
                    continue;
                }
                $results[] = [
                    'url' => get_permalink(get_the_ID()),
                    'title' => get_the_title()
                ];
            }
        }
        wp_reset_postdata();
        wp_send_json_success($results);
    }

    public function ajaxGetNonce(): void {
        wp_send_json_success([
            'nonce' => wp_create_nonce('geweb_ai_search_search')
        ]);
    }

    public function ajaxAiChat(): void {
        check_ajax_referer('geweb_ai_search_search', 'nonce');

        if (!FrontendAiAccess::currentUserCanUseGeminiFrontend()) {
            wp_send_json_error(['message' => FrontendAiAccess::getFrontendDisabledMessage()], 403);
        }
        if (!FrontendAiAccess::currentUserCanAskAi()) {
            wp_send_json_error(['message' => FrontendAiAccess::getMissingKeyMessage(), 'code' => 'missing_key'], 403);
        }
        GuestRateLimiter::enforceForUser(get_current_user_id());
        // phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $rawMessages = isset($_POST['messages']) && is_array($_POST['messages']) ? wp_unslash($_POST['messages']) : [];
        // phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $conversationId = isset($_POST['conversation_id']) ? FrontendAiContext::sanitizeConversationId(wp_unslash($_POST['conversation_id'])) : '';
        $requestedModel = isset($_POST['model']) ? sanitize_text_field(wp_unslash($_POST['model'])) : '';
        $temporaryPrompt = isset($_POST['temporary_prompt']) ? PromptSupport::normalizePromptInput($_POST['temporary_prompt']) : '';
        $this->assertValidTemporaryPrompt($temporaryPrompt);

        if (empty($rawMessages)) {
            wp_send_json_error(['message' => 'No messages provided']);
        }

        $messages = $this->normalizeAjaxChatMessages($rawMessages);

        try {
            $provider = ProviderFactory::makeForCurrentUser();
            $selectedModel = $this->resolveRequestedModel($provider, $requestedModel);
            $latestUserMessage = $this->conversationManager->extractLatestUserMessage($messages);
            $fullMessages = $this->conversationManager->buildFullConversationMessages($conversationId, $messages, $latestUserMessage);
            $initialConversation = $this->conversationManager->saveFrontendConversation(
                $conversationId,
                $fullMessages,
                '',
                false,
                ''
            );
            $resolvedConversationId = (string) ($initialConversation['id'] ?? $conversationId);
            $jobId = 'chatjob-' . wp_generate_password(12, false, false);
            if (!GuestRateLimiter::acquireChatSlot(get_current_user_id())) {
                wp_send_json_error(['message' => __('Another AI answer is still running. Please wait for it to finish.', 'avpvh-ai-search')], 429);
            }
            $slotHeld = true;

            $this->aiChatJobStore->write([
                'id' => $jobId,
                'owner_scope' => UserScope::getCurrentUserScopeKey(),
                'status' => 'queued',
                'conversation_id' => $resolvedConversationId,
                'messages' => $fullMessages,
                'requested_model' => $selectedModel,
                'temporary_prompt' => $temporaryPrompt,
                'excluded_sources' => $this->extractExcludedSourcesFromRequest(),
                'own_key' => (new KeyResolver())->resolve(get_current_user_id()) !== null,
                'created_at' => time(),
                'updated_at' => time(),
                'result' => null,
                'error_message' => '',
                'progress' => [
                    'stage' => 'queued',
                    'label' => __('Queued', 'avpvh-ai-search'),
                    'thoughts' => [
                        __('Queued the request and waiting for the background worker to start.', 'avpvh-ai-search'),
                    ],
                    'supports_thoughts' => strpos(strtolower($selectedModel), 'gemini-3') === 0,
                    'updated_at' => time(),
                ],
            ]);

            $this->sendAsyncJsonAndContinue([
                'success' => true,
                'data' => [
                    'queued' => true,
                    'job_id' => $jobId,
                    'conversation_id' => $resolvedConversationId,
                ],
            ]);

            $this->aiChatJobProcessor->process($jobId);
            GuestRateLimiter::releaseChatSlot(get_current_user_id());
            exit;
        } catch (\Exception $e) {
            if (!empty($slotHeld)) {
                GuestRateLimiter::releaseChatSlot(get_current_user_id());
            }
            error_log('geweb-ai-search: AI chat failed to start: ' . $e->getMessage());
            // Upstream details stay in the log for anyone but administrators.
            wp_send_json_error(['message' => current_user_can('manage_options')
                ? $e->getMessage()
                : __('Could not start the AI search. Please try again.', 'avpvh-ai-search')]);
        }
    }

    private function assertValidTemporaryPrompt(string $temporaryPrompt): void {
        if ($temporaryPrompt === '') {
            return;
        }
        // Only signed-in users may replace the system instruction, within a fixed size.
        if (!is_user_logged_in() || mb_strlen($temporaryPrompt) > self::MAX_TEMPORARY_PROMPT_CHARS) {
            wp_send_json_error(['message' => __('A temporary prompt is not allowed here or is too long.', 'avpvh-ai-search')], 400);
        }
        if (PromptSupport::containsDisallowedUrl($temporaryPrompt)) {
            wp_send_json_error(['message' => 'Temporary prompt cannot contain URLs. Remove links and try again.'], 400);
        }
    }

    public function ajaxGetAiChatJob(): void {
        check_ajax_referer('geweb_ai_search_search', 'nonce');

        if (!FrontendAiAccess::currentUserCanUseGeminiFrontend()) {
            wp_send_json_error(['message' => FrontendAiAccess::getFrontendDisabledMessage()], 403);
        }

        $jobId = isset($_POST['job_id']) ? sanitize_text_field(wp_unslash($_POST['job_id'])) : '';
        if ($jobId === '') {
            wp_send_json_error(['message' => __('Missing AI chat job id.', 'avpvh-ai-search')], 400);
        }

        $job = $this->aiChatJobStore->read($jobId);
        // Only the user (or guest cookie) that started the job may read it.
        if ($job !== null && !hash_equals((string) ($job['owner_scope'] ?? ''), UserScope::getCurrentUserScopeKey())) {
            $job = null;
        }
        if ($job === null) {
            wp_send_json_error(['message' => __('AI chat job was not found or has expired.', 'avpvh-ai-search')], 404);
        }

        $status = sanitize_key((string) ($job['status'] ?? 'queued'));
        $payload = [
            'job_id' => (string) ($job['id'] ?? $jobId),
            'status' => $status !== '' ? $status : 'queued',
            'conversation_id' => (string) ($job['conversation_id'] ?? ''),
            'created_at' => (int) ($job['created_at'] ?? 0),
            'updated_at' => (int) ($job['updated_at'] ?? 0),
            'progress' => isset($job['progress']) && is_array($job['progress']) ? $job['progress'] : [],
        ];

        if ($payload['status'] === 'completed') {
            $payload['result'] = isset($job['result']) && is_array($job['result']) ? $job['result'] : [];
        } elseif ($payload['status'] === 'error') {
            // Upstream error text is for administrators; others get a plain message.
            $rawMessage = trim((string) ($job['error_message'] ?? ''));
            if (current_user_can('manage_options') && $rawMessage !== '') {
                $payload['message'] = $rawMessage;
            } else {
                // With their own key, users need to know when Google refused it.
                $payload['message'] = !empty($job['own_key'])
                    ? UserGeminiKey::explainFailure($rawMessage)
                    : __('The AI request failed. Please try again.', 'avpvh-ai-search');
            }
            // Request attempts and upstream details are diagnostics for administrators.
            $payload['meta'] = current_user_can('manage_options') && isset($job['error_meta']) && is_array($job['error_meta']) ? $job['error_meta'] : [];
        }

        wp_send_json_success($payload);
    }

    private function normalizeAjaxChatMessages(array $rawMessages): array {
        $allowedRoles = ['user', 'model'];
        $messages = [];
        foreach ($rawMessages as $rawMessage) {
            if (!is_array($rawMessage)) { continue; }
            $content = isset($rawMessage['content']) ? sanitize_textarea_field($rawMessage['content']) : '';
            if ($content === '') { continue; }
            $role = isset($rawMessage['role']) ? sanitize_text_field($rawMessage['role']) : '';
            if (!in_array($role, $allowedRoles, true)) { $role = 'user'; }
            $messages[] = $this->buildNormalizedChatMessage($role, $content, $rawMessage);
        }
        return $messages;
    }

    private function buildNormalizedChatMessage(string $role, string $content, array $rawMessage): array {
        $message = ['role' => $role, 'content' => $content];
        $createdAt = $this->normalizeMessageTimestamp($rawMessage['created_at'] ?? $rawMessage['createdAt'] ?? null);
        if ($createdAt !== null) { $message['created_at'] = $createdAt; }
        return $message;
    }

    private function normalizeMessageTimestamp(mixed $raw): ?int {
        if ($raw === null || !is_numeric($raw)) { return null; }
        $ts = (int) $raw;
        if ($ts > 1000000000000) { $ts = (int) floor($ts / 1000); }
        return $ts > 0 ? $ts : null;
    }

    private function extractExcludedSourcesFromRequest(): array {
        $rawValue = isset($_POST['excluded_sources']) ? wp_unslash($_POST['excluded_sources']) : '';
        if (!is_string($rawValue) || trim($rawValue) === '') { return []; }
        $decoded = json_decode($rawValue, true);
        if (!is_array($decoded)) { return []; }
        $excludedSources = [];
        foreach ($decoded as $item) {
            $normalized = is_array($item) ? $this->normalizeExcludedSourceItem($item) : null;
            if ($normalized !== null) { $excludedSources[] = $normalized; }
        }
        return $excludedSources;
    }

    private function normalizeExcludedSourceItem(array $item): ?array {
        $key   = isset($item['key'])   ? sanitize_text_field((string) $item['key'])  : '';
        $title = isset($item['title']) ? sanitize_text_field((string) $item['title']) : '';
        $url   = isset($item['url'])   ? esc_url_raw((string) $item['url'])           : '';
        if ($key === '' && $url === '' && $title === '') { return null; }
        return ['key' => $key, 'title' => $title, 'url' => $url];
    }

    private function resolveRequestedModel(AIProviderInterface $provider, string $requestedModel): string {
        // Only the models the frontend offers, not every model the key can reach.
        $config = $this->frontendAiPromptManager->getFrontendAiChatModelConfig($provider);
        $allowedModels = is_array($config['models'] ?? null) ? $config['models'] : [];
        $selectedModel = (string) ($config['selected_model'] ?? '');
        if (in_array($requestedModel, $allowedModels, true)) {
            return $requestedModel;
        }
        return $selectedModel !== '' ? $selectedModel : $provider->getModel();
    }

    private function sendAsyncJsonAndContinue(array $payload): void {
        $json = wp_json_encode($payload);
        $responseBody = is_string($json) ? $json : '{"success":false,"data":{"message":"Could not encode async response."}}';
        if (!headers_sent()) {
            status_header(202);
            header('Content-Type: application/json; charset=' . get_option('blog_charset'));
            header('Cache-Control: no-cache, must-revalidate, max-age=0');
            header('X-Accel-Buffering: no');
            header('Content-Length: ' . strlen($responseBody));
        }
        ignore_user_abort(true);
        echo $responseBody; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON body from wp_json_encode, sent as application/json.
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
            return;
        }
        while (ob_get_level() > 0) { ob_end_flush(); }
        flush();
    }
}
