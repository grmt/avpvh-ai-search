<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/**
 * Creating a letter from chats (frontend AJAX), the e-mail and Word downloads,
 * and the action buttons (e-mail, Word, PDF via print) on a letter page.
 */
class ChatLetterController {
    private const DOWNLOAD_ACTION = 'geweb_letter_download';

    /** @var callable(string):string */
    private $generate;

    /** @param (callable(string):string)|null $generate Writes the letter for a prompt; defaults to the AI provider. */
    public function __construct(?callable $generate = null) {
        $this->generate = $generate ?? static function (string $prompt): string {
            $provider = ProviderFactory::makeForCurrentUser('letter');
            if (!method_exists($provider, 'generateText')) {
                throw new LetterException('The AI provider cannot write letters.');
            }
            $text = $provider->generateText($prompt);
            if (method_exists($provider, 'getLastTextMeta')) {
                KeyUsageLedger::record(ProviderFactory::lastKeyId(), get_current_user_id(), 'letter', $provider->getLastTextMeta());
            }
            return $text;
        };
    }

    public function registerHooks(): void {
        GuestAccess::registerFrontendAjax('geweb_create_chat_letter', [$this, 'ajaxCreateLetter']);
        add_action('admin_post_' . self::DOWNLOAD_ACTION, [$this, 'handleDownload']);
        add_filter('the_content', [$this, 'appendLetterActions'], 20);
    }

    public function ajaxCreateLetter(): void {
        check_ajax_referer('geweb_ai_search_search', 'nonce');
        if (!FrontendAiAccess::currentUserCanUseGeminiFrontend()) {
            wp_send_json_error(['message' => FrontendAiAccess::getFrontendDisabledMessage()], 403);
        }
        if (!FrontendAiAccess::currentUserCanAskAi()) {
            wp_send_json_error(['message' => FrontendAiAccess::getMissingKeyMessage(), 'code' => 'missing_key'], 403);
        }
        $userId = get_current_user_id();
        GuestRateLimiter::enforceForUser($userId);
        if (!GuestRateLimiter::acquireChatSlot($userId)) {
            wp_send_json_error(['message' => __('Another AI answer is still running. Please wait for it to finish.', 'avpvh-ai-search')], 429);
        }

        try {
            if (function_exists('set_time_limit')) {
                set_time_limit(300);
            }
            $result = (new ChatLetterComposer())->compose(
                PromptSupport::normalizePromptInput($_POST['instruction'] ?? ''),
                self::readChatRefs(),
                sanitize_key(wp_unslash((string) ($_POST['workspace_id'] ?? ''))),
                $this->generate
            );
        } catch (\Exception $error) {
            GuestRateLimiter::releaseChatSlot($userId);
            error_log('geweb-ai-search: letter failed: ' . $error->getMessage());
            $message = $error instanceof \InvalidArgumentException || current_user_can('manage_options')
                ? $error->getMessage()
                : __('The letter could not be written. Please try again.', 'avpvh-ai-search');
            wp_send_json_error(['message' => $message], 400);
        }
        GuestRateLimiter::releaseChatSlot($userId);

        wp_send_json_success($result);
    }

    /**
     * @return array<int,array{owner_id:int,conversation_id:string,workspace_id:string}>
     */
    private static function readChatRefs(): array {
        $raw = isset($_POST['chats']) && is_array($_POST['chats']) ? wp_unslash($_POST['chats']) : [];
        $refs = [];
        foreach (array_slice($raw, 0, 20) as $item) {
            if (is_array($item)) {
                $refs[] = [
                    'owner_id' => absint($item['owner_id'] ?? 0),
                    'conversation_id' => FrontendAiContext::sanitizeConversationId($item['conversation_id'] ?? ''),
                    'workspace_id' => sanitize_key((string) ($item['workspace_id'] ?? '')),
                ];
            }
        }
        return $refs;
    }

    /** E-mail draft (.eml) or Word document for a letter page the user may read. */
    public function handleDownload(): void {
        $pageId = isset($_GET['page_id']) ? absint(wp_unslash($_GET['page_id'])) : 0;
        $format = isset($_GET['format']) ? sanitize_key(wp_unslash($_GET['format'])) : '';
        check_admin_referer(self::DOWNLOAD_ACTION . '_' . $pageId);
        $download = self::buildDownload($pageId, $format);
        if ($download === null) {
            wp_die(esc_html__('This letter is not available.', 'avpvh-ai-search'), '', ['response' => 404]);
        }

        nocache_headers();
        header('Content-Type: ' . $download['type']);
        header('Content-Disposition: attachment; filename="' . $download['name'] . '"');
        header('Content-Length: ' . strlen($download['contents']));
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary file download
        echo $download['contents'];
        exit;
    }

    /**
     * The file for a letter page the current user may read, or null.
     *
     * @return array{name:string,type:string,contents:string}|null
     */
    public static function buildDownload(int $pageId, string $format): ?array {
        $letter = self::getLetter($pageId);
        if ($letter === null || !is_user_logged_in() || !(new WorkspacePageVisibility())->currentUserCanView($pageId)
            || !in_array($format, ['eml', 'docx'], true)) {
            return null;
        }

        $title = get_the_title($pageId);
        return [
            'name' => sanitize_file_name($title !== '' ? $title : 'letter') . '.' . $format,
            'type' => $format === 'eml' ? 'message/rfc822' : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'contents' => $format === 'eml'
                ? LetterEmailBuilder::build($title, $letter['markdown'], $letter['references'])
                : (new LetterDocxBuilder())->build($title, $letter['markdown'], $letter['references']),
        ];
    }

    /** Buttons above a letter page: e-mail with attachments, Word, PDF (print). */
    public function appendLetterActions(string $content): string {
        $pageId = (int) get_the_ID();
        if ($pageId <= 0 || !is_singular() || !in_the_loop() || self::getLetter($pageId) === null || !is_user_logged_in()) {
            return $content;
        }

        $link = static fn(string $format): string => wp_nonce_url(
            add_query_arg(['action' => self::DOWNLOAD_ACTION, 'page_id' => $pageId, 'format' => $format], admin_url('admin-post.php', 'relative')),
            self::DOWNLOAD_ACTION . '_' . $pageId
        );
        $actions = '<div class="geweb-letter-actions">'
            . '<a class="button" href="' . esc_url($link('eml')) . '">' . esc_html__('E-mail with documents', 'avpvh-ai-search') . '</a> '
            . '<a class="button" href="' . esc_url($link('docx')) . '">' . esc_html__('Word document', 'avpvh-ai-search') . '</a> '
            . '<button type="button" class="button" onclick="window.print()">' . esc_html__('PDF (print)', 'avpvh-ai-search') . '</button>'
            . '</div>'
            . '<style>.geweb-letter-actions{display:flex;gap:8px;flex-wrap:wrap;margin:0 0 1.5em}'
            . '.geweb-letter-references blockquote{margin:.4em 0 1em;padding-left:1em;border-left:3px solid #ccc;color:#555;font-size:.95em}'
            . '@media print{.geweb-letter-actions,#wpadminbar,header,footer,nav,aside,.site-header,.site-footer,.comments-area{display:none!important}}</style>';

        return $actions . $content;
    }

    /**
     * @return array{instruction:string,markdown:string,references:array<int,array{title:string,url:string,text:string}>}|null
     */
    public static function getLetter(int $pageId): ?array {
        $letter = $pageId > 0 ? get_post_meta($pageId, ChatLetterComposer::META_LETTER, true) : null;
        if (!is_array($letter) || !isset($letter['markdown'])) {
            return null;
        }
        $references = [];
        foreach ((array) ($letter['references'] ?? []) as $reference) {
            if (is_array($reference)) {
                $references[] = [
                    'title' => (string) ($reference['title'] ?? ''),
                    'url' => (string) ($reference['url'] ?? ''),
                    'text' => (string) ($reference['text'] ?? ''),
                ];
            }
        }
        return ['instruction' => (string) ($letter['instruction'] ?? ''), 'markdown' => (string) $letter['markdown'], 'references' => $references];
    }
}
