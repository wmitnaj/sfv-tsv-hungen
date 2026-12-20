<?php
declare(strict_types=1);

function sfv_json(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function sfv_error(string $message, int $status = 400): never
{
    sfv_json(['error' => $message], $status);
}
