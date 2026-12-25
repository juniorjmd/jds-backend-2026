<?php
declare(strict_types=1);

namespace App\Core\Tenancy;

use InvalidArgumentException;

final class TenantConfig
{
    public function __construct(
        private string $id,
        private bool $active,
        private array $hosts,
        private array $origins,
        private string $databaseHost,
        private int $databasePort,
        private string $databaseName,
        private string $databaseUsername,
        private string $databasePassword,
        private string $charset = 'utf8mb4',
        private int $timeout = 10,
        private string $sslMode = 'disabled',
        private ?string $sslCa = null,
        private ?string $purchaseUsername = null,
        private ?string $purchasePassword = null
    ) {
        if (preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/', $this->id) !== 1) {
            throw new InvalidArgumentException('Invalid tenant identifier');
        }

        if ($this->hosts === [] || $this->origins === []) {
            throw new InvalidArgumentException('Tenant host and origin allowlists are required');
        }

        foreach ($this->hosts as $host) {
            if (!is_string($host) || $this->normalizeHost($host) === '') {
                throw new InvalidArgumentException('Invalid tenant host allowlist');
            }
        }

        foreach ($this->origins as $origin) {
            if (!is_string($origin) || $this->normalizeOrigin($origin) === '') {
                throw new InvalidArgumentException('Invalid tenant origin allowlist');
            }
        }

        if ($this->databaseHost === '' || preg_match('/^[A-Za-z0-9._:-]+$/', $this->databaseHost) !== 1) {
            throw new InvalidArgumentException('Invalid tenant database host');
        }

        if ($this->databasePort < 1 || $this->databasePort > 65535) {
            throw new InvalidArgumentException('Invalid tenant database port');
        }

        if (preg_match('/^[A-Za-z0-9_]{1,64}$/', $this->databaseName) !== 1
            || $this->databaseUsername === ''
            || $this->databasePassword === ''
            || preg_match('/^[A-Za-z0-9_]+$/', $this->charset) !== 1
            || $this->timeout < 1
            || !in_array($this->sslMode, ['disabled', 'preferred', 'required'], true)
            || ($this->sslMode === 'required' && ($this->sslCa === null || $this->sslCa === ''))) {
            throw new InvalidArgumentException('Invalid tenant database configuration');
        }
        if (($this->purchaseUsername === null) !== ($this->purchasePassword === null)
            || ($this->purchaseUsername !== null && ($this->purchaseUsername === ''
                || $this->purchaseUsername === $this->databaseUsername || $this->purchasePassword === ''))) {
            throw new InvalidArgumentException('Invalid purchase database identity');
        }
    }

    public function id(): string
    {
        return $this->id;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function allowsHost(string $host): bool
    {
        $normalized = $this->normalizeHost($host);
        foreach ($this->hosts as $allowedHost) {
            if ($normalized === $this->normalizeHost($allowedHost)) {
                return true;
            }
        }

        return false;
    }

    public function allowsOrigin(string $origin): bool
    {
        $normalized = $this->normalizeOrigin($origin);
        if ($normalized === '') {
            return false;
        }

        foreach ($this->origins as $allowedOrigin) {
            if ($normalized === $this->normalizeOrigin($allowedOrigin)) {
                return true;
            }
        }

        return false;
    }

    public function databaseHost(): string
    {
        return $this->databaseHost;
    }

    public function databasePort(): int
    {
        return $this->databasePort;
    }

    public function databaseName(): string
    {
        return $this->databaseName;
    }

    public function databaseUsername(): string
    {
        return $this->databaseUsername;
    }

    public function databasePassword(): string
    {
        return $this->databasePassword;
    }

    public function purchaseUsername(): ?string
    {
        return $this->purchaseUsername;
    }

    public function purchasePassword(): ?string
    {
        return $this->purchasePassword;
    }

    public function charset(): string
    {
        return $this->charset;
    }

    public function timeout(): int
    {
        return $this->timeout;
    }

    public function sslMode(): string
    {
        return $this->sslMode;
    }

    public function sslCa(): ?string
    {
        return $this->sslCa;
    }

    private function normalizeHost(string $host): string
    {
        $host = strtolower(trim($host));
        if ($host === '' || preg_match('/^[a-z0-9.-]+$/', $host) !== 1) {
            return '';
        }

        return rtrim($host, '.');
    }

    private function normalizeOrigin(string $origin): string
    {
        $parts = parse_url(trim($origin));
        if (!is_array($parts)
            || !isset($parts['scheme'], $parts['host'])
            || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            || array_intersect(['user', 'pass', 'path', 'query', 'fragment'], array_keys($parts)) !== []) {
            return '';
        }

        $host = $this->normalizeHost($parts['host']);
        if ($host === '') {
            return '';
        }

        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        return strtolower($parts['scheme']) . '://' . $host . $port;
    }
}
