<?php
/**
 * Forgejo MCP Server — Pull Request Review Tools
 *
 * Consolidated: one `pull_review` tool whose `action` selects the operation.
 *
 * @package    ForgejoMCP\Tools
 * @author     Daniel Morante
 * @copyright  2026 The Daniel Morante Company, Inc.
 * @license    BSD-2-Clause
 */

use EnchiladaMCP\McpTool;
use Forgejo\ConsolidatedToolBase;
use Forgejo\InstanceManager;

class ReviewTools extends ConsolidatedToolBase
{
	#[McpTool(
		name: 'pull_review',
		description: 'Manage pull request reviews. Actions and their required parameters: list(owner, repo, index), get(owner, repo, index, review_id), comments(owner, repo, index, review_id), create(owner, repo, index, event; optional body, comments; submits immediately), submit(owner, repo, index, review_id, event; a pending review), comment(owner, repo, index, review_id, comments; appends to an existing review instead of opening a new one), get_comment(owner, repo, index, review_id, comment_id), delete_comment(owner, repo, index, review_id, comment_id), delete(owner, repo, index, review_id), dismiss(owner, repo, index, review_id, message), request_reviewers(owner, repo, index; optional reviewers, team_reviewers), delete_requests(owner, repo, index; optional reviewers, team_reviewers). comments[] entries are {path, body, new_position|old_position}; for action=comment an entry may instead carry reply_to:<comment_id> to answer an existing comment in place (its path/position is reused and its id prefixed as "Re <id>."; Forgejo exposes no true reply route). Single-comment editing does not exist in the API (GET/DELETE only). All take owner, repo.',
		inputSchema: [
			'type' => 'object',
			'properties' => [
				'action' => ['type' => 'string', 'enum' => ['list', 'get', 'comments', 'create', 'comment', 'get_comment', 'delete_comment', 'submit', 'delete', 'dismiss', 'request_reviewers', 'delete_requests']],
				'owner' => ['type' => 'string'],
				'repo' => ['type' => 'string'],
				'index' => ['type' => 'integer', 'description' => 'Pull request number'],
				'review_id' => ['type' => 'integer'],
				'comment_id' => ['type' => 'integer', 'description' => 'Review comment id'],
				'event' => ['type' => 'string', 'description' => 'APPROVED|REQUEST_CHANGES|COMMENT'],
				'body' => ['type' => 'string'],
				'comments' => ['type' => 'array', 'description' => 'Inline comments: [{path, body, new_position|old_position}]; action=comment also accepts reply_to:<comment_id> per entry'],
				'message' => ['type' => 'string', 'description' => 'Dismissal reason'],
				'reviewers' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Usernames'],
				'team_reviewers' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Team names'],
				'page' => ['type' => 'integer'],
				'limit' => ['type' => 'integer', 'description' => 'default 20'],
				'instance' => ['type' => 'string'],
				'user' => ['type' => 'string'],
			],
			'required' => ['action', 'instance', 'user'],
		],
		renamedFrom: [
			'list_pull_reviews' => 'pull_review action=list',
			'get_pull_review' => 'pull_review action=get',
			'list_pull_review_comments' => 'pull_review action=comments',
			'create_pull_review' => 'pull_review action=create',
			'submit_pull_review' => 'pull_review action=submit',
			'delete_pull_review' => 'pull_review action=delete',
			'dismiss_pull_review' => 'pull_review action=dismiss',
			'create_review_requests' => 'pull_review action=request_reviewers',
			'delete_review_requests' => 'pull_review action=delete_requests',
		]
	)]
	public function pull_review(string $action, ?string $owner = null, ?string $repo = null, ?int $index = null, ?int $review_id = null, ?int $comment_id = null, ?string $event = null, ?string $body = null, ?array $comments = null, ?string $message = null, ?array $reviewers = null, ?array $team_reviewers = null, ?int $page = null, ?int $limit = null, string $instance = '', string $user = ''): mixed
	{
		return $this->dispatch('pull_review', $action, get_defined_vars(), [
			'list' => ['handler' => [$this, 'list_pull_reviews'], 'required' => ['owner', 'repo', 'index'], 'args' => ['owner', 'repo', 'index', 'page', 'limit', 'instance', 'user']],
			'get' => ['handler' => [$this, 'get_pull_review'], 'required' => ['owner', 'repo', 'index', 'review_id'], 'args' => ['owner', 'repo', 'index', 'review_id', 'instance', 'user']],
			'comments' => ['handler' => [$this, 'list_pull_review_comments'], 'required' => ['owner', 'repo', 'index', 'review_id'], 'args' => ['owner', 'repo', 'index', 'review_id', 'instance', 'user']],
			'create' => ['handler' => [$this, 'create_pull_review'], 'required' => ['owner', 'repo', 'index', 'event'], 'args' => ['owner', 'repo', 'index', 'event', 'body', 'comments', 'instance', 'user']],
			'comment' => ['handler' => [$this, 'create_review_comments'], 'required' => ['owner', 'repo', 'index', 'review_id', 'comments'], 'args' => ['owner', 'repo', 'index', 'review_id', 'comments', 'instance', 'user']],
			'get_comment' => ['handler' => [$this, 'get_review_comment'], 'required' => ['owner', 'repo', 'index', 'review_id', 'comment_id'], 'args' => ['owner', 'repo', 'index', 'review_id', 'comment_id', 'instance', 'user']],
			'delete_comment' => ['handler' => [$this, 'delete_review_comment'], 'required' => ['owner', 'repo', 'index', 'review_id', 'comment_id'], 'args' => ['owner', 'repo', 'index', 'review_id', 'comment_id', 'instance', 'user']],
			'submit' => ['handler' => [$this, 'submit_pull_review'], 'required' => ['owner', 'repo', 'index', 'review_id', 'event'], 'args' => ['owner', 'repo', 'index', 'review_id', 'event', 'body', 'instance', 'user']],
			'delete' => ['handler' => [$this, 'delete_pull_review'], 'required' => ['owner', 'repo', 'index', 'review_id'], 'args' => ['owner', 'repo', 'index', 'review_id', 'instance', 'user']],
			'dismiss' => ['handler' => [$this, 'dismiss_pull_review'], 'required' => ['owner', 'repo', 'index', 'review_id', 'message'], 'args' => ['owner', 'repo', 'index', 'review_id', 'message', 'instance', 'user']],
			'request_reviewers' => ['handler' => [$this, 'create_review_requests'], 'required' => ['owner', 'repo', 'index'], 'args' => ['owner', 'repo', 'index', 'reviewers', 'team_reviewers', 'instance', 'user']],
			'delete_requests' => ['handler' => [$this, 'delete_review_requests'], 'required' => ['owner', 'repo', 'index'], 'args' => ['owner', 'repo', 'index', 'reviewers', 'team_reviewers', 'instance', 'user']],
		]);
	}

	public function list_pull_reviews(string $owner, string $repo, int $index, int $page = 1, int $limit = 20, string $instance = '', string $user = ''): array
	{
		$client = $this->manager->getClient($instance, $user);
		return $client->get("repos/{$owner}/{$repo}/pulls/{$index}/reviews", ['page' => $page, 'limit' => $limit]);
	}

	public function get_pull_review(string $owner, string $repo, int $index, int $review_id, string $instance = '', string $user = ''): array
	{
		$client = $this->manager->getClient($instance, $user);
		return $client->get("repos/{$owner}/{$repo}/pulls/{$index}/reviews/{$review_id}");
	}

	public function list_pull_review_comments(string $owner, string $repo, int $index, int $review_id, string $instance = '', string $user = ''): array
	{
		$client = $this->manager->getClient($instance, $user);
		return $client->get("repos/{$owner}/{$repo}/pulls/{$index}/reviews/{$review_id}/comments");
	}

	public function create_pull_review(string $owner, string $repo, int $index, string $event, string $body = '', ?array $comments = null, string $instance = '', string $user = ''): array
	{
		$client = $this->manager->getClient($instance, $user);
		$data = ['event' => $event];
		if (!empty($body)) $data['body'] = $body;
		if ($comments !== null) $data['comments'] = $comments;
		return $client->post("repos/{$owner}/{$repo}/pulls/{$index}/reviews", $data);
	}

	/**
	 * Append comments to an existing review (one POST per comment; the API
	 * accepts a single CreatePullReviewComment object per call).
	 *
	 * Each entry needs path, body and new_position|old_position. An entry may
	 * instead carry reply_to:<comment_id>: the referenced comment supplies
	 * path/position and its id is prefixed to the body as "Re <id>.", the
	 * closest available substitute for a reply route Forgejo does not have.
	 */
	public function create_review_comments(string $owner, string $repo, int $index, int $review_id, array $comments, string $instance = '', string $user = ''): array
	{
		$client = $this->manager->getClient($instance, $user);

		// Resolve and validate every entry before the first POST so a bad
		// entry cannot leave a partial batch on the review.
		$resolved = [];
		foreach ($comments as $i => $comment) {
			if (!is_array($comment)) {
				throw new \InvalidArgumentException("pull_review action 'comment': comments[{$i}] must be an object");
			}
			if (!empty($comment['reply_to'])) {
				if (empty($comment['body'])) {
					throw new \InvalidArgumentException("pull_review action 'comment': comments[{$i}] missing 'body'");
				}
				$comment = $this->resolveReplyTo($client, $owner, $repo, $index, $review_id, $comment);
			}
			foreach (['path', 'body'] as $field) {
				if (empty($comment[$field])) {
					throw new \InvalidArgumentException("pull_review action 'comment': comments[{$i}] missing '{$field}'");
				}
			}
			if (empty($comment['new_position']) && empty($comment['old_position'])) {
				throw new \InvalidArgumentException("pull_review action 'comment': comments[{$i}] needs new_position or old_position");
			}
			$resolved[] = $comment;
		}

		// One POST per entry cannot be atomic; on failure, name what already
		// landed so a retry resumes instead of duplicating.
		$created = [];
		foreach ($resolved as $i => $comment) {
			try {
				$result = $client->post("repos/{$owner}/{$repo}/pulls/{$index}/reviews/{$review_id}/comments", $comment);
			} catch (\Throwable $e) {
				throw $this->commentBatchFailure($e, $created, $resolved, $i);
			}
			if (!isset($result['id'])) {
				// An API error with a decodable body arrives as the error
				// document ({message,...}), not an exception — the same
				// quirk as the reply_to GET. A created comment always
				// carries its id; anything else is a failure.
				$detail = is_array($result) && isset($result['message'])
					? (string)$result['message']
					: 'unexpected response';
				throw $this->commentBatchFailure(new \RuntimeException($detail), $created, $resolved, $i);
			}
			$created[] = $result;
		}
		return ['created' => $created, 'count' => count($created)];
	}

	/**
	 * Failure at batch entry $i: report how many comments already landed so
	 * a retry resumes instead of duplicating them.
	 */
	private function commentBatchFailure(\Throwable $e, array $created, array $resolved, int $i): \RuntimeException
	{
		$ids = array_values(array_filter(array_map(fn($c) => $c['id'] ?? null, $created)));
		$progress = count($created) . '/' . count($resolved) . ' comments already created'
			. ($ids !== [] ? ' (ids: ' . implode(',', $ids) . ')' : '');
		$timeoutNote = $e instanceof \Forgejo\TimeoutException
			? ' The timed-out request may still have completed server-side.'
			: '';
		return new \RuntimeException(
			"pull_review action 'comment': comments[{$i}] POST failed: {$e->getMessage()}."
			. "{$timeoutNote} {$progress}. Do not retry the whole batch; verify, then resume from comments[{$i}].",
			0, $e
		);
	}

	public function get_review_comment(string $owner, string $repo, int $index, int $review_id, int $comment_id, string $instance = '', string $user = ''): array
	{
		$client = $this->manager->getClient($instance, $user);
		return $client->get("repos/{$owner}/{$repo}/pulls/{$index}/reviews/{$review_id}/comments/{$comment_id}");
	}

	public function delete_review_comment(string $owner, string $repo, int $index, int $review_id, int $comment_id, string $instance = '', string $user = ''): array
	{
		$client = $this->manager->getClient($instance, $user);
		return $client->delete("repos/{$owner}/{$repo}/pulls/{$index}/reviews/{$review_id}/comments/{$comment_id}");
	}

	/**
	 * Resolve a reply_to entry: fetch the referenced comment, reuse its path
	 * and position, and prefix the body with the canonical "Re <id>."
	 * reference. Comments usually live on the review being answered; when the
	 * id is not there the PR's other reviews are scanned.
	 */
	private function resolveReplyTo(\Forgejo\Client $client, string $owner, string $repo, int $index, int $review_id, array $comment): array
	{
		$replyTo = (int)$comment['reply_to'];
		unset($comment['reply_to']);

		$ref = $this->findReviewComment($client, $owner, $repo, $index, $review_id, $replyTo);

		$comment['path'] ??= $ref['path'] ?? null;
		if (empty($comment['new_position']) && empty($comment['old_position'])) {
			if (!empty($ref['position'])) {
				$comment['new_position'] = $ref['position'];
			} elseif (!empty($ref['original_position'])) {
				$comment['old_position'] = $ref['original_position'];
			}
		}
		$comment['body'] = "Re {$replyTo}. " . ($comment['body'] ?? '');
		return $comment;
	}

	/**
	 * Fetch a single review comment by id, trying the given review first and
	 * then every other review on the pull request (the only comment route is
	 * review-scoped).
	 */
	private function findReviewComment(\Forgejo\Client $client, string $owner, string $repo, int $index, int $review_id, int $comment_id): array
	{
		$fetch = function (int $rid) use ($client, $owner, $repo, $index, $comment_id): ?array {
			try {
				$hit = $client->get("repos/{$owner}/{$repo}/pulls/{$index}/reviews/{$rid}/comments/{$comment_id}");
			} catch (\Forgejo\ClientException $e) {
				if ($e->getCode() !== 404) {
					throw $e;
				}
				return null;
			}
			// A 404 with a decodable JSON body arrives as the error document,
			// not an exception; check the shape, not just for an exception.
			return (isset($hit['id'], $hit['path'])) ? $hit : null;
		};

		if (($hit = $fetch($review_id)) !== null) {
			return $hit;
		}

		// Scan until an empty page: a server-side response cap below the
		// requested limit must not truncate the traversal.
		$page = 0;
		$scanned = 0;
		do {
			$page++;
			if ($page > 20) {
				throw new \InvalidArgumentException("pull_review action 'comment': reply_to comment {$comment_id} not found after scanning {$scanned} reviews (20-page cap)");
			}
			$reviews = $client->get("repos/{$owner}/{$repo}/pulls/{$index}/reviews", ['page' => $page, 'limit' => 50]);
			if (!array_is_list($reviews)) {
				throw new \InvalidArgumentException("pull_review action 'comment': could not list reviews for pull {$index} (does the PR exist?)");
			}
			$scanned += count($reviews);
			foreach ($reviews as $review) {
				$rid = is_array($review) ? (int)($review['id'] ?? 0) : 0;
				if ($rid === 0 || $rid === $review_id) {
					continue;
				}
				if (($hit = $fetch($rid)) !== null) {
					return $hit;
				}
			}
		} while ($reviews !== []);

		throw new \InvalidArgumentException("pull_review action 'comment': reply_to comment {$comment_id} not found on any review of pull {$index}");
	}

	public function submit_pull_review(string $owner, string $repo, int $index, int $review_id, string $event, string $body = '', string $instance = '', string $user = ''): array
	{
		$client = $this->manager->getClient($instance, $user);
		$data = ['event' => $event];
		if (!empty($body)) $data['body'] = $body;
		return $client->post("repos/{$owner}/{$repo}/pulls/{$index}/reviews/{$review_id}", $data);
	}

	public function delete_pull_review(string $owner, string $repo, int $index, int $review_id, string $instance = '', string $user = ''): array
	{
		$client = $this->manager->getClient($instance, $user);
		return $client->delete("repos/{$owner}/{$repo}/pulls/{$index}/reviews/{$review_id}");
	}

	public function dismiss_pull_review(string $owner, string $repo, int $index, int $review_id, string $message, string $instance = '', string $user = ''): array
	{
		$client = $this->manager->getClient($instance, $user);
		return $client->post("repos/{$owner}/{$repo}/pulls/{$index}/reviews/{$review_id}/dismissals", ['message' => $message]);
	}

	public function create_review_requests(string $owner, string $repo, int $index, ?array $reviewers = null, ?array $team_reviewers = null, string $instance = '', string $user = ''): array
	{
		$client = $this->manager->getClient($instance, $user);
		$data = [];
		if ($reviewers !== null) $data['reviewers'] = $reviewers;
		if ($team_reviewers !== null) $data['team_reviewers'] = $team_reviewers;
		return $client->post("repos/{$owner}/{$repo}/pulls/{$index}/requested_reviewers", $data);
	}

	public function delete_review_requests(string $owner, string $repo, int $index, ?array $reviewers = null, ?array $team_reviewers = null, string $instance = '', string $user = ''): array
	{
		$client = $this->manager->getClient($instance, $user);
		$data = [];
		if ($reviewers !== null) $data['reviewers'] = $reviewers;
		if ($team_reviewers !== null) $data['team_reviewers'] = $team_reviewers;
		return $client->delete("repos/{$owner}/{$repo}/pulls/{$index}/requested_reviewers?" . http_build_query($data));
	}
}
