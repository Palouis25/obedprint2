<?php
declare(strict_types=1);

namespace ObedPrint\Core;

final class Request
{
    public array $body = [];

    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        array $post,
        public readonly array $files,
        public readonly array $server,
        ?string $rawBody = null
    ) {
        $ct = strtolower($this->header('Content-Type') ?? '');
        if (str_contains($ct, 'application/json')) {
            $raw = $rawBody ?? (string) file_get_contents('php://input', false, null, 0, 1048577);
            if (strlen($raw) > 1048576) {
                throw new HttpException(413, 'Request body is too large.');
            }
            $decoded = $raw === '' ? [] : json_decode($raw, true);
            if (!is_array($decoded)) {
                throw new HttpException(400, 'Invalid JSON body.');
            }
            $this->body = $decoded;
        } else {
            $this->body = $post;
        }
    }

    public static function fromGlobals(): self
    {
        $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        $decoded = rawurldecode($uri);
        if (preg_match('#/api/index\.php/api(/.*)?$#', $decoded, $m)) {
            $path = $m[1] ?? '/';
        } else {
            $path = preg_match('#/api(/.*)?$#', $decoded, $m) ? ($m[1] ?? '/') : '/';
        }
        $path = '/' . trim($path, '/');
        return new self(strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'), $path, $_GET, $_POST, $_FILES, $_SERVER);
    }

    public function header(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        if ($name === 'Content-Type') {
            $key = 'CONTENT_TYPE';
        }
        return isset($this->server[$key]) ? (string) $this->server[$key] : null;
    }

    public function ip(): string
    {
        if (Env::bool('TRUST_PROXY') && ($xff = $this->header('X-Forwarded-For'))) {
            return trim(explode(',', $xff)[0]);
        }
        return (string) ($this->server['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    public function isHttps(): bool
    {
        if (!empty($this->server['HTTPS']) && $this->server['HTTPS'] !== 'off') {
            return true;
        }
        return Env::bool('TRUST_PROXY') && strtolower($this->header('X-Forwarded-Proto') ?? '') === 'https';
    }
}
