<?php
declare(strict_types=1);

namespace App\Core\Http;

final class Request
{
    public function __construct(
        private string $method,
        private array $headers,
        private array $body,
        private array $query,
        private array $server
    ) {}

    public static function fromGlobals(): self
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $headers = self::getAllHeadersSafe();

        $raw = file_get_contents('php://input') ?: '';
        $body = [];
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $body = $decoded;
            }
        }

        return new self($method, $headers, $body, $_GET ?? [], $_SERVER ?? []);
    }

    public function method(): string { return strtoupper($this->method); }
    public function headers(): array { return $this->headers; }
    public function body(): array { return $this->body; }
    public function query(): array { return $this->query; }
    public function serverValue(string $key, mixed $default = null): mixed { return $this->server[$key] ?? $default; }

    public function action(): ?string
    {
          return $this->body['action']
            ?? $this->query['action']
            ?? null;
    }

    public function header(string $name): ?string
    {
        return $this->headerValues($name)[0] ?? null;
    }

    public function headerValues(string $name): array
    {
        $normalizedName = strtolower($name);
        $values = [];

        foreach ($this->headers as $headerName => $value) {
            if (strtolower((string) $headerName) === $normalizedName) {
                $values[] = is_scalar($value) ? (string) $value : '';
            }
        }

        $serverKeys = ['HTTP_' . strtoupper(str_replace('-', '_', $normalizedName))];
        if ($normalizedName === 'authorization') {
            $serverKeys[] = 'REDIRECT_HTTP_AUTHORIZATION';
        }

        foreach ($serverKeys as $serverKey) {
            if (array_key_exists($serverKey, $this->server)) {
                $value = $this->server[$serverKey];
                $values[] = is_scalar($value) ? (string) $value : '';
            }
        }

        return array_values(array_unique($values, SORT_STRING));
    }


    public function all(): array
        {
            return $this->body;
        }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->body[$key]
            ?? $this->query[$key]
            ?? $this->body['_' . $key]
            ?? $this->query['_' . $key]
            ?? $default;
    }

    public function bearerToken(): ?string
    {
        $authorizationValues = $this->headerValues('authorization');

        if (count($authorizationValues) !== 1) {
            return null;
        }

        if (preg_match('/^Bearer\s+(\S+)$/i', trim($authorizationValues[0]), $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    private static function getAllHeadersSafe(): array
    {
        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (str_starts_with($k, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($k, 5)));
                $headers[$name] = (string)$v;
            }
        }
        // Content-Type y Authorization a veces no vienen como HTTP_*
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = (string)$_SERVER['CONTENT_TYPE'];
        }

        $authorizationValues = [];
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $serverKey) {
            if (isset($_SERVER[$serverKey])) {
                $authorizationValues[] = (string) $_SERVER[$serverKey];
            }
        }

        if (function_exists('getallheaders')) {
            foreach (getallheaders() ?: [] as $name => $value) {
                if (strtolower((string) $name) === 'authorization') {
                    $authorizationValues[] = (string) $value;
                }
            }
        }

        if ($authorizationValues !== []) {
            $headers['authorization'] = implode(
                ',',
                array_values(array_unique($authorizationValues, SORT_STRING))
            );
        }

        return $headers;
    }
}
