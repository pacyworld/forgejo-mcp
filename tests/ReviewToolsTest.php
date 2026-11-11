<?php

use PHPUnit\Framework\TestCase;
use Forgejo\InstanceManager;

require_once APPLICATION_ROOT . 'tools/ReviewTools.php';

/**
 * pull_review comment surface (#14 single-comment get/delete, #15 answers
 * on an existing review incl. reply_to).
 */
class ReviewToolsTest extends TestCase
{
	/**
	 * Build tools whose HTTP transport records requests and answers from a
	 * queue of canned responses (default 200/'[]').
	 */
	private function makeTools(?array &$requests, array $responses = []): ReviewTools
	{
		$requests = [];
		$httpClient = function ($method, $url, $headers, $body) use (&$requests, &$responses) {
			$requests[] = [
				'method' => strtoupper($method),
				'path' => parse_url($url, PHP_URL_PATH),
				'body' => $body,
			];
			return array_shift($responses) ?? ['code' => 200, 'body' => '[]'];
		};
		$manager = new InstanceManager([
			'test' => [
				'url' => 'https://forgejo.example.com',
				'users' => ['me' => ['token' => 'abc']],
			],
		], 'test', 'me', $httpClient);
		return new ReviewTools($manager);
	}

	public function testGetCommentHitsSingleCommentRoute(): void
	{
		$tools = $this->makeTools($requests, [['code' => 200, 'body' => '{"id":42,"path":"a.php","position":7}']]);
		$result = $tools->pull_review('get_comment', 'o', 'r', 5, 11, 42, null, null, null, null, null, null, null, null, 'test', 'me');
		$this->assertSame('/api/v1/repos/o/r/pulls/5/reviews/11/comments/42', $requests[0]['path']);
		$this->assertSame(42, $result['id']);
	}

	public function testDeleteCommentDeletesSingleComment(): void
	{
		$tools = $this->makeTools($requests, [['code' => 204, 'body' => '']]);
		$tools->pull_review('delete_comment', 'o', 'r', 5, 11, 42, null, null, null, null, null, null, null, null, 'test', 'me');
		$this->assertSame('DELETE', $requests[0]['method']);
		$this->assertSame('/api/v1/repos/o/r/pulls/5/reviews/11/comments/42', $requests[0]['path']);
	}

	public function testCommentPostsEachEntryToTheExistingReview(): void
	{
		$tools = $this->makeTools($requests, [
			['code' => 200, 'body' => '{"id":100,"path":"a.php"}'],
			['code' => 200, 'body' => '{"id":101,"path":"b.php"}'],
		]);
		$result = $tools->pull_review('comment', 'o', 'r', 5, 11, null, null, null, [
			['path' => 'a.php', 'body' => 'first', 'new_position' => 7],
			['path' => 'b.php', 'body' => 'second', 'old_position' => 3],
		], null, null, null, null, null, 'test', 'me');

		$this->assertSame(2, $result['count']);
		$this->assertCount(2, $requests);
		foreach ($requests as $i => $req) {
			$this->assertSame('POST', $req['method']);
			$this->assertSame('/api/v1/repos/o/r/pulls/5/reviews/11/comments', $req['path']);
		}
		$this->assertSame(['path' => 'a.php', 'body' => 'first', 'new_position' => 7], json_decode($requests[0]['body'], true));
		$this->assertSame(['path' => 'b.php', 'body' => 'second', 'old_position' => 3], json_decode($requests[1]['body'], true));
	}

	public function testCommentWithoutPositionIsRejected(): void
	{
		$tools = $this->makeTools($requests);
		try {
			// [valid, invalid]: validation must run before the first POST,
			// so nothing reaches the wire.
			$tools->pull_review('comment', 'o', 'r', 5, 11, null, null, null, [
				['path' => 'a.php', 'body' => 'ok', 'new_position' => 3],
				['path' => 'a.php', 'body' => 'no anchor'],
			], null, null, null, null, null, 'test', 'me');
			$this->fail('expected InvalidArgumentException');
		} catch (\InvalidArgumentException $e) {
			$this->assertStringContainsString('new_position or old_position', $e->getMessage());
		}
		$this->assertCount(0, $requests);
	}

	public function testCommentMidBatchPostFailureNamesCreatedIds(): void
	{
		$tools = $this->makeTools($requests, [
			['code' => 200, 'body' => '{"id":100}'],
			['code' => 500, 'body' => '{"message":"boom"}'],
		]);
		try {
			$tools->pull_review('comment', 'o', 'r', 5, 11, null, null, null, [
				['path' => 'a.php', 'body' => 'first', 'new_position' => 1],
				['path' => 'b.php', 'body' => 'second', 'new_position' => 2],
			], null, null, null, null, null, 'test', 'me');
			$this->fail('expected RuntimeException');
		} catch (\RuntimeException $e) {
			$this->assertStringContainsString('1/2 comments already created', $e->getMessage());
			$this->assertStringContainsString('ids: 100', $e->getMessage());
			$this->assertStringContainsString('resume from comments[1]', $e->getMessage());
		}
		$this->assertCount(2, $requests);
	}

	public function testCommentPostErrorDocumentCountsAsFailure(): void
	{
		// Real transport decodes an error-status JSON body into the error
		// document instead of throwing; the shape check must flag it.
		$tools = $this->makeTools($requests, [
			['code' => 200, 'body' => '{"id":100,"path":"a.php"}'],
			['code' => 200, 'body' => '{"message":"json: cannot unmarshal string"}'],
		]);
		try {
			$tools->pull_review('comment', 'o', 'r', 5, 11, null, null, null, [
				['path' => 'a.php', 'body' => 'first', 'new_position' => 1],
				['path' => 'b.php', 'body' => 'second', 'new_position' => 2],
			], null, null, null, null, null, 'test', 'me');
			$this->fail('expected RuntimeException');
		} catch (\RuntimeException $e) {
			$this->assertStringContainsString('cannot unmarshal', $e->getMessage());
			$this->assertStringContainsString('1/2 comments already created', $e->getMessage());
			$this->assertStringContainsString('ids: 100', $e->getMessage());
		}
	}

	public function testReplyToReusesPathAndPositionAndPrefixesBody(): void
	{
		$tools = $this->makeTools($requests, [
			// GET of the referenced comment on the same review
			['code' => 200, 'body' => '{"id":42,"path":"lib/x.php","position":12,"original_position":0}'],
			// POST of the new comment
			['code' => 200, 'body' => '{"id":43}'],
		]);
		$result = $tools->pull_review('comment', 'o', 'r', 5, 11, null, null, null, [
			['reply_to' => 42, 'body' => 'fixed in 3fa2c1'],
		], null, null, null, null, null, 'test', 'me');

		$this->assertSame('GET', $requests[0]['method']);
		$this->assertSame('/api/v1/repos/o/r/pulls/5/reviews/11/comments/42', $requests[0]['path']);
		$payload = json_decode($requests[1]['body'], true);
		$this->assertSame('lib/x.php', $payload['path']);
		$this->assertSame(12, $payload['new_position']);
		$this->assertSame('Re 42. fixed in 3fa2c1', $payload['body']);
		$this->assertSame(1, $result['count']);
	}

	public function testReplyToOldSideCommentUsesOldPosition(): void
	{
		$tools = $this->makeTools($requests, [
			['code' => 200, 'body' => '{"id":42,"path":"lib/x.php","position":0,"original_position":9}'],
			['code' => 200, 'body' => '{"id":43}'],
		]);
		$tools->pull_review('comment', 'o', 'r', 5, 11, null, null, null, [
			['reply_to' => 42, 'body' => 'done'],
		], null, null, null, null, null, 'test', 'me');

		$payload = json_decode($requests[1]['body'], true);
		$this->assertSame(9, $payload['old_position']);
		$this->assertArrayNotHasKey('new_position', $payload);
	}

	public function testReplyToScansOtherReviewsWhenNotOnTarget(): void
	{
		$tools = $this->makeTools($requests, [
			['code' => 404, 'body' => '{}'],                                          // comment 42 not on review 11
			['code' => 200, 'body' => '[{"id":11},{"id":22}]'],                       // review list
			['code' => 200, 'body' => '{"id":42,"path":"c.php","position":4}'],       // found on review 22
			['code' => 200, 'body' => '{"id":43}'],                                   // POST
		]);
		$tools->pull_review('comment', 'o', 'r', 5, 11, null, null, null, [
			['reply_to' => 42, 'body' => 'ack'],
		], null, null, null, null, null, 'test', 'me');

		$this->assertSame('/api/v1/repos/o/r/pulls/5/reviews/11/comments/42', $requests[0]['path']);
		$this->assertSame('/api/v1/repos/o/r/pulls/5/reviews', $requests[1]['path']);
		$this->assertSame('/api/v1/repos/o/r/pulls/5/reviews/22/comments/42', $requests[2]['path']);
		$payload = json_decode($requests[3]['body'], true);
		$this->assertSame('c.php', $payload['path']);
		$this->assertSame(4, $payload['new_position']);
		$this->assertSame('Re 42. ack', $payload['body']);
	}

	public function testReplyToUnknownCommentFailsBeforeAnyPost(): void
	{
		$tools = $this->makeTools($requests, [
			['code' => 404, 'body' => '{}'],
			['code' => 200, 'body' => '[{"id":11}]'],
			// page 2 of the review scan falls through to the default []
		]);
		try {
			$tools->pull_review('comment', 'o', 'r', 5, 11, null, null, null, [
				['reply_to' => 99, 'body' => 'ack'],
			], null, null, null, null, null, 'test', 'me');
			$this->fail('expected InvalidArgumentException');
		} catch (\InvalidArgumentException $e) {
			$this->assertStringContainsString('not found', $e->getMessage());
		}
		$this->assertSame('GET', $requests[count($requests) - 1]['method']);
	}

	public function testReplyToEmptyBodyIsRejectedBeforeResolution(): void
	{
		$tools = $this->makeTools($requests);
		try {
			$tools->pull_review('comment', 'o', 'r', 5, 11, null, null, null, [
				['reply_to' => 42, 'body' => ''],
			], null, null, null, null, null, 'test', 'me');
			$this->fail('expected InvalidArgumentException');
		} catch (\InvalidArgumentException $e) {
			$this->assertStringContainsString("missing 'body'", $e->getMessage());
		}
		$this->assertCount(0, $requests);
	}

	public function testReplyToErrorDocumentCountsAsNotFound(): void
	{
		// Real transport decodes a 404 JSON body into the error document
		// instead of throwing; the shape check must treat it as not found.
		$tools = $this->makeTools($requests, [
			['code' => 200, 'body' => '{"message":"Not Found"}'],   // comment GET: error doc, not a comment
			['code' => 200, 'body' => '[{"id":11}]'],              // review scan, page 1
			// page 2 falls through to the default []
		]);
		try {
			$tools->pull_review('comment', 'o', 'r', 5, 11, null, null, null, [
				['reply_to' => 42, 'body' => 'ack'],
			], null, null, null, null, null, 'test', 'me');
			$this->fail('expected InvalidArgumentException');
		} catch (\InvalidArgumentException $e) {
			$this->assertStringContainsString('not found', $e->getMessage());
		}
		foreach ($requests as $req) {
			$this->assertNotSame('POST', $req['method']);
		}
	}

	public function testReplyToNonListReviewsResponseIsAnError(): void
	{
		$tools = $this->makeTools($requests, [
			['code' => 404, 'body' => '{}'],
			['code' => 200, 'body' => '{"message":"Not Found"}'],  // PR missing: error doc, not a list
		]);
		try {
			$tools->pull_review('comment', 'o', 'r', 5, 11, null, null, null, [
				['reply_to' => 42, 'body' => 'ack'],
			], null, null, null, null, null, 'test', 'me');
			$this->fail('expected InvalidArgumentException');
		} catch (\InvalidArgumentException $e) {
			$this->assertStringContainsString('could not list reviews', $e->getMessage());
		}
	}
}
