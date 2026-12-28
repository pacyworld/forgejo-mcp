<?php
/**
 * Forgejo MCP Server — Redacting Logger
 *
 * Application logger that suppresses upstream error text from protocol
 * diagnostic records while leaving wire replies untouched. Rules are
 * fixed and stateless, so work is bounded per log line.
 *
 * - McpServer "Error ... tool reported failure" records: keep tool/id/time
 *   metadata, drop the error detail.
 * - StdioTransport "Sending" records: keep byte length + SHA-256 digest.
 *   Drop the preview unless the record is a complete, successful JSON
 *   response.
 *
 * @package    ForgejoMCP\Forgejo
 * @author     Daniel Morante
 * @copyright  2026 The Daniel Morante Company, Inc.
 * @license    BSD-2-Clause
 */

namespace Forgejo;

class RedactingLogger extends \EnchiladaMCP\Logger
{
	private const REDACTED = '[redacted]';

	public function debug(string $message): void
	{
		parent::debug(self::redact($message));
	}

	public function info(string $message): void
	{
		parent::info(self::redact($message));
	}

	public function error(string $message): void
	{
		parent::error(self::redact($message));
	}

	public function __invoke(string $message): void
	{
		$this->debug($message);
	}

	private static function redact(string $message): string
	{
		// Error summaries from McpServer: keep the prefix through the
		// elapsed time and drop the exception/tool detail.
		if (preg_match('/^(Error .*?\d+(?:\.\d+)?ms): .*$/s', $message, $m)) {
			return $m[1] . ': ' . self::REDACTED;
		}

		// Outgoing replies from StdioTransport: keep the length/digest
		// metadata; omit previews that are errors or truncated.
		if (preg_match('/^(Sending \(len=(\d+) sha256=([0-9a-f]{64})\)): (.*)$/s', $message, $m)) {
			$len = (int)$m[2];
			$preview = $m[4];
			if (strlen($preview) !== $len) {
				return $m[1] . ': ' . self::REDACTED;
			}
			$decoded = json_decode($preview, true);
			if (!is_array($decoded)
				|| isset($decoded['error'])
				|| (($decoded['result']['isError'] ?? false) === true)
			) {
				return $m[1] . ': ' . self::REDACTED;
			}
			return $message;
		}

		return $message;
	}
}
