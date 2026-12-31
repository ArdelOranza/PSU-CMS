<?php
// Shared HTTP, security, config, and validation helpers for the plain-PHP API.

function send_json($data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data);
    exit;
}

function api_is_https(array $config): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if (!empty($config['trust_proxy_headers'])) {
        $proto = strtolower(trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
        if ($proto === 'https') {
            return true;
        }
    }
    return false;
}

function api_client_ip(array $config): string
{
    if (!empty($config['trust_proxy_headers']) && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $first = trim(explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
        if (filter_var($first, FILTER_VALIDATE_IP)) {
            return $first;
        }
    }
    $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    return filter_var($remote, FILTER_VALIDATE_IP) ? $remote : '';
}

function api_base_url(): string
{
    global $config;
    $cfg = is_array($config ?? null) ? $config : [];

    $configured = trim((string) ($cfg['base_url'] ?? ''));
    if ($configured !== '' && preg_match('#^https?://[^\s<>"]+$#i', $configured)) {
        return rtrim($configured, '/') . '/api/';
    }

    $scheme = api_is_https($cfg) ? 'https' : 'http';
    $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $allowedHosts = is_array($cfg['allowed_hosts'] ?? null)
        ? array_map('strtolower', $cfg['allowed_hosts'])
        : [];

    $validHost = preg_match('/^(?:[a-z0-9-]+(?:\.[a-z0-9-]+)*|\[[0-9a-f:]+\])(?::[0-9]{1,5})?$/i', $host) === 1;
    if (!$validHost) {
        $host = '127.0.0.1';
    } elseif ($allowedHosts && !in_array(strtolower($host), $allowedHosts, true)) {
        $host = $allowedHosts[0];
    }

    return $scheme . '://' . $host . '/api/';
}

function require_role(array $user, array $allowed): void
{
    if (!in_array($user['role'] ?? '', $allowed, true)) {
        send_json(['message' => 'You do not have permission for this action.'], 403);
    }
}

function valid_date(string $date): bool
{
    $d = DateTime::createFromFormat('Y-m-d', $date);
    return $d && $d->format('Y-m-d') === $date;
}
