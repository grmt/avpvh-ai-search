<?php
declare(strict_types=1);

use Geweb\AISearch\{ChatMeilisearchService, ConversationManager, GuestRateLimiter, ImageOcrService, IndexingRenderContext, ManagedSourceReferenceResolver, MarkdownContextReconstructor, SourceReferenceAjaxController};
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/security-stubs.php';

if (!function_exists('wp_attachment_is_image')) { function wp_attachment_is_image($post = null): bool { return true; } }
if (!function_exists('wp_set_current_user')) { function wp_set_current_user(int $id): void { $GLOBALS['security_user'] = $id; } }

/**
 * Second review round: request limits, key handling, indexing context and
 * size caps.
 */
final class AuditFollowUpTest extends TestCase {
    protected function setUp(): void {
        $GLOBALS['security_user'] = 1;
        $GLOBALS['security_caps'] = [1 => ['read_post' => true]];
        $GLOBALS['security_posts'] = [];
        $GLOBALS['security_post_meta'] = [];
        $GLOBALS['security_user_meta'] = [];
        $GLOBALS['security_transients'] = [];
        $GLOBALS['security_users'] = [];
        $GLOBALS['avpvh_test_options'] = [];
        $GLOBALS['wpdb'] = new class extends SecurityTestWpdb {
            public function query(string $query): int {
                if (preg_match("/SET option_value = CAST\\(option_value AS UNSIGNED\\) - 1 WHERE option_name = '([^']+)'/", $query, $match)) {
                    $count = (int) get_option($match[1], 0);
                    if ($count <= 0) {
                        return 0;
                    }
                    update_option($match[1], $count - 1, false);
                    return 1;
                }
                return parent::query($query);
            }
        };
        $_POST = [];
        putenv('GEWEB_MEILISEARCH_URL');
    }

    protected function tearDown(): void {
        $GLOBALS['wpdb'] = new AvpvhTestWpdb();
        $GLOBALS['security_users'] = [];
        $_POST = [];
        putenv('GEWEB_MEILISEARCH_URL');
    }

    public function testTwoChatsRunAtOnceAndSlotsAreReleased(): void {
        self::assertTrue(GuestRateLimiter::acquireChatSlot(1));
        self::assertTrue(GuestRateLimiter::acquireChatSlot(1));
        self::assertFalse(GuestRateLimiter::acquireChatSlot(1));
        GuestRateLimiter::releaseChatSlot(1);
        self::assertTrue(GuestRateLimiter::acquireChatSlot(1));

        $GLOBALS['security_caps'][2]['manage_options'] = true;
        for ($n = 0; $n < 5; $n++) {
            self::assertTrue(GuestRateLimiter::acquireChatSlot(2));
        }
        GuestRateLimiter::releaseChatSlot(2);
        GuestRateLimiter::releaseChatSlot(0);
    }

    public function testSearchRequestsPerUserAreLimited(): void {
        for ($n = 0; $n < 120; $n++) {
            GuestRateLimiter::enforceRequestsForUser(1);
        }
        try {
            GuestRateLimiter::enforceRequestsForUser(1);
            self::fail('The 121st request in a minute should be refused.');
        } catch (RuntimeException $error) {
            self::assertSame(429, $error->getCode());
        }
    }

    public function testMasterKeyOnlyForPinnedOrInternalHosts(): void {
        foreach (['meilisearch', '127.0.0.1', '10.0.0.5', '192.168.1.20', '[::1]', 'localhost'] as $host) {
            self::assertTrue(ChatMeilisearchService::isInternalHost($host), $host);
        }
        foreach (['8.8.8.8', 'unresolvable.invalid', ''] as $host) {
            self::assertFalse(ChatMeilisearchService::isInternalHost($host), $host);
        }

        $service = (new ReflectionClass(ChatMeilisearchService::class))->newInstanceWithoutConstructor();
        $request = new ReflectionMethod($service, 'request');
        update_option('meili_search_url', 'https://8.8.8.8:7700');
        try {
            $request->invoke($service, 'GET', '/tasks/1', null, true);
            self::fail('The master key must not go to a public host from the database.');
        } catch (UnexpectedValueException $error) {
            self::assertStringContainsString('GEWEB_MEILISEARCH_URL', $error->getMessage());
        }
    }

    public function testIndexingRendersAsTheConfiguredUserAndRestores(): void {
        $GLOBALS['security_users'] = [5];
        self::assertSame(5, IndexingRenderContext::resolveIndexingUserId());
        self::assertSame(5, IndexingRenderContext::runAsIndexingUser(static fn(): int => get_current_user_id()));
        self::assertSame(1, get_current_user_id());

        $GLOBALS['security_users'] = [];
        self::assertSame(-1, IndexingRenderContext::resolveIndexingUserId());
        self::assertSame(1, IndexingRenderContext::runAsIndexingUser(static fn(): int => get_current_user_id()));
    }

    public function testOcrSkipsImagesThatAreNotPublic(): void {
        $check = new ReflectionMethod(ImageOcrService::class, 'hasPublicParent');
        $image = new WP_Post();
        $image->post_status = 'inherit';
        $GLOBALS['security_posts'][10] = $image;
        self::assertTrue($check->invoke(null, 10));
        $image->post_status = 'private';
        self::assertFalse($check->invoke(null, 10));
        self::assertNull((new ImageOcrService())->buildAttachmentMarkdown(10));
    }

    public function testIdenticalSourceItemsAreReconstructedOnce(): void {
        update_option('geweb_aisearch_share_gemini_config_with_frontend', '1');
        $item = ['key' => str_repeat('k', 500), 'url' => 'https://example.test/a', 'sourceUrl' => '', 'text' => 'Snippet'];
        $_POST['items'] = [$item, $item, $item];
        $reconstructor = new class extends MarkdownContextReconstructor {
            public array $received = [];
            public function reconstructBatch(array $items): array { $this->received = $items; return []; }
        };
        try {
            (new SourceReferenceAjaxController(new ManagedSourceReferenceResolver(), $reconstructor))->ajaxReconstructSourceContexts();
        } catch (RuntimeException $done) {
            self::assertSame('JSON success', $done->getMessage());
        }
        self::assertCount(1, $reconstructor->received);
        self::assertSame(200, strlen($reconstructor->received[0]['key']));
    }

    public function testStoredMessagesAndSummariesAreCapped(): void {
        $manager = new ConversationManager();
        $normalize = new ReflectionMethod($manager, 'normalizeConversationMessage');
        $message = $normalize->invoke($manager, ['role' => 'user', 'content' => str_repeat('a', 300000)]);
        self::assertSame(200000, strlen($message['content']));

        $saved = $manager->saveFrontendConversation('chat-cap', [['role' => 'user', 'content' => 'Hi']], str_repeat('s', 1000), false, str_repeat('c', 30000));
        self::assertSame(300, mb_strlen($saved['summary']));
        self::assertSame(20000, mb_strlen($saved['context_summary']));
    }
}
