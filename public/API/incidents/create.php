<?php
declare(strict_types=1);

/**
 * MDRRMO Emergency Reporting API
 * POST /API/incidents/create.php
 *
 * Accepts multipart FormData or JSON and inserts an incident into
 * public.emergency_incidents using the PostgreSQL connection helper.
 */

header('Content-Type: application/json; charset=utf-8');

$allowedOrigins = [
    'https://mdrrmo-constituents-h3jn.hatchable.site',
    'https://mdrrmo-command-onn6.hatchable.site',
    'https://mdrrmo-constituents-portal.onrender.com',
    'http://localhost',
    'http://127.0.0.1',
];

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Max-Age: 86400');

function respond(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST, OPTIONS');
    respond(405, [
        'success' => false,
        'message' => 'Use POST to submit an emergency report.',
    ]);
}

if ($origin !== '' && !in_array($origin, $allowedOrigins, true)) {
    respond(403, [
        'success' => false,
        'message' => 'This website is not allowed to submit reports.',
    ]);
}

try {
    // In the Render Docker image, public/ is copied to /var/www/html
    // and src/ is copied to /var/www/src.
    require_once __DIR__ . '/../../../src/db_connection.php';

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException('Database connection helper was not loaded.');
    }

    $contentType = strtolower($_SERVER['CONTENT_TYPE'] ?? '');
    if (str_contains($contentType, 'application/json')) {
        $rawBody = file_get_contents('php://input');
        $payload = json_decode($rawBody ?: '', true);
        if (!is_array($payload)) {
            respond(400, [
                'success' => false,
                'message' => 'The request body must contain valid JSON.',
            ]);
        }
    } else {
        // Standard browser FormData / multipart submission.
        $payload = $_POST;
    }

    $emergencyType = trim((string)($payload['emergency_type'] ?? ''));
    $description = trim((string)($payload['description'] ?? ''));
    $personsRaw = $payload['persons_affected'] ?? null;
    $latitudeRaw = $payload['latitude'] ?? null;
    $longitudeRaw = $payload['longitude'] ?? null;
    $accuracyRaw = $payload['gps_accuracy'] ?? null;

    $allowedTypes = [
        'Flood',
        'Fire',
        'Landslide',
        'Road Accident',
        'Medical Emergency',
        'Storm/Typhoon',
        'Earthquake',
        'Other',
    ];

    if (!in_array($emergencyType, $allowedTypes, true)) {
        respond(422, ['success' => false, 'message' => 'Please select a valid emergency type.']);
    }
    if ($description === '') {
        respond(422, ['success' => false, 'message' => 'Please describe the emergency.']);
    }
    if (strlen($description) > 5000) {
        respond(422, ['success' => false, 'message' => 'The description must not exceed 5000 characters.']);
    }
    if (
        $personsRaw === null ||
        filter_var($personsRaw, FILTER_VALIDATE_INT) === false ||
        (int)$personsRaw < 0
    ) {
        respond(422, ['success' => false, 'message' => 'Enter a valid number of persons affected.']);
    }
    if (!is_numeric($latitudeRaw) || !is_numeric($longitudeRaw)) {
        respond(422, ['success' => false, 'message' => 'Valid GPS latitude and longitude are required.']);
    }

    $latitude = (float)$latitudeRaw;
    $longitude = (float)$longitudeRaw;
    $personsAffected = (int)$personsRaw;

    if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
        respond(422, ['success' => false, 'message' => 'GPS coordinates are outside the valid range.']);
    }

    $accuracy = null;
    if ($accuracyRaw !== null && $accuracyRaw !== '') {
        if (!is_numeric($accuracyRaw) || (float)$accuracyRaw < 0) {
            respond(422, ['success' => false, 'message' => 'GPS accuracy must be a non-negative number.']);
        }
        $accuracy = (float)$accuracyRaw;
    }

    // Do not silently discard an attached photo. Persistent photo storage
    // must be configured before accepting photo uploads.
    if (isset($_FILES['photo']) && (int)($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        respond(422, [
            'success' => false,
            'message' => 'Photo storage is not configured yet. Please submit the report without a photo.',
        ]);
    }

    $pdo = getDatabaseConnection();

    $sql = "
        INSERT INTO public.emergency_incidents (
            emergency_type,
            latitude,
            longitude,
            gps_accuracy,
            geom,
            description,
            persons_affected,
            status,
            reported_at,
            updated_at
        )
        VALUES (
            :emergency_type,
            :latitude,
            :longitude,
            :gps_accuracy,
            ST_SetSRID(ST_MakePoint(:geom_longitude, :geom_latitude), 4326),
            :description,
            :persons_affected,
            'reported',
            CURRENT_TIMESTAMP,
            CURRENT_TIMESTAMP
        )
        RETURNING incident_id, reported_at
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':emergency_type' => $emergencyType,
        ':latitude' => $latitude,
        ':longitude' => $longitude,
        ':gps_accuracy' => $accuracy,
        ':geom_longitude' => $longitude,
        ':geom_latitude' => $latitude,
        ':description' => $description,
        ':persons_affected' => $personsAffected,
    ]);

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$incident) {
        throw new RuntimeException('The database did not return the inserted incident.');
    }

    respond(201, [
        'success' => true,
        'message' => 'Emergency report submitted successfully.',
        'incident_id' => (int)$incident['incident_id'],
        'reported_at' => $incident['reported_at'],
    ]);
} catch (Throwable $e) {
    error_log('MDRRMO create incident API error: ' . get_class($e) . ': ' . $e->getMessage());

    respond(500, [
        'success' => false,
        'message' => 'Unable to save the emergency report. Check the Render server logs.',
    ]);
}
