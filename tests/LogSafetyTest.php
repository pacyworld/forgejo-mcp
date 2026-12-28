<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/lib/StdioProbe.php';

/**
 * Production stdio path log safety: the caller receives Forgejo's upstream
 * error verbatim while every diagnostic sink sharing the logger redacts it.
 */
class LogSafetyTest extends TestCase
{
	public function testProductionStdioLogOmitsUpstreamErrorText(): void
	{
		$sentinel = 'qa-fake-auth-sentinel';
		$cases = [
			'r' => "fixture upstream message: token {$sentinel}",
			'special' => "fixture \"quoted\"\n日本語 qa-escaped",
			'long' => 'fixture upstream ' . str_repeat('long text ', 30) . 'qa-long',
			'status' => '403',
		];

		$sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
		$this->assertIsResource($sock, "cannot reserve fixture port: {$errstr}");
		$name = stream_socket_get_name($sock, false);
		$port = (int)substr($name, strrpos($name, ':') + 1);
		fclose($sock);

		$devNull = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
		$router = __DIR__ . '/fixtures/error-echo-router.php';
		$server = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'forgejo-mcp';

		$httpProc = proc_open(
			[PHP_BINARY, '-S', "127.0.0.1:{$port}", $router],
			[0 => ['file', $devNull, 'r'], 1 => ['file', $devNull, 'a'], 2 => ['file', $devNull, 'a']],
			$httpPipes
		);
		$this->assertIsResource($httpProc);

		$configFile = tempnam(sys_get_temp_dir(), 'forgejo-mcp-logsafety-config-');
		$logFile = tempnam(sys_get_temp_dir(), 'forgejo-mcp-logsafety-log-');
		$stderrFile = tempnam(sys_get_temp_dir(), 'forgejo-mcp-logsafety-stderr-');
		$probe = null;

		try {
			$ready = false;
			for ($i = 0; $i < 100; $i++) {
				$c = @stream_socket_client("tcp://127.0.0.1:{$port}", $e, $s, 1);
				if ($c !== false) {
					fclose($c);
					$ready = true;
					break;
				}
				usleep(50000);
			}
			$this->assertTrue($ready, 'loopback fixture server did not start');

			file_put_contents($configFile, json_encode([
				'default_instance' => 'probe',
				'default_user' => 'me',
				'instances' => [
					'probe' => [
						'url' => "http://127.0.0.1:{$port}",
						'users' => ['me' => ['token' => $sentinel]],
					],
				],
			]));

			$probe = new StdioProbe($server, [
				'--config=' . $configFile,
				'--log=' . $logFile,
				'--log-level=debug',
			], $stderrFile);

			$probe->send([
				'jsonrpc' => '2.0',
				'id' => 1,
				'method' => 'initialize',
				'params' => [
					'protocolVersion' => '2025-06-18',
					'clientInfo' => ['name' => 'logsafety-test', 'version' => '1.0'],
					'capabilities' => new stdClass(),
				],
			]);
			$init = $probe->await(1, 15.0);
			$this->assertNotNull($init, 'initialize timed out: ' . @file_get_contents($stderrFile));
			$probe->send(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);

			$id = 2;
			foreach ($cases as $repo => $upstream) {
				$probe->send([
					'jsonrpc' => '2.0',
					'id' => $id,
					'method' => 'tools/call',
					'params' => [
						'name' => 'repo',
						'arguments' => [
							'action' => 'mirror_sync',
							'owner' => 'o',
							'repo' => $repo,
							'instance' => 'probe',
							'user' => 'me',
						],
					],
				]);
				$response = $probe->await($id, 20.0);
				$this->assertNotNull($response, "tools/call {$repo} timed out");
				$this->assertTrue($response['result']['isError'] ?? false, "expected isError for {$repo}");
				$this->assertSame($upstream, $response['result']['content'][0]['text'] ?? null, "caller response for {$repo}");
				$id++;
			}

			// A long valid string id must not stall the reply or bypass log
			// redaction.
			$longId = str_repeat('1', 65536);
			$started = microtime(true);
			$probe->send([
				'jsonrpc' => '2.0',
				'id' => $longId,
				'method' => 'tools/call',
				'params' => [
					'name' => 'repo',
					'arguments' => [
						'action' => 'mirror_sync',
						'owner' => 'o',
						'repo' => 'r',
						'instance' => 'probe',
						'user' => 'me',
					],
				],
			]);
			$longResponse = $probe->await($longId, 20.0);
			$longElapsed = microtime(true) - $started;
			$this->assertNotNull($longResponse, 'long-id tools/call timed out');
			$this->assertSame($cases['r'], $longResponse['result']['content'][0]['text'] ?? null);
			$this->assertLessThan(1.0, $longElapsed);

			$probe->closeStdin();
			$probe->waitForExit(5.0);

			$log = file_get_contents($logFile);
			$this->assertStringContainsString('(HTTP 403)', $log);
			$this->assertStringNotContainsString('(HTTP [redacted])', $log);
			$this->assertStringContainsString('tool reported failure', $log);
			$this->assertStringContainsString('Sending (', $log);
			$this->assertStringContainsString('[redacted]', $log);
			foreach (['qa-fake-auth-sentinel', 'qa-escaped', 'qa-long', 'quoted', '日本語', 'fixture upstream'] as $leak) {
				$this->assertStringNotContainsString($leak, $log, "log leaked {$leak}");
			}
		} finally {
			if ($probe !== null) {
				$probe->kill();
			}
			if (is_resource($httpProc)) {
				proc_terminate($httpProc);
				proc_close($httpProc);
			}
			foreach ([$configFile, $logFile, $stderrFile] as $file) {
				if ($file !== false && file_exists($file)) {
					unlink($file);
				}
			}
		}
	}
}
