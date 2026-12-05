<?php
declare(strict_types=1);
use Geweb\AISearch\{Gemini, GeminiHttpClient, GeminiRequestDiagnostics};
use PHPUnit\Framework\TestCase;
require_once __DIR__ . '/security-stubs.php';

/** Real cURL stalls must preserve complete answers and reject thought-only data. */
final class GeminiStreamingTransportTest extends TestCase {
    private function withStalledStream(string $mode, callable $assertion): void {
        if (!function_exists('curl_init') || !function_exists('proc_open')) {
            self::markTestSkipped('Requires ext-curl and a loopback PHP fixture process.');
        }
        $process = proc_open([PHP_BINARY, __DIR__ . '/fixtures/stalled-sse-server.php', $mode], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        try {
            fclose($pipes[0]);
            unset($pipes[0]);
            stream_set_timeout($pipes[1], 5);
            $address = trim((string) fgets($pipes[1]));
            self::assertMatchesRegularExpression('/^127\.0\.0\.1:[0-9]+$/D', $address, 'The fixture must bind only to loopback.');
            $assertion('http://' . $address . '/models/gemini-fixture:streamGenerateContent');
        } finally {
            proc_terminate($process);
            foreach ($pipes as $pipe) { if (is_resource($pipe)) { fclose($pipe); } }
            proc_close($process);
        }
    }
    private function client(GeminiRequestDiagnostics $diagnostics, ?callable $progress = null): GeminiHttpClient {
        $provider = (new ReflectionClass(Gemini::class))->newInstanceWithoutConstructor();
        $classifier = new ReflectionMethod($provider, 'isTimeoutException');
        return new GeminiHttpClient('fixture-stream-key', $diagnostics, [
            'is_timeout' => static fn(Exception $error): bool => $classifier->invoke($provider, $error),
            'stream_progress' => $progress,
        ]);
    }
    public function testStalledThoughtOnlyStreamIsNotReturnedAsAnAnswer(): void {
        $this->withStalledStream('thought', function (string $url): void {
            $diagnostics = new GeminiRequestDiagnostics();
            $progress = [];
            $client = $this->client($diagnostics, static function (array $update) use (&$progress): void { $progress[] = $update; });
            try {
                $client->streamingRequest($url, ['contents' => []], 5, 1);
                self::fail('A thought-only stream is not a completed answer.');
            } catch (Exception $error) {
                self::assertStringContainsString('Operation too slow', $error->getMessage());
            }
            self::assertNotEmpty($progress);
            $attempts = $diagnostics->getAttempts();
            self::assertCount(1, $attempts);
            self::assertSame('transport_error', $attempts[0]['status']);
        });
    }
    public function testCompletedAnswerSurvivesAStallAfterTheFinalChunk(): void {
        $this->withStalledStream('complete', function (string $url): void {
            $diagnostics = new GeminiRequestDiagnostics();
            $response = $this->client($diagnostics)->streamingRequest($url, ['contents' => []], 5, 1);
            self::assertSame('Fixture completed answer', $response['candidates'][0]['content']['parts'][0]['text']);
            self::assertSame('STOP', $response['candidates'][0]['finishReason']);
            $attempts = $diagnostics->getAttempts();
            self::assertCount(1, $attempts);
            self::assertSame('timeout_recovered', $attempts[0]['status']);
        });
    }
}
