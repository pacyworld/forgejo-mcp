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

	public function testRegisteredTextIsRedactedOnAllLevels(): void
	{
		$logger = new RedactingLogger($this->logFile, RedactingLogger::LEVEL_DEBUG, false, 'test');
		$logger->addSensitive('upstream says token secret-123');

		$logger->debug('debug upstream says token secret-123');
		$logger->info('info upstream says token secret-123');
		$logger->error('error upstream says token secret-123');
		$logger('invoke upstream says token secret-123');

		$log = file_get_contents($this->logFile);
		$this->assertStringNotContainsString('secret-123', $log);
		$this->assertStringNotContainsString('upstream says', $log);
		$this->assertSame(4, substr_count($log, '[redacted]'));
	}

	public function testUnrelatedMessagesPassThrough(): void
	{
		$logger = new RedactingLogger($this->logFile, RedactingLogger::LEVEL_DEBUG, false, 'test');
		$logger->addSensitive('some upstream failure');

		$logger->debug('HTTP GET https://example.com/api/v1/user -> 200');

		$log = file_get_contents($this->logFile);
		$this->assertStringContainsString('HTTP GET https://example.com/api/v1/user -> 200', $log);
	}

	public function testTruncatedPrefixIsRedacted(): void
	{
		$logger = new RedactingLogger($this->logFile, RedactingLogger::LEVEL_DEBUG, false, 'test');
		$message = str_repeat('long upstream message ', 20);
		$logger->addSensitive($message);

		// Simulate a log preview truncated mid-message.
		$preview = substr($message, 0, 120);
		$logger->debug('preview: ' . $preview . '...');

		$log = file_get_contents($this->logFile);
		$this->assertStringNotContainsString('long upstream message', $log);
		$this->assertStringContainsString('[redacted]', $log);
	}

	public function testJsonEscapedFormIsRedacted(): void
	{
		$logger = new RedactingLogger($this->logFile, RedactingLogger::LEVEL_DEBUG, false, 'test');
		$message = "upstream \"quoted\" token: secret-xyz";
		$logger->addSensitive($message);

		$json = json_encode(['result' => ['content' => [['text' => $message]], 'isError' => true]], JSON_UNESCAPED_SLASHES);
		$logger->debug('Sending (len=' . strlen($json) . '): ' . Logger::truncate($json));

		$log = file_get_contents($this->logFile);
		$this->assertStringNotContainsString('secret-xyz', $log);
		$this->assertStringContainsString('[redacted]', $log);
	}
}
