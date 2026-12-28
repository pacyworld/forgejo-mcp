<?php

use PHPUnit\Framework\TestCase;
use Forgejo\ClientException;
use Forgejo\InstanceManager;

require_once APPLICATION_ROOT . 'tools/RepoTools.php';

class RepoToolsTest extends TestCase
{
	/**
	 * Build a RepoTools backed by an injected HTTP handler that answers
	 * every request with $code/$responseBody.
	 *
	 * @param array|null $requests Captured requests: [{method, path, query, body, headers}]
	 */
	private function makeTools(?array &$requests, int $code = 200, string $responseBody = '[]'): RepoTools
	{
		$requests = [];
		$httpClient = function ($method, $url, $headers, $body) use (&$requests, $code, $responseBody) {
			$requests[] = [
				'method' => strtoupper($method),
				'path' => parse_url($url, PHP_URL_PATH),
				'query' => (string)parse_url($url, PHP_URL_QUERY),
				'body' => $body,
				'headers' => $headers,
			];
			return ['code' => $code, 'body' => $responseBody];
		};
		$manager = new InstanceManager([
			'test' => [
				'url' => 'https://forgejo.example.com',
				'users' => ['me' => ['token' => 'abc']],
			],
		], 'test', 'me', $httpClient);
		return new RepoTools($manager);
	}

	public function testMirrorSyncPostsWithoutBody(): void
	{
		$tools = $this->makeTools($requests, 200, '');

		$result = $tools->repo('mirror_sync', null, null, 'o', 'r', null, null, null, null, null, null, 'test', 'me');

		$this->assertSame([], $result);
		$this->assertCount(1, $requests);
		$this->assertSame('POST', $requests[0]['method']);
		$this->assertSame('/api/v1/repos/o/r/mirror-sync', $requests[0]['path']);
		$this->assertNull($requests[0]['body']);
		foreach ($requests[0]['headers'] as $header) {
			$this->assertStringStartsNotWith('Content-Type:', $header);
		}
	}

	public function testMirrorSyncRefusesMissingOwnerOrRepo(): void
	{
		$cases = [
			['owner', null, null, ['owner', 'repo']],
			['repo', 'o', null, ['repo']],
			['owner', null, 'r', ['owner']],
		];
		foreach ($cases as [$label, $owner, $repo, $expectedMissing]) {
			$tools = $this->makeTools($requests);
			try {
				$tools->repo('mirror_sync', null, null, $owner, $repo, null, null, null, null, null, null, 'test', 'me');
				$this->fail("expected InvalidArgumentException for missing {$label}");
			} catch (\InvalidArgumentException $e) {
				$this->assertStringContainsString("action 'mirror_sync'", $e->getMessage());
				foreach ($expectedMissing as $param) {
					$this->assertStringContainsString($param, $e->getMessage());
				}
			}
			$this->assertCount(0, $requests, 'no HTTP request may be sent when required parameters are missing');
		}
	}

	public function testMirrorSyncNonMirrorErrorPassesThroughUnchanged(): void
	{
		$tools = $this->makeTools(
			$requests,
			400,
			'{"message":"Repository is not a mirror","url":"https://forgejo.example.com/api/swagger"}'
		);

		try {
			$tools->repo('mirror_sync', null, null, 'o', 'r', null, null, null, null, null, null, 'test', 'me');
			$this->fail('expected ClientException');
		} catch (ClientException $e) {
			$this->assertSame(400, $e->getCode());
			$this->assertSame('Repository is not a mirror', $e->getMessage());
		}
	}

	public function testMirrorSyncPermissionErrorPassesThroughUnchanged(): void
	{
		$tools = $this->makeTools(
			$requests,
			403,
			'{"message":"user should have a permission to write to a repo","url":"https://forgejo.example.com/api/swagger"}'
		);

		try {
			$tools->repo('mirror_sync', null, null, 'o', 'r', null, null, null, null, null, null, 'test', 'me');
			$this->fail('expected ClientException');
		} catch (ClientException $e) {
			$this->assertSame(403, $e->getCode());
			$this->assertSame('user should have a permission to write to a repo', $e->getMessage());
		}
	}
}
