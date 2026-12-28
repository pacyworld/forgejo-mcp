<?php
// Loopback Forgejo fixture for LogSafetyTest: every request fails with a
// JSON error message echoing a fake credential in upstream text.
http_response_code(403);
header('Content-Type: application/json');
echo json_encode([
	'message' => 'fixture upstream message: token qa-fake-auth-sentinel',
	'url' => 'http://127.0.0.1/api/swagger',
]);
