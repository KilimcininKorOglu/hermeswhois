<?php
include 'config.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $conn = db_connect();
    $conn->query('SELECT 1');
    $conn->close();
    echo json_encode(['status' => 'ok']);
} catch (mysqli_sql_exception $e) {
    error_log('Health check failed: ' . $e->getMessage());
    http_response_code(503);
    echo json_encode(['status' => 'error']);
}
