<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');

$allowedOrigins = [
    'https://mdrrmo-command-onn6.hatchable.site',
    'http://localhost',
    'http://127.0.0.1',
];
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
header('Access-Control-Max-Age: 86400');

function reply(int $code, array $body): never {
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST, OPTIONS');
    reply(405, ['success' => false, 'message' => 'Use POST.']);
}
$expected = getenv('COMMAND_CENTER_API_KEY') ?: '';
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
$provided = preg_match('/^Bearer\s+(.+)$/i', $auth, $m) ? trim($m[1]) : '';
if ($expected === '') reply(503, ['success' => false, 'message' => 'Command Center API key is not configured.']);
if ($provided === '' || !hash_equals($expected, $provided)) reply(401, ['success' => false, 'message' => 'Unauthorized.']);

$payload = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($payload)) reply(400, ['success' => false, 'message' => 'A JSON request body is required.']);
$id = filter_var($payload['incident_id'] ?? null, FILTER_VALIDATE_INT);
$status = strtolower(trim((string)($payload['status'] ?? '')));
if ($id === false || $id < 1 || !in_array($status, ['reported', 'ongoing', 'resolved'], true)) {
    reply(422, ['success' => false, 'message' => 'A valid incident ID and status are required.']);
}
try {
    require_once __DIR__ . '/../../../src/db_connection.php';
    $pdo = getDatabaseConnection();
    $stmt = $pdo->prepare("
        UPDATE public.emergency_incidents
        SET status = :status, updated_at = CURRENT_TIMESTAMP
        WHERE incident_id = :incident_id
        RETURNING incident_id, emergency_type, persons_affected, latitude, longitude,
                  status, reported_at, updated_at
    ");
    $stmt->execute([':status' => $status, ':incident_id' => $id]);
    $incident = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$incident) reply(404, ['success' => false, 'message' => 'Incident not found.']);
    reply(200, ['success' => true, 'incident' => $incident]);
} catch (Throwable $e) {
    error_log('MDRRMO update incident status API error: ' . get_class($e) . ': ' . $e->getMessage());
    reply(500, ['success' => false, 'message' => 'Unable to update incident status.']);
}
