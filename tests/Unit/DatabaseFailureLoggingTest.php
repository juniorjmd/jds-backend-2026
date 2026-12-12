<?php
declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use App\Core\Database\BaseRepository;

$repository = new class extends BaseRepository {};
$method = new ReflectionMethod(BaseRepository::class, 'parameterTypesForLog');
$parameters = [
    0 => 'sensitive positional value',
    ':session_token' => 'sensitive named token',
    ':description' => 'private business data',
];
$types = $method->invoke($repository, $parameters);
$serialized = json_encode($types, JSON_THROW_ON_ERROR);

foreach (['sensitive positional value', 'sensitive named token', 'private business data'] as $sensitiveValue) {
    if (str_contains($serialized, $sensitiveValue)) {
        throw new RuntimeException('Database failure log parameter summary must not contain parameter values');
    }
}

if (($types[0] ?? null) !== 'string'
    || ($types[':session_token'] ?? null) !== 'string'
    || ($types[':description'] ?? null) !== 'string') {
    throw new RuntimeException('Database failure log should preserve parameter types for diagnosis');
}

echo "Database failure logging redacts parameter values.\n";
