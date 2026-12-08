<?php
declare(strict_types=1);

/**
 * Authorized Command Center photo retrieval.
 * GET /api/incidents/photo.php?incident_id=123
 */
$expectedApiKey = trim((string) getenv('COMMAND_CENTER_API_KEY'));
$providedApiKey = $_SERVER['HTTP_AUTHORIZATION']
    ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
    ?? '';

if ($providedApiKey === '' && function_exists('getallheaders')) {
    foreach (getallheaders() as $name => $value) {
        if (strtolower($name) === 'authorization') {
            $providedApiKey = $value;
            break;
        }
    }
}
if (preg_match('/^Bearer\s+(.+)$/i', trim($providedApiKey), $matches)) {
    $providedApiKey = trim($matches[1]);
}
if ($expectedApiKey === '' || $providedApiKey === '' || !hash_equals($expectedApiKey, $providedApiKey)) {
    http_response_code(401);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'Unauthorized.']);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit;
}
$id = filter_input(INPUT_GET, 'incident_id', FILTER_VALIDATE_INT);
if (!$id || $id < 1) {
    http_response_code(400);
    exit;
}
try {
    require_once __DIR__ . '/../../../src/db_connection.php';
    $pdo = getDatabaseConnection();
    $pdo->exec("ALTER TABLE public.emergency_incidents
        ADD COLUMN IF NOT EXISTS photo_data BYTEA,
        ADD COLUMN IF NOT EXISTS photo_mime_type VARCHAR(100),
        ADD COLUMN IF NOT EXISTS photo_size_bytes INTEGER");
    $stmt = $pdo->prepare('SELECT photo_data, photo_mime_type FROM public.emergency_incidents WHERE incident_id = :id');
    $stmt->execute(['id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || $row['photo_data'] === null) {
        http_response_code(404);
        exit;
    }
    $bytes = $row['photo_data'];
    if (is_resource($bytes)) {
        $bytes = stream_get_contents($bytes);
    }
    if (!is_string($bytes) || $bytes === '') {
        http_response_code(404);
        exit;
    }
    // PDO_PGSQL may return BYTEA in PostgreSQL hex format.
    if (str_starts_with($bytes, '\\x')) {
        $decoded = hex2bin(substr($bytes, 2));
        if ($decoded !== false) $bytes = $decoded;
    }
    $mime = (string) ($row['photo_mime_type'] ?? '');
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        http_response_code(415);
        exit;
    }
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . strlen($bytes));
    header('Content-Disposition: inline; filename="incident-' . $id . '"');
    header('Cache-Control: private, no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');
    echo $bytes;
} catch (Throwable $e) {
    error_log('MDRRMO photo retrieval error: ' . $e->getMessage());
    http_response_code(500);
}
