<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

try {
    // src/ is copied to /var/www/src by the Dockerfile.
    require_once __DIR__ . '/../src/db_connection.php';

    $pdo = getDatabaseConnection();
    $pdo->query('SELECT 1');

    http_response_code(200);
    echo json_encode([
        'success' => true,
        'server' => 'online',
        'database' => 'connected',
        'message' => 'Tomas Oppus MDRRMO API and PostgreSQL database are connected.',
    ], JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    error_log('MDRRMO API health check failed: ' . get_class($e) . ': ' . $e->getMessage());

    http_response_code(503);
    echo json_encode([
        'success' => false,
        'server' => 'online',
        'database' => 'unavailable',
        'message' => 'The API server is running, but the database connection is unavailable.',
    ], JSON_UNESCAPED_SLASHES);
}
