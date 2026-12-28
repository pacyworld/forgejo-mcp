<?php
/**
 * Forgejo MCP Server — Redacting Logger
 *
 * Application logger that suppresses upstream error text from protocol
 * diagnostic records while leaving wire replies untouched. Rules are
 * fixed, stateless and parsed with bounded linear work per line (no
 * regular expressions); parse failures fail closed.
 *
 * - McpServer "Error ..." records: keep method/tool/id/timing metadata,
 *   drop the error detail.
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
		if (str_starts_with($message, 'Error ')) {
			return self::redactErrorSummary($message);
		}
		if (str_starts_with($message, 'Sending ')) {
			return self::redactSending($message);
		}
		return $message;
	}

	/**
	 * McpServer error summary:
	 *   Error <method>[ '<tool>'] (id=<json>)[ tool reported failure after ]<n>ms: <detail>
	 */
	private static function redactErrorSummary(string $message): string
	{
		$markerPos = strpos($message, ' (id=');
		if ($markerPos === false) {
			return 'Error ' . self::REDACTED;
		}
		$valueStart = $markerPos + strlen(' (id=');
		$valueEnd = self::findJsonValueEnd($message, $valueStart);
		if ($valueEnd === null) {
			return 'Error ' . self::REDACTED;
		}
		if (($message[$valueEnd] ?? '') !== ')' || ($message[$valueEnd + 1] ?? '') !== ' ') {
			return 'Error ' . self::REDACTED;
		}

		$prefix = substr($message, 0, $valueEnd + 1);
		$rest = substr($message, $valueEnd + 2);
		$tailPrefix = '';
		$failureLabel = 'tool reported failure after ';
		if (str_starts_with($rest, $failureLabel)) {
			$tailPrefix = $failureLabel;
			$rest = substr($rest, strlen($failureLabel));
		}

		$length = strlen($rest);
		$p = 0;
		while ($p < $length && $rest[$p] >= '0' && $rest[$p] <= '9') {
			$p++;
		}
		if ($p === 0) {
			return $prefix . ' ' . self::REDACTED;
		}
		if ($p < $length && $rest[$p] === '.') {
			$p++;
			$fractionStart = $p;
			while ($p < $length && $rest[$p] >= '0' && $rest[$p] <= '9') {
				$p++;
			}
			if ($p === $fractionStart) {
				return $prefix . ' ' . self::REDACTED;
			}
		}
		if (substr($rest, $p, 3) !== 'ms:') {
			return $prefix . ' ' . self::REDACTED;
		}
		$elapsed = substr($rest, 0, $p);
		return $prefix . ' ' . $tailPrefix . $elapsed . 'ms: ' . self::REDACTED;
	}

	/**
	 * Return the offset just after a JSON value starting at $start, or
	 * null when the value cannot be parsed.
	 */
	private static function findJsonValueEnd(string $s, int $start): ?int
	{
		$n = strlen($s);
		if ($start >= $n) {
			return null;
		}
		$first = $s[$start];
		if ($first === '"') {
			$i = $start + 1;
			while ($i < $n) {
				if ($s[$i] === '\\') {
					$i += 2;
					continue;
				}
				if ($s[$i] === '"') {
					$end = $i + 1;
					json_decode(substr($s, $start, $end - $start));
					return json_last_error() === JSON_ERROR_NONE ? $end : null;
				}
				$i++;
			}
			return null;
		}
		if ($first === '{' || $first === '[') {
			$depth = 0;
			$inString = false;
			$escaped = false;
			for ($i = $start; $i < $n; $i++) {
				$ch = $s[$i];
				if ($inString) {
					if ($escaped) {
						$escaped = false;
					} elseif ($ch === '\\') {
						$escaped = true;
					} elseif ($ch === '"') {
						$inString = false;
					}
					continue;
				}
				if ($ch === '"') {
					$inString = true;
				} elseif ($ch === '{' || $ch === '[') {
					$depth++;
				} elseif ($ch === '}' || $ch === ']') {
					$depth--;
					if ($depth === 0) {
						$end = $i + 1;
						$expected = $first === '{' ? '}' : ']';
						if ($ch !== $expected) {
							return null;
						}
						json_decode(substr($s, $start, $end - $start));
						return json_last_error() === JSON_ERROR_NONE ? $end : null;
					}
				}
			}
			return null;
		}

		$i = $start;
		while ($i < $n && $s[$i] !== ')') {
			if (strpos(" \t\r\n", $s[$i]) !== false) {
				return null;
			}
			$i++;
		}
		if ($i === $start) {
			return null;
		}
		json_decode(substr($s, $start, $i - $start));
		return json_last_error() === JSON_ERROR_NONE ? $i : null;
	}

	/**
	 * StdioTransport outgoing record:
	 *   Sending (len=<n> sha256=<64hex>): <preview>
	 */
	private static function redactSending(string $message): string
	{
		$prefix = 'Sending (len=';
		if (!str_starts_with($message, $prefix)) {
			return 'Sending ' . self::REDACTED;
		}
		$prefixLen = strlen($prefix);
		$n = strlen($message);
		$digitsStart = $prefixLen;
		$p = $digitsStart;
		while ($p < $n && $message[$p] >= '0' && $message[$p] <= '9') {
			$p++;
		}
		if ($p === $digitsStart) {
			return 'Sending ' . self::REDACTED;
		}
		$lenRaw = substr($message, $digitsStart, $p - $digitsStart);
		$shaMarker = ' sha256=';
		if (substr($message, $p, strlen($shaMarker)) !== $shaMarker) {
			return 'Sending ' . self::REDACTED;
		}
		$hexStart = $p + strlen($shaMarker);
		if ($n < $hexStart + 64 || strspn($message, '0123456789abcdef', $hexStart, 64) !== 64) {
			return 'Sending ' . self::REDACTED;
		}
		$afterHex = $hexStart + 64;
		if (substr($message, $afterHex, 3) !== '): ') {
			return 'Sending ' . self::REDACTED;
		}
		$meta = substr($message, 0, $afterHex + 2);
		$preview = substr($message, $afterHex + 3);

		if (strlen($lenRaw) > 18 || (int)$lenRaw !== strlen($preview)) {
			return $meta . ' ' . self::REDACTED;
		}
		$decoded = json_decode($preview, true);
		$keep = is_array($decoded)
			&& ($decoded['jsonrpc'] ?? null) === '2.0'
			&& array_key_exists('id', $decoded)
			&& array_key_exists('result', $decoded)
			&& !array_key_exists('error', $decoded)
			&& is_array($decoded['result'])
			&& ($decoded['result']['isError'] ?? false) !== true;
		return $keep ? $message : $meta . ' ' . self::REDACTED;
	}
}
