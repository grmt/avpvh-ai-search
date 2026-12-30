<?php
declare(strict_types=1);

use Geweb\AISearch\{ChatArchiveController, ConversationAjaxController, ConversationManager, ConversationSharing, FrontendAiAccess, UserScope, UserScopeMigration, WorkspaceAdministratorAdoption, WorkspacePageVisibility};
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/security-stubs.php';

if (!class_exists('WP_Query')) {
    class WP_Query {
        public array $vars = [];
        public bool $is404 = false;
        public function __construct(array $vars = []) { $this->vars = $vars; }
        public function get(string $key) { return $this->vars[$key] ?? ''; }
        public function set(string $key, $value): void { $this->vars[$key] = $value; }
        public function set_404(): void { $this->is404 = true; }
    }
}
if (!function_exists('add_action')) { function add_action(string $hook, $callback, int $priority = 10, int $args = 1): void { $GLOBALS['security_actions'][$hook] = $callback; } }
if (!class_exists('WP_Comment_Query')) {
    class WP_Comment_Query {
        public array $query_vars = [];
    }
}
if (!function_exists('get_queried_object_id')) { function get_queried_object_id(): int { return $GLOBALS['security_queried'] ?? 0; } }
if (!function_exists('status_header')) { function status_header(int $code): void { $GLOBALS['security_status'] = $code; } }
if (!function_exists('nocache_headers')) { function nocache_headers(): void {} }
if (!function_exists('update_user_meta')) { function update_user_meta(int $id, string $key, $value): void { $GLOBALS['security_user_meta'][$id][$key] = $value; } }
if (!function_exists('wp_generate_uuid4')) { function wp_generate_uuid4(): string { return sprintf('%08x-0000-4000-8000-%012x', random_int(0, 0xffffffff), random_int(0, 0xffffffffff)); } }
if (!function_exists('absint')) { function absint($value): int { return abs((int) $value); } }
if (!function_exists('wp_generate_password')) { function wp_generate_password(int $length = 12, bool $special = true, bool $extra = false): string { return substr(bin2hex(random_bytes($length)), 0, $length); } }

/**
 * Personal chats shared with groups, member-only workspace pages and
 * membership that only an administrator grants.
 */
final class GroupWorkspacesTest extends TestCase {
    protected function setUp(): void {
        $GLOBALS['security_user'] = 1;
        $GLOBALS['security_caps'] = [1 => ['read_post' => true], 2 => ['read_post' => true], 3 => ['read_post' => true]];
        $GLOBALS['security_posts'] = [];
        $GLOBALS['security_post_meta'] = [];
        $GLOBALS['security_user_meta'] = [
            1 => ['geweb_ai_workspace_memberships' => [['workspace_id' => 'board', 'role' => 'member']]],
            2 => ['geweb_ai_workspace_memberships' => [['workspace_id' => 'board', 'role' => 'member']]],
            3 => ['geweb_ai_workspace_memberships' => [['workspace_id' => 'press', 'role' => 'member']]],
        ];
        $GLOBALS['security_transients'] = [];
        $GLOBALS['security_queried'] = 0;
        $GLOBALS['security_status'] = 200;
        $GLOBALS['avpvh_test_options'] = [
            'geweb_ai_workspace_definitions' => [
                'board' => ['workspace_id' => 'board', 'name' => 'Board'],
                'press' => ['workspace_id' => 'press', 'name' => 'Press'],
            ],
        ];
        $GLOBALS['wpdb'] = new class extends SecurityTestWpdb {
            public string $postmeta = 'wp_postmeta';
            public function get_results(string $query, $output = ARRAY_A): array {
                if (!str_contains($query, 'FROM `wp_postmeta`') && !str_contains($query, "FROM 'wp_postmeta'")) {
                    return parent::get_results($query, $output);
                }
                $rows = [];
                foreach ($GLOBALS['security_post_meta'] as $postId => $meta) {
                    if (($meta['workspace_id'] ?? '') !== '') {
                        $rows[] = ['post_id' => $postId, 'meta_value' => $meta['workspace_id']];
                    }
                }
                return $rows;
            }
        };
        $GLOBALS['wp_query'] = new WP_Query();
        $_POST = [];
    }

    protected function tearDown(): void {
        $GLOBALS['wpdb'] = new AvpvhTestWpdb();
        $GLOBALS['security_users'] = [];
        $_POST = [];
    }

    private function saveChat(int $userId, string $id, string $question): ConversationManager {
        $GLOBALS['security_user'] = $userId;
        $manager = new ConversationManager();
        $manager->saveFrontendConversation($id, [
            ['role' => 'user', 'content' => $question],
            ['role' => 'model', 'content' => 'Answer to ' . $question],
        ]);
        return $manager;
    }

    public function testChatsArePersonalUntilShared(): void {
        $this->saveChat(1, 'chat-1', 'Budget 2027?');
        $sharing = new ConversationSharing();

        $GLOBALS['security_user'] = 2;
        self::assertSame([], $sharing->getSharedSummaries());
        self::assertNull($sharing->getSharedConversation(new ConversationManager(), 1, 'chat-1', 'board'));
        self::assertSame([], (new ConversationManager())->getConversationLog());
    }

    public function testSharedChatIsReadableByGroupMembersOnly(): void {
        $owner = $this->saveChat(1, 'chat-1', 'Budget 2027?');
        $sharing = new ConversationSharing();
        self::assertSame(['board'], $sharing->setShared('chat-1', 'board', true));

        $GLOBALS['security_user'] = 2;
        $summaries = $sharing->getSharedSummaries();
        self::assertCount(1, $summaries);
        self::assertSame('chat-1', $summaries[0]['id']);
        self::assertSame('User 1', $summaries[0]['ownerName']);
        self::assertSame('Board', $summaries[0]['workspaceName']);
        self::assertFalse($summaries[0]['isOwn']);
        $shared = $sharing->getSharedConversation(new ConversationManager(), 1, 'chat-1', 'board');
        self::assertSame('Budget 2027?', $shared['messages'][0]['content']);

        $GLOBALS['security_user'] = 3;
        self::assertSame([], $sharing->getSharedSummaries());
        self::assertNull($sharing->getSharedConversation(new ConversationManager(), 1, 'chat-1', 'board'));
        self::assertNull($sharing->getSharedConversation(new ConversationManager(), 1, 'chat-1', 'press'));
    }

    public function testOwnersCanOnlyShareTheirOwnChatsWithTheirOwnGroups(): void {
        $owner = $this->saveChat(1, 'chat-1', 'Budget 2027?');
        $sharing = new ConversationSharing();
        self::assertNull($sharing->setShared('chat-1', 'press', true));
        self::assertNull($sharing->setShared('missing', 'board', true));

        $GLOBALS['security_user'] = 2;
        self::assertNull($sharing->setShared('chat-1', 'board', true));
    }

    public function testUnsharingAndDeletingRemoveAccess(): void {
        $owner = $this->saveChat(1, 'chat-1', 'Budget 2027?');
        $sharing = new ConversationSharing();
        $sharing->setShared('chat-1', 'board', true);
        $owner->saveFrontendConversation('chat-1', [['role' => 'user', 'content' => 'Budget 2027, revised?']]);
        self::assertSame(['board'], ConversationSharing::sharedWorkspaceIds(ConversationSharing::findConversationOfUser(1, 'chat-1')));

        self::assertSame([], $sharing->setShared('chat-1', 'board', false));
        $GLOBALS['security_user'] = 2;
        self::assertSame([], $sharing->getSharedSummaries());

        $GLOBALS['security_user'] = 1;
        $sharing->setShared('chat-1', 'board', true);
        self::assertTrue($owner->deleteConversation('chat-1'));
        $GLOBALS['security_user'] = 2;
        self::assertSame([], $sharing->getSharedSummaries());
        self::assertSame([], get_option(UserScope::getOptionNameForScope('geweb_aisearch_shared_conversations', 'workspace_board')));
    }

    public function testSharingEndpoints(): void {
        update_option('geweb_aisearch_share_gemini_config_with_frontend', '1');
        $owner = $this->saveChat(1, 'chat-1', 'Budget 2027?');
        $controller = new ConversationAjaxController($owner);

        $_POST = ['conversation_id' => 'chat-1', 'workspace_id' => 'board', 'shared' => '1'];
        self::assertSame(['board'], $this->jsonSuccess([$controller, 'ajaxShareFrontendConversation'])['shared_workspace_ids']);
        $_POST = ['conversation_id' => 'chat-1', 'workspace_id' => 'press', 'shared' => '1'];
        self::assertSame(403, $this->jsonError([$controller, 'ajaxShareFrontendConversation']));

        $GLOBALS['security_user'] = 2;
        $controller = new ConversationAjaxController(new ConversationManager());
        $_POST = [];
        self::assertCount(1, $this->jsonSuccess([$controller, 'ajaxGetSharedConversations'])['conversations']);
        $_POST = ['owner_id' => '1', 'conversation_id' => 'chat-1', 'workspace_id' => 'board'];
        self::assertSame('chat-1', $this->jsonSuccess([$controller, 'ajaxGetSharedConversation'])['conversation']['id']);
        $_POST['workspace_id'] = 'press';
        self::assertSame(404, $this->jsonError([$controller, 'ajaxGetSharedConversation']));
    }

    private function jsonSuccess(callable $call): array {
        try {
            $call();
        } catch (RuntimeException $done) {
            self::assertSame('JSON success', $done->getMessage());
        }
        return $GLOBALS['security_json'];
    }

    private function jsonError(callable $call): int {
        try {
            $call();
        } catch (RuntimeException $done) {
            self::assertSame('JSON error', $done->getMessage());
            return $done->getCode();
        }
        self::fail('Expected an error response.');
    }

    public function testOnlyMembersUseTheAiSearchOnceWorkspacesExist(): void {
        update_option('geweb_aisearch_share_gemini_config_with_frontend', '1');
        self::assertTrue(FrontendAiAccess::currentUserCanUseGeminiFrontend());
        $GLOBALS['security_user_meta'][1] = [];
        self::assertSame('', UserScope::getCurrentWorkspaceId());
        self::assertFalse(FrontendAiAccess::currentUserCanUseGeminiFrontend());
        $GLOBALS['security_caps'][1]['manage_options'] = true;
        self::assertTrue(FrontendAiAccess::currentUserCanUseGeminiFrontend());
    }

    public function testOnlyWorkspaceDoesNotAdoptUsersWhoWereNeverAdded(): void {
        unset($GLOBALS['avpvh_test_options']['geweb_ai_workspace_definitions']['press']);
        $GLOBALS['security_user'] = 4;
        self::assertSame('', UserScope::getCurrentWorkspaceId());
    }

    public function testBootstrapOnlyAddsAdministrators(): void {
        $GLOBALS['security_caps'][5] = ['manage_options' => true];
        $GLOBALS['security_user_meta'][4] = [];
        $GLOBALS['security_user_meta'][5] = [];
        $GLOBALS['security_users'] = [4, 5];
        $assign = new ReflectionMethod(UserScopeMigration::class, 'assignExistingUsersToBootstrapWorkspace');
        $assign->invoke(null, 'board');
        self::assertSame([], $GLOBALS['security_user_meta'][4]);
        self::assertSame('board', $GLOBALS['security_user_meta'][5]['geweb_ai_workspace_memberships'][0]['workspace_id']);
    }

    public function testNewAdministratorJoinsTheOnlyWorkspaceAsAdmin(): void {
        unset($GLOBALS['avpvh_test_options']['geweb_ai_workspace_definitions']['press']);
        WorkspaceAdministratorAdoption::registerHooks();
        foreach (['user_register', 'set_user_role', 'add_user_role', 'granted_super_admin'] as $hook) {
            self::assertSame([WorkspaceAdministratorAdoption::class, 'adopt'], $GLOBALS['security_actions'][$hook]);
        }

        $GLOBALS['security_caps'][6] = ['manage_options' => true];
        $GLOBALS['security_user_meta'][6] = [];
        WorkspaceAdministratorAdoption::adopt('6');
        self::assertSame(
            [['workspace_id' => 'board', 'role' => 'admin', 'external_groups' => []]],
            $GLOBALS['security_user_meta'][6]['geweb_ai_workspace_memberships']
        );
        $GLOBALS['security_user'] = 6;
        self::assertSame('board', UserScope::getCurrentWorkspaceId());
    }

    public function testAdoptionLeavesOthersAndExistingMembershipsAlone(): void {
        unset($GLOBALS['avpvh_test_options']['geweb_ai_workspace_definitions']['press']);
        $GLOBALS['security_caps'][2]['manage_options'] = true;
        $GLOBALS['security_user_meta'][4] = [];
        WorkspaceAdministratorAdoption::adopt(4);
        WorkspaceAdministratorAdoption::adopt(2);
        WorkspaceAdministratorAdoption::adopt(0);
        self::assertSame([], $GLOBALS['security_user_meta'][4]);
        self::assertSame('member', $GLOBALS['security_user_meta'][2]['geweb_ai_workspace_memberships'][0]['role']);
        self::assertArrayNotHasKey(0, $GLOBALS['security_user_meta']);
    }

    public function testNoAdoptionWhenTheSiteHasSeveralWorkspaces(): void {
        $GLOBALS['security_caps'][6] = ['manage_options' => true];
        $GLOBALS['security_user_meta'][6] = [];
        WorkspaceAdministratorAdoption::adopt(6);
        self::assertSame([], $GLOBALS['security_user_meta'][6]);

        $GLOBALS['avpvh_test_options']['geweb_ai_workspace_definitions'] = [];
        WorkspaceAdministratorAdoption::adopt(6);
        self::assertSame([], $GLOBALS['security_user_meta'][6]);
    }

    public function testWorkspacePagesAreHiddenFromNonMembers(): void {
        $GLOBALS['security_post_meta'][50] = ['workspace_id' => 'press'];
        $GLOBALS['security_post_meta'][51] = ['workspace_id' => 'board'];
        $visibility = new WorkspacePageVisibility();
        self::assertFalse($visibility->currentUserCanView(50));
        self::assertTrue($visibility->currentUserCanView(51));
        self::assertTrue($visibility->currentUserCanView(52));

        $GLOBALS['security_queried'] = 50;
        $visibility->hideSingularPage();
        self::assertTrue($GLOBALS['wp_query']->is404);
        self::assertSame(404, $GLOBALS['security_status']);

        $page = new WP_Post();
        $page->ID = 50;
        self::assertSame(404, $visibility->filterRestPage('response', $page)->status);
        $page->ID = 51;
        self::assertSame('response', $visibility->filterRestPage('response', $page));

        // The hidden list is computed once per request, for its one user.
        $GLOBALS['security_user'] = 0;
        self::assertFalse((new WorkspacePageVisibility())->currentUserCanView(51));
    }

    public function testPageQueriesOnlyListPagesOfOwnWorkspaces(): void {
        $visibility = new WorkspacePageVisibility();
        $query = new WP_Query(['post_type' => 'page', 'meta_query' => [['key' => 'color', 'value' => 'blue']]]);
        $visibility->filterQuery($query);
        $meta = $query->get('meta_query');
        self::assertSame('AND', $meta['relation']);
        self::assertSame(['board'], $meta[1][2]['value']);

        $posts = new WP_Query(['post_type' => 'post']);
        $visibility->filterQuery($posts);
        self::assertSame('', $posts->get('meta_query'));

        $GLOBALS['security_user'] = 0;
        $guest = new WP_Query(['post_type' => 'any']);
        $visibility->filterQuery($guest);
        self::assertCount(3, $guest->get('meta_query')[0]);

        $GLOBALS['security_user'] = 1;
        $GLOBALS['security_caps'][1]['manage_options'] = true;
        $admin = new WP_Query(['post_type' => 'page']);
        $visibility->filterQuery($admin);
        self::assertSame('', $admin->get('meta_query'));
    }

    public function testVisibilityHooksAndVisiblePagesStayUntouched(): void {
        $GLOBALS['security_actions'] = [];
        $visibility = new WorkspacePageVisibility();
        $visibility->registerHooks();
        self::assertArrayHasKey('pre_get_posts', $GLOBALS['security_actions']);
        self::assertArrayHasKey('template_redirect', $GLOBALS['security_actions']);

        $GLOBALS['security_post_meta'][51] = ['workspace_id' => 'board'];
        $GLOBALS['security_queried'] = 51;
        $visibility->hideSingularPage();
        self::assertFalse($GLOBALS['wp_query']->is404);
        self::assertSame(200, $GLOBALS['security_status']);
    }

    public function testPrivateArchiveChatsNeedPrivateReadCapabilities(): void {
        $controller = (new ReflectionClass(ChatArchiveController::class))->newInstanceWithoutConstructor();
        $canViewPrivate = new ReflectionMethod($controller, 'canViewPrivate');
        self::assertFalse($canViewPrivate->invoke($controller));
        $GLOBALS['security_caps'][1]['read_private_posts'] = true;
        self::assertFalse($canViewPrivate->invoke($controller));
        $GLOBALS['security_caps'][1]['read_private_pages'] = true;
        self::assertTrue($canViewPrivate->invoke($controller));
    }

    public function testSharingEndpointsNeedFrontendAccess(): void {
        $GLOBALS['security_user_meta'][1] = [];
        $controller = new ConversationAjaxController(new ConversationManager());
        foreach (['ajaxShareFrontendConversation', 'ajaxGetSharedConversations', 'ajaxGetSharedConversation'] as $method) {
            self::assertSame(403, $this->jsonError([$controller, $method]), $method);
        }
    }

    public function testMissingChatsAndUsersAreHandled(): void {
        self::assertNull(ConversationSharing::findConversationOfUser(0, 'chat-1'));
        $displayName = new ReflectionMethod(ConversationSharing::class, 'displayName');
        self::assertSame('', $displayName->invoke(null, 0));
        self::assertSame('User 7', $displayName->invoke(null, 7));
    }

    public function testAttachmentsCommentsAndEmbedsOfHiddenPagesAreHidden(): void {
        $GLOBALS['security_post_meta'][50] = ['workspace_id' => 'press'];
        $attachment = new WP_Post();
        $attachment->post_type = 'attachment';
        $attachment->post_parent = 50;
        $GLOBALS['security_posts'][60] = $attachment;
        $visibility = new WorkspacePageVisibility();

        self::assertSame([50], $visibility->getHiddenPageIds());
        self::assertFalse($visibility->currentUserCanView(60));
        self::assertSame(0, $visibility->filterEmbedPostId(50));
        self::assertSame(51, $visibility->filterEmbedPostId(51));

        $comments = new WP_Comment_Query();
        $comments->query_vars['post__not_in'] = [7];
        $visibility->filterCommentQuery($comments);
        self::assertSame([7, 50], $comments->query_vars['post__not_in']);

        $media = new WP_Query(['post_type' => 'attachment']);
        $visibility->filterQuery($media);
        self::assertSame([50], $media->get('post_parent__not_in'));
        self::assertSame('', $media->get('meta_query'));
    }

    public function testFormerMembersNoLongerShareButCanUnshare(): void {
        $owner = $this->saveChat(1, 'chat-1', 'Budget 2027?');
        $sharing = new ConversationSharing();
        $sharing->setShared('chat-1', 'board', true);

        $GLOBALS['security_user_meta'][1]['geweb_ai_workspace_memberships'] = [['workspace_id' => 'press', 'role' => 'member']];
        $GLOBALS['security_user'] = 2;
        self::assertSame([], $sharing->getSharedSummaries());

        $GLOBALS['security_user'] = 1;
        self::assertNull($sharing->setShared('chat-1', 'board', true));
        self::assertSame([], $sharing->setShared('chat-1', 'board', false));
    }

    public function testOneMemberCannotCrowdOutTheGroup(): void {
        $index = [];
        for ($n = 0; $n < 60; $n++) {
            $index['1:c' . $n] = ['owner_id' => 1, 'conversation_id' => 'c' . $n, 'shared_at' => $n];
        }
        $index['2:other'] = ['owner_id' => 2, 'conversation_id' => 'other', 'shared_at' => 1];
        $limited = (new ReflectionMethod(ConversationSharing::class, 'limitPerOwner'))->invoke(null, $index, 1);
        self::assertCount(51, $limited);
        self::assertArrayHasKey('2:other', $limited);
        self::assertArrayHasKey('1:c0', $limited);
        self::assertArrayNotHasKey('1:c59', $limited);
    }

    public function testChatsThatFallOffTheListAreUnshared(): void {
        $owner = $this->saveChat(1, 'old-chat', 'Oldest question');
        $sharing = new ConversationSharing();
        $sharing->setShared('old-chat', 'board', true);
        $store = new ReflectionMethod($owner, 'storeTrimmedConversations');
        $conversations = [];
        for ($n = 0; $n < 50; $n++) {
            $conversations['new-' . $n] = ['id' => 'new-' . $n, 'last_used_at' => 1000 - $n];
        }
        $conversations['old-chat'] = ConversationSharing::findConversationOfUser(1, 'old-chat');
        $store->invoke($owner, $conversations);
        self::assertNull(ConversationSharing::findConversationOfUser(1, 'old-chat'));
        self::assertSame([], get_option(UserScope::getOptionNameForScope('geweb_aisearch_shared_conversations', 'workspace_board')));
    }

}
