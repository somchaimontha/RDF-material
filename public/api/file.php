<?php
// Serves an uploaded image/receipt from storage/uploads (outside the web
// root). Public on purpose, like the old "anyone with the link" Drive files:
// names carry a random suffix so they can't be guessed.
declare(strict_types=1);
require __DIR__ . '/../../app/bootstrap.php';

$name = (string)($_GET['f'] ?? '');
if (!preg_match('/^[A-Za-z0-9._-]{1,200}$/', $name) || strpos($name, '..') !== false) {
    http_response_code(404);
    exit;
}
$path = UPLOAD_DIR . '/' . $name;
if (!is_file($path)) {
    http_response_code(404);
    exit;
}
$types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'pdf' => 'application/pdf'];
$ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
if (!isset($types[$ext])) {
    http_response_code(404);
    exit;
}
header('Content-Type: ' . $types[$ext]);
header('Content-Length: ' . filesize($path));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=31536000, immutable');
header('Content-Disposition: inline; filename="' . $name . '"');
readfile($path);
