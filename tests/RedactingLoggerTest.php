<?php

use PHPUnit\Framework\TestCase;
use EnchiladaMCP\Logger;
use Forgejo\RedactingLogger;

class RedactingLoggerTest extends TestCase
{
	private string $logFile;

	protected function setUp(): void
	{
		$this->logFile = tempnam(sys_get_temp_dir(), 'forgejo-mcp-redacting-log-test-');
	}

	protected function tearDown(): void
	{
		if (file_exists($this->logFile)) {
			unlink($this->logFile);
		}
	}

	public function testToolFailureSummaryRedactsErrorDetail(): void
	{
		$logger = new RedactingLogger($this->logFile, RedactingLogger::LEVEL_DEBUG, false, 'test');
		$detail = "fixture \"quoted\"\n日本語 qa-escaped";
		$logger("Error tools/call 'repo' (id=2) tool reported failure after 1.2ms: {$detail}");

		$log = file_get_contents($this->logFile);
		$this->assertStringContainsString("tool reported failure after 1.2ms: [redacted]", $log);
		$this->assertStringNotContainsString('qa-escaped', $log);
		$this->assertStringNotContainsString('quoted', $log);
		$this->assertStringNotContainsString('日本語', $log);
	}

	public function testOuterExceptionSummaryRedactsErrorDetail(): void
	{
		$logger = new RedactingLogger($this->logFile, RedactingLogger::LEVEL_DEBUG, false, 'test');
		$logger->debug("Error tools/call 'repo' (id=2) 3.4ms: upstream secret");

		$log = file_get_contents($this->logFile);
		$this->assertStringContainsString("(id=2) 3.4ms: [redacted]", $log);
		$this->assertStringNotContainsString('upstream secret', $log);
	}

	public function testSelfReferentialMessageDoesNotHang(): void
	{
		$logger = new RedactingLogger($this->logFile, RedactingLogger::LEVEL_DEBUG, false, 'test');
		$logger->debug('Error tools/call (id=1) tool reported failure after 1ms: [redacted] already in upstream error');

		$log = file_get_contents($this->logFile);
		$this->assertStringContainsString('after 1ms: [redacted]', $log);
	}

	public function testOutgoingErrorResponsePreviewIsRedacted(): void
	{
		$logger = new RedactingLogger($this->logFile, RedactingLogger::LEVEL_DEBUG, false, 'test');
		$sentinel = 'qa-escaped';
		$message = "fixture \"quoted\"\n日本語 {$sentinel}";
		$json = json_encode([
			'jsonrpc' => '2.0',
			'id' => 2,
			'result' => ['content' => [['type' => 'text', 'text' => $message]], 'isError' => true],
		], JSON_UNESCAPED_SLASHES);
		$logger->debug('Sending (' . Logger::digest($json) . '): ' . Logger::truncate($json));

		$log = file_get_contents($this->logFile);
		$this->assertStringContainsString('Sending (' . Logger::digest($json) . '): [redacted]', $log);
		$this->assertStringNotContainsString($sentinel, $log);
		$this->assertStringNotContainsString('日本語', $log);
		$this->assertStringNotContainsString('quoted', $log);
	}

	public function testTruncatedOutgoingPreviewIsRedacted(): void
	{
		$logger = new RedactingLogger($this->logFile, RedactingLogger::LEVEL_DEBUG, false, 'test');
		$message = 'fixture upstream ' . str_repeat('long text ', 30) . 'qa-long';
		$json = json_encode([
			'jsonrpc' => '2.0',
			'id' => 2,
			'result' => ['content' => [['type' => 'text', 'text' => $message]], 'isError' => true],
		], JSON_UNESCAPED_SLASHES);
		$logger->debug('Sending (' . Logger::digest($json) . '): ' . Logger::truncate($json));

		$log = file_get_contents($this->logFile);
		$this->assertStringContainsString('Sending (' . Logger::digest($json) . '): [redacted]', $log);
		$this->assertStringNotContainsString('fixture upstream', $log);
		$this->assertStringNotContainsString('qa-long', $log);
	}

	public function testJsonRpcErrorResponsePreviewIsRedacted(): void
	{
		$logger = new RedactingLogger($this->logFile, RedactingLogger::LEVEL_DEBUG, false, 'test');
		$json = json_encode([
			'jsonrpc' => '2.0',
			'id' => 2,
			'error' => ['code' => -32603, 'message' => 'upstream secret'],
		], JSON_UNESCAPED_SLASHES);
		$logger->debug('Sending (' . Logger::digest($json) . '): ' . Logger::truncate($json));

		$log = file_get_contents($this->logFile);
		$this->assertStringContainsString('Sending (' . Logger::digest($json) . '): [redacted]', $log);
		$this->assertStringNotContainsString('upstream secret', $log);
	}

	public function testMalformedSendingRecordsFailClosed(): void
	{
		$logger = new RedactingLogger($this->logFile, RedactingLogger::LEVEL_DEBUG, false, 'test');
		$success = '{"jsonrpc":"2.0","id":1,"result":{"ok":true}}';
		$digest = Logger::digest($success);
		$noEnvelope = '{"ok":"qa-secret"}';
		$errorNull = '{"jsonrpc":"2.0","id":1,"result":{"content":[]},"error":null}';

		$logger->debug('Sending (bad=' . substr($digest, 4) . '): ' . $success);
		$logger->debug('Sending garbage qa-secret');
		$logger->debug('Sending (' . Logger::digest($noEnvelope) . '): ' . $noEnvelope);
		$logger->debug('Sending (' . Logger::digest($errorNull) . '): ' . $errorNull);

		$log = file_get_contents($this->logFile);
		$this->assertStringNotContainsString('"ok":true', $log);
		$this->assertStringNotContainsString('qa-secret', $log);
		$this->assertStringNotContainsString('"content":[]', $log);
		$this->assertSame(2, substr_count($log, 'Sending [redacted]'));
		$this->assertSame(2, substr_count($log, '): [redacted]'));
	}

	public function testCompleteSuccessfulOutgoingPreviewIsPreserved(): void
	{
		$logger = new RedactingLogger($this->logFile, RedactingLogger::LEVEL_DEBUG, false, 'test');
		$json = '{"jsonrpc":"2.0","id":1,"result":{"ok":true}}';
		$logger->debug('Sending (' . Logger::digest($json) . '): ' . Logger::truncate($json));

		$log = file_get_contents($this->logFile);
		$this->assertStringContainsString($json, $log);
	}

	public function testClientStatusLineIsNotAltered(): void
	{
		$logger = new RedactingLogger($this->logFile, RedactingLogger::LEVEL_DEBUG, false, 'test');
		$logger->error('HTTP POST https://example.com/api/v1/repos/o/r/mirror-sync failed after 1.2ms (HTTP 403)');
		$logger->debug('HTTP POST https://example.com/api/v1/repos/o/r/mirror-sync -> 200 in 1.2ms');

		$log = file_get_contents($this->logFile);
		$this->assertStringContainsString('(HTTP 403)', $log);
		$this->assertStringContainsString('-> 200 in 1.2ms', $log);
	}

	public function testLongStringIdIsParsedLinearlyAndPreserved(): void
	{
		$logger = new RedactingLogger($this->logFile, RedactingLogger::LEVEL_DEBUG, false, 'test');
		$id = str_repeat('1', 65536);
		$line = 'Error tools/call \'repo\' (id="' . $id . '") tool reported failure after 1.2ms: upstream secret';
		$started = microtime(true);
		$logger->debug($line);
		$elapsed = microtime(true) - $started;

		$log = file_get_contents($this->logFile);
		$this->assertLessThan(0.5, $elapsed);
		$this->assertStringContainsString('(id="' . $id . '") tool reported failure after 1.2ms: [redacted]', $log);
		$this->assertStringNotContainsString('upstream secret', $log);
	}

	public function testQuotedIdContainingMsAndIdMarkerIsPreserved(): void
	{
		$logger = new RedactingLogger($this->logFile, RedactingLogger::LEVEL_DEBUG, false, 'test');
		$id = 'client sent "at" (id=fake) 100ms: probe';
		$encodedId = json_encode($id);
		$logger->debug('Error tools/call \'repo\' (id=' . $encodedId . ') tool reported failure after 2.5ms: upstream secret');

		$log = file_get_contents($this->logFile);
		$this->assertStringContainsString('(id=' . $encodedId . ') tool reported failure after 2.5ms: [redacted]', $log);
		$this->assertStringNotContainsString('upstream secret', $log);
	}

	public function testMalformedErrorSummaryFailsClosed(): void
	{
		$logger = new RedactingLogger($this->logFile, RedactingLogger::LEVEL_DEBUG, false, 'test');
		$logger->debug('Error tools/call (id="unterminated) tool reported failure after 1ms: upstream secret');
		$logger->debug('Error bare message upstream secret');

		$log = file_get_contents($this->logFile);
		$this->assertStringNotContainsString('upstream secret', $log);
		$this->assertStringContainsString('[redacted]', $log);
	}

	public function testRedactionDoesNotDependOnPcreBudget(): void
	{
		$previous = ini_get('pcre.backtrack_limit');
		ini_set('pcre.backtrack_limit', '1');
		try {
			$logger = new RedactingLogger($this->logFile, RedactingLogger::LEVEL_DEBUG, false, 'test');
			$logger->debug('Error tools/call \'repo\' (id=2) tool reported failure after 1.2ms: upstream secret');
			$logger->debug('Sending (len=10 sha256=' . str_repeat('0', 64) . '): upstream secret');
		} finally {
			ini_set('pcre.backtrack_limit', (string)$previous);
		}

		$log = file_get_contents($this->logFile);
		$this->assertStringNotContainsString('upstream secret', $log);
	}

	public function testUnrelatedMessagesPassThrough(): void
	{
		$logger = new RedactingLogger($this->logFile, RedactingLogger::LEVEL_DEBUG, false, 'test');
		$logger->info('Server started');
		$logger->error('HTTP GET https://example.com/api/v1/user failed after 1ms (HTTP 500)');

		$log = file_get_contents($this->logFile);
		$this->assertStringContainsString('[INFO] Server started', $log);
		$this->assertStringContainsString('(HTTP 500)', $log);
	}
}
