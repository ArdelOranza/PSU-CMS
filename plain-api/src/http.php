<?php
declare(strict_types=1);

/** Send a JSON response and stop. */
function respond(array $body, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail(int $status, string $message): never
{
    respond(['message' => $message], $status);
}

/** Same shape as Laravel validation errors, which api-client.js expects. */
function invalid(array $errors): never
{
    respond(['message' => reset($errors), 'errors' => array_map(fn ($m) => [$m], $errors)], 422);
}

/** Decoded JSON request body. */
function input(): array
{
    static $data = null;
    if ($data === null) {
        $decoded = json_decode((string) file_get_contents('php://input'), true);
        $data = is_array($decoded) ? $decoded : [];
    }
    return $data;
}

/** Read a string field; non-strings count as empty. */
function field(string $name, bool $trim = true): string
{
    $value = input()[$name] ?? '';
    if (!is_string($value)) {
        return '';
    }
    return $trim ? trim($value) : $value;
}
