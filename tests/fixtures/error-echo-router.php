<?php
// Loopback Forgejo fixture for LogSafetyTest: every request fails with a
// JSON error message chosen by repository name, including quoted/multiline/
// UTF-8, long/truncated, and status-like messages.
$uri = $_SERVER['REQUEST_URI'] ?? '';
$messages = [
	'/repos/o/r/mirror-sync' => 'fixture upstream message: token qa-fake-auth-sentinel',
	'/repos/o/special/mirror-sync' => "fixture \"quoted\"\n日本語 qa-escaped",
	'/repos/o/long/mirror-sync' => 'fixture upstream ' . str_repeat('long text ', 30) . 'qa-long',
	'/repos/o/status/mirror-sync' => '403',
];
$message = 'unexpected path ' . $uri;
foreach ($messages as $suffix => $candidate) {
	if (str_ends_with($uri, $suffix)) {
		$message = $candidate;
		break;
	}
}
http_response_code(403);
header('Content-Type: application/json');
echo json_encode([
	'message' => $message,
	'url' => 'http://127.0.0.1/api/swagger',
]);
