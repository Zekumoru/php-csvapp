<?php
declare(strict_types=1);

require __DIR__ . '/../src/Database.php';
require __DIR__ . '/../src/CSVService.php';

$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';

if ($uri === '/' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    header('Location: /upload.html', true, 302);
    exit;
}

if ($uri === '/api/upload' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_FILES['csv']) || $_FILES['csv']['error'] !== UPLOAD_ERR_OK) {
        http_response_code(400);
        echo json_encode(['error' => 'File mancante o non valido']);
        exit;
    }

    // sposta in uploads/ in modo sicuro
    $tmp = $_FILES['csv']['tmp_name'];
    $name = basename($_FILES['csv']['name']);
    $dest = __DIR__ . '/../uploads/' . uniqid('csv_', true) . '_' . $name;

    if (!move_uploaded_file($tmp, $dest)) {
        http_response_code(500);
        echo json_encode(['error' => 'Impossibile salvare il file']);
        exit;
    }

    $pdo = (new Database())->pdo();
    $table = $_POST['table'] ?? '';
    $table = CSVService::sanitizeIdentifier($table) ?: 'import_' . date('Ymd_His');

    try {
        [$created, $inserted, $finalTable, $delimiter] =
            CSVService::importCsvToMySQL($pdo, $dest, $table, null, $_POST['mode'] ?? 'autoname');
        header('Content-Type: application/json');
        echo json_encode([
            'table' => $finalTable,
            'created' => $created,
            'rows' => $inserted,
            'delimiter' => $delimiter
        ]);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    } finally {
        @unlink($dest);
    }
    exit;
}

// 404
http_response_code(404);
echo 'Not found';
