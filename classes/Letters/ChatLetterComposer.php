<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/**
 * Writes a letter (or memo) from selected chats and the document passages
 * behind their answers, and publishes it as a page in a workspace, so only
 * that workspace's members see it.
 */
class ChatLetterComposer {
    public const META_LETTER = '_geweb_letter';
    private const MAX_CHATS = 20;
    private const MAX_INSTRUCTION_CHARS = 4000;
    private const MAX_TRANSCRIPT_CHARS = 60000;
    private const MAX_MESSAGE_CHARS = 3000;

    private WorkspaceMembershipService $memberships;
    private ConversationSharing $sharing;

    public function __construct(?WorkspaceMembershipService $memberships = null, ?ConversationSharing $sharing = null) {
        $this->memberships = $memberships ?? new WorkspaceMembershipService();
        $this->sharing = $sharing ?? new ConversationSharing($this->memberships);
    }

    /**
     * @param array<int,array{owner_id?:int,conversation_id?:string,workspace_id?:string}> $chatRefs
     * @param callable(string):string $generate Turns the prompt into the letter's Markdown.
     * @return array{page_id:int,url:string}
     */
    public function compose(string $instruction, array $chatRefs, string $workspaceId, callable $generate): array {
        $instruction = trim(mb_substr($instruction, 0, self::MAX_INSTRUCTION_CHARS));
        $workspaceId = WorkspaceRegistry::normalizeWorkspaceId($workspaceId);
        if ($instruction === '' || !$this->memberships->userBelongsToWorkspace(get_current_user_id(), $workspaceId)) {
            throw new \InvalidArgumentException('Choose a group you belong to and describe the letter.');
        }

        $conversations = $this->loadConversations($chatRefs);
        if ($conversations === []) {
            throw new \InvalidArgumentException('Select at least one chat you can read.');
        }

        $references = (new LetterReferenceCollector(self::documentUrls()))->collect($conversations);
        $markdown = trim($generate(self::buildPrompt($instruction, $conversations, $references)));
        if ($markdown === '') {
            throw new \RuntimeException('The AI returned no text. Please try again.');
        }

        $blocks = LetterMarkdown::parse($markdown);
        $pageId = wp_insert_post([
            'post_type' => 'page',
            'post_status' => 'publish',
            'post_title' => self::buildTitle($blocks, $instruction),
            'post_content' => LetterMarkdown::toHtml(self::withoutTitle($blocks), count($references)) . self::referencesHtml($references),
            'meta_input' => [
                WorkspaceMembershipService::PAGE_WORKSPACE_META_KEY => $workspaceId,
                self::META_LETTER => [
                    'instruction' => $instruction,
                    'markdown' => $markdown,
                    'references' => $references,
                    'created_by' => get_current_user_id(),
                ],
            ],
        ], true);
        if (is_wp_error($pageId)) {
            throw new \RuntimeException('The letter page could not be created.');
        }

        return ['page_id' => (int) $pageId, 'url' => (string) get_permalink((int) $pageId)];
    }

    /**
     * Own chats, or chats shared with a group the current user belongs to.
     *
     * @param array<int,array<string,mixed>> $chatRefs
     * @return array<int,array<string,mixed>>
     */
    public function loadConversations(array $chatRefs): array {
        $userId = get_current_user_id();
        $manager = new ConversationManager();
        $conversations = [];
        foreach (array_slice($chatRefs, 0, self::MAX_CHATS) as $ref) {
            $ownerId = (int) ($ref['owner_id'] ?? 0);
            $conversationId = (string) ($ref['conversation_id'] ?? '');
            $conversation = $ownerId <= 0 || $ownerId === $userId
                ? ConversationSharing::findConversationOfUser($userId, $conversationId)
                : $this->sharing->getSharedConversation($manager, $ownerId, $conversationId, (string) ($ref['workspace_id'] ?? ''));
            if ($conversation !== null) {
                $conversations[] = $conversation;
            }
        }
        return $conversations;
    }

    /**
     * @param array<int,array<string,mixed>> $conversations
     * @param array<int,array{title:string,url:string,text:string}> $references
     */
    public static function buildPrompt(string $instruction, array $conversations, array $references): string {
        $passages = [];
        foreach ($references as $index => $reference) {
            $passages[] = '[' . ($index + 1) . '] ' . $reference['title'] . ($reference['text'] !== '' ? "\n" . $reference['text'] : '');
        }

        return "Write the requested document from the chats and the numbered passages from the case documents below.\n\n"
            . "Task: " . $instruction . "\n\n"
            . "Rules:\n"
            . "- Use only facts from the chats and the passages; do not invent anything. Say so when information is missing.\n"
            . "- Cite the passage behind each factual statement as [n], using only numbers from the list.\n"
            . "- Write in the language of the task.\n"
            . "- Use Markdown: '# ' for the title, paragraphs, lists with '- ' or '1. ', **bold**. No tables, no code blocks, and no reference list at the end (it is added automatically).\n\n"
            . "Passages:\n" . ($passages !== [] ? implode("\n\n", $passages) : '(none)') . "\n\n"
            . "Chats:\n" . self::buildTranscript($conversations);
    }

    /** @param array<int,array<string,mixed>> $conversations */
    private static function buildTranscript(array $conversations): string {
        $lines = [];
        foreach ($conversations as $index => $conversation) {
            $lines[] = '--- Chat ' . ($index + 1) . ': ' . (string) ($conversation['summary'] ?? '');
            foreach ((array) ($conversation['messages'] ?? []) as $message) {
                $text = trim(wp_strip_all_tags((string) ($message['content'] ?? '')));
                if ($text !== '') {
                    $lines[] = (($message['role'] ?? '') === 'model' ? 'Answer: ' : 'Question: ') . mb_substr($text, 0, self::MAX_MESSAGE_CHARS);
                }
            }
        }
        return mb_substr(implode("\n", $lines), 0, self::MAX_TRANSCRIPT_CHARS);
    }

    /** @param array<int,array<string,mixed>> $blocks */
    private static function buildTitle(array $blocks, string $instruction): string {
        $first = $blocks[0] ?? [];
        $title = ($first['type'] ?? '') === 'heading' ? (string) $first['text'] : $instruction;
        return mb_substr(trim(wp_strip_all_tags(str_replace('*', '', $title))), 0, 120);
    }

    /**
     * @param array<int,array<string,mixed>> $blocks
     * @return array<int,array<string,mixed>>
     */
    private static function withoutTitle(array $blocks): array {
        return ($blocks[0]['type'] ?? '') === 'heading' ? array_slice($blocks, 1) : $blocks;
    }

    /** @param array<int,array{title:string,url:string,text:string}> $references */
    public static function referencesHtml(array $references): string {
        if ($references === []) {
            return '';
        }
        $items = '';
        foreach ($references as $index => $reference) {
            $title = esc_html($reference['title'] !== '' ? $reference['title'] : $reference['url']);
            $link = $reference['url'] !== ''
                ? '<a href="' . esc_url(self::passageUrl($reference)) . '">' . $title . '</a>'
                : $title;
            $quote = $reference['text'] !== '' ? '<blockquote>' . esc_html($reference['text']) . '</blockquote>' : '';
            $items .= '<li id="ref-' . ($index + 1) . '">' . $link . $quote . '</li>';
        }
        return '<section class="geweb-letter-references"><h2>' . esc_html(self::referencesLabel()) . '</h2><ol>' . $items . '</ol></section>';
    }

    /** The plugin ships no translations yet; Dutch sites get Dutch letters. */
    public static function referencesLabel(): string {
        $locale = function_exists('determine_locale') ? (string) determine_locale() : (string) get_locale();
        return str_starts_with($locale, 'nl') ? 'Referenties' : __('References', 'avpvh-ai-search');
    }

    /**
     * A PDF link opens at the passage (the viewer searches its first words).
     *
     * @param array{title:string,url:string,text:string} $reference
     */
    public static function passageUrl(array $reference): string {
        $path = strtolower((string) wp_parse_url($reference['url'], PHP_URL_PATH));
        if ($reference['text'] === '' || !str_ends_with($path, '.pdf')) {
            return $reference['url'];
        }
        $words = implode(' ', array_slice(preg_split('/\s+/u', $reference['text']) ?: [], 0, 8));
        return strtok($reference['url'], '#') . '#search=' . rawurlencode($words);
    }

    /**
     * Document names known to the site, for passages whose answer had no link.
     *
     * @return array<string,string>
     */
    private static function documentUrls(): array {
        $store = new DocumentStore();
        if (!$store->hasReferencedDocumentOverviewCache()) {
            return [];
        }
        $urls = [];
        foreach ($store->getReferencedDocumentOverview(false) as $item) {
            $url = (string) ($item['file_url'] ?? '');
            foreach ([(string) ($item['display_name'] ?? ''), (string) ($item['nice_name'] ?? ''), rawurldecode(basename($url))] as $name) {
                if ($name !== '' && $url !== '') {
                    $urls[strtolower($name)] = $url;
                }
            }
        }
        return $urls;
    }
}
