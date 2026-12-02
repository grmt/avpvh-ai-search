<?php
declare(strict_types=1);
use Geweb\AISearch\{Gemini, GeminiRequestDiagnostics, GeminiSearchCoordinator};
use PHPUnit\Framework\TestCase;
require_once __DIR__ . '/security-stubs.php';

final class GeminiTimeoutTest extends TestCase {
    public function testLowSpeedStreamTimeoutDoesNotFallBackToANewGeneration(): void {
        if (!function_exists('curl_init')) { self::markTestSkipped('Requires ext-curl.'); }
        $provider = (new ReflectionClass(Gemini::class))->newInstanceWithoutConstructor();
        $classifier = new ReflectionMethod($provider, 'isTimeoutException');
        $fallbacks = 0;
        $coordinator = new GeminiSearchCoordinator('https://generativelanguage.googleapis.com/v1beta', 'gemini-fixture', new GeminiRequestDiagnostics(), [], [
            'get_store_data' => static fn(): string => 'fixture-store',
            'supports_thought_summaries' => static fn(): bool => true,
            'make_streaming_request' => static function (): never { throw new RuntimeException('Operation too slow. Less than 1 bytes/sec transferred the last 120 seconds'); },
            'make_request' => static function () use (&$fallbacks): array { $fallbacks++; return []; },
            'is_timeout_exception' => static fn(Exception $error): bool => $classifier->invoke($provider, $error),
        ]);
        try {
            $coordinator->search([['role' => 'user', 'content' => 'Fixture question']], 'gemini-fixture');
            self::fail('The timeout should reach the caller.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Operation too slow', $error->getMessage());
        }
        self::assertSame(0, $fallbacks);
        self::assertFalse($classifier->invoke($provider, new RuntimeException('Permission denied')));
        self::assertTrue($classifier->invoke($provider, new RuntimeException('cURL error 28: Operation timed out')));
    }
    public function testThoughtsAndPartialTextCannotBeRecoveredAsACompletedAnswer(): void {
        $accumulator = new Geweb\AISearch\GeminiStreamingResponseAccumulator();
        $result = [];
        $thoughts = [];
        $answer = '';
        $error = '';
        foreach ([['content' => ['parts' => [['thought' => true, 'text' => 'Thinking']]]], ['content' => ['parts' => [['text' => 'Partial answer']]]]] as $candidate) {
            $lines = [json_encode(['candidates' => [$candidate]])];
            self::assertTrue($accumulator->flushEventDataLines($lines, $result, $thoughts, $answer, $error));
            self::assertFalse(Geweb\AISearch\GeminiStreamingResponseAccumulator::hasCompletedAnswer($result));
        }
        $lines = [json_encode(['candidates' => [['finishReason' => 'STOP']]])];
        self::assertTrue($accumulator->flushEventDataLines($lines, $result, $thoughts, $answer, $error));
        self::assertTrue(Geweb\AISearch\GeminiStreamingResponseAccumulator::hasCompletedAnswer($result));
    }

    public function testFinishedThoughtOnlyOrEmptyResponsesAreNotAnswers(): void {
        foreach ([[], [['thought' => true, 'text' => 'A thought']], [['text' => '   ']]] as $parts) {
            $response = ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => $parts]]]];
            self::assertFalse(Geweb\AISearch\GeminiStreamingResponseAccumulator::hasCompletedAnswer($response));
        }
        $truncated = ['candidates' => [['finishReason' => 'MAX_TOKENS', 'content' => ['parts' => [['text' => 'Unfinished text']]]]]];
        self::assertFalse(Geweb\AISearch\GeminiStreamingResponseAccumulator::hasCompletedAnswer($truncated));
    }

}
