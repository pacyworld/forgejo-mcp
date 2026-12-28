<?php
/**
 * Forgejo MCP Server — Redacting Logger
 *
 * Application logger that keeps upstream error text out of diagnostic logs.
 * Forgejo API errors are passed through verbatim to the MCP caller, so the
 * same text can reach protocol log lines (tool-failure summaries and
 * outgoing response previews). Client registers those messages here; any
 * matching text, including truncated previews, is replaced before writing.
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
	private const MIN_PARTIAL_PREFIX = 8;
	private const MAX_NEEDLE_BYTES = 512;

	/** @var array<string,bool> Sensitive needles (raw and JSON-escaped forms) */
	private array $sensitive = [];

	/**
	 * Register upstream text that must not appear in diagnostic logs.
	 */
	public function addSensitive(string $text): void
	{
		if ($text === '') {
			return;
		}
		$text = substr($text, 0, self::MAX_NEEDLE_BYTES);
		$this->sensitive[$text] = true;

		$escaped = json_encode($text, JSON_UNESCAPED_SLASHES);
		if (is_string($escaped) && strlen($escaped) >= 2) {
			$inner = substr($escaped, 1, -1);
			if ($inner !== '') {
				$this->sensitive[$inner] = true;
			}
		}
	}

	public function debug(string $message): void
	{
		parent::debug($this->redact($message));
	}

	public function info(string $message): void
	{
		parent::info($this->redact($message));
	}

	public function error(string $message): void
	{
		parent::error($this->redact($message));
	}

	public function __invoke(string $message): void
	{
		$this->debug($message);
	}

	private function redact(string $message): string
	{
		$needles = array_keys($this->sensitive);
		usort($needles, fn(string $a, string $b): int => strlen($b) <=> strlen($a));
		foreach ($needles as $needle) {
			$message = self::redactNeedle($message, $needle);
		}
		return $message;
	}

	/**
	 * Replace full needle occurrences and any visible truncated prefix
	 * (previews are cut at 200 bytes, possibly mid-message).
	 */
	private static function redactNeedle(string $message, string $needle): string
	{
		$needleLen = strlen($needle);
		if ($needleLen === 0) {
			return $message;
		}

		$message = str_replace($needle, self::REDACTED, $message);

		$minPartial = min($needleLen, self::MIN_PARTIAL_PREFIX);
		if ($needleLen <= $minPartial) {
			return $message;
		}

		while (true) {
			$max = min($needleLen - 1, strlen($message));
			$replaced = false;
			for ($n = $max; $n >= $minPartial; $n--) {
				$prefix = substr($needle, 0, $n);
				$pos = strpos($message, $prefix);
				if ($pos !== false) {
					$message = substr($message, 0, $pos) . self::REDACTED . substr($message, $pos + $n);
					$replaced = true;
					break;
				}
			}
			if (!$replaced) {
				break;
			}
		}

		return $message;
	}
}
