<?php

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

$backendRoot = dirname(__DIR__, 2);
Dotenv\Dotenv::createImmutable($backendRoot)->safeLoad();

$host = $_ENV['DB_HOST'] ?? '127.0.0.1';
$port = (string) ($_ENV['DB_PORT'] ?? '3306');
$configuredDatabase = $_ENV['DB_DATABASE'] ?? '';
$allowedHosts = ['127.0.0.1', 'localhost', '::1'];

if (!in_array(strtolower($host), $allowedHosts, true) || $port !== '3307') {
    fwrite(STDERR, "REFUSED: configured endpoint is not loopback MariaDB port 3307.\n");
    exit(2);
}

$charset = $_ENV['DB_CHARSET'] ?? 'utf8mb4';
if (!preg_match('/^[a-zA-Z0-9_]+$/', $charset)) {
    fwrite(STDERR, "REFUSED: invalid configured database charset.\n");
    exit(2);
}

$pdo = new PDO(
    "mysql:host={$host};port={$port};dbname=jds_carwash;charset={$charset}",
    $_ENV['DB_USERNAME'] ?? '',
    $_ENV['DB_PASSWORD'] ?? '',
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 10,
    ]
);

$identity = $pdo->query(
    'SELECT DATABASE() AS db, VERSION() AS version, @@port AS port, @@read_only AS read_only'
)->fetch();

if (
    $identity['db'] !== 'jds_carwash'
    || (int) $identity['port'] !== 3307
    || !str_contains($identity['version'], 'MariaDB')
) {
    fwrite(STDERR, "REFUSED: connected server identity is not local jds_carwash MariaDB 3307.\n");
    exit(3);
}

$pdo->exec('START TRANSACTION READ ONLY');

$test = $pdo->query(
    "SELECT COUNT(*) AS exists_count
     FROM information_schema.SCHEMATA
     WHERE SCHEMA_NAME = 'jds_carwash_test'"
)->fetch();
$testState = ['exists' => (int) $test['exists_count'] === 1, 'tables' => 0];
if ($testState['exists']) {
    $count = $pdo->query(
        "SELECT COUNT(*) AS table_count
         FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = 'jds_carwash_test'"
    )->fetch();
    $testState['tables'] = (int) $count['table_count'];
}

$sourceCounts = $pdo->query(
    "SELECT TABLE_TYPE AS object_type, COUNT(*) AS object_count
     FROM information_schema.TABLES
     WHERE TABLE_SCHEMA = 'jds_carwash'
     GROUP BY TABLE_TYPE
     ORDER BY TABLE_TYPE"
)->fetchAll();

$events = $pdo->query(
    "SELECT EVENT_NAME, STATUS, EVENT_DEFINITION
     FROM information_schema.EVENTS
     WHERE EVENT_SCHEMA = 'jds_carwash'
     ORDER BY EVENT_NAME"
)->fetchAll();
$knownSchemas = array_map(
    'strtolower',
    $pdo->query('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA')->fetchAll(PDO::FETCH_COLUMN)
);
$eventNames = array_map(
    static function (array $event) use ($knownSchemas): array {
        preg_match_all(
            '/(?<![A-Za-z0-9_$])`?([A-Za-z0-9_$]+)`?\s*\.\s*`?[A-Za-z0-9_$]+`?/',
            (string) $event['EVENT_DEFINITION'],
            $eventMatches
        );
        $external = array_filter(
            $eventMatches[1] ?? [],
            static fn (string $schema): bool => in_array(strtolower($schema), $knownSchemas, true)
                && strtolower($schema) !== 'jds_carwash'
        );
        return [
            'name' => $event['EVENT_NAME'],
            'status' => $event['STATUS'],
            'references_other_schema' => $external !== [],
        ];
    },
    $events
);
$eventScheduler = $pdo->query("SHOW GLOBAL VARIABLES LIKE 'event_scheduler'")->fetch();

$crossSchemaReferences = [];
$objectQueries = [
    'VIEW' => "SELECT TABLE_NAME AS object_name, VIEW_DEFINITION AS body
               FROM information_schema.VIEWS WHERE TABLE_SCHEMA = 'jds_carwash'",
    'ROUTINE' => "SELECT ROUTINE_NAME AS object_name, ROUTINE_DEFINITION AS body
                  FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = 'jds_carwash'",
    'TRIGGER' => "SELECT TRIGGER_NAME AS object_name, ACTION_STATEMENT AS body
                  FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = 'jds_carwash'",
    'EVENT' => "SELECT EVENT_NAME AS object_name, EVENT_DEFINITION AS body
                FROM information_schema.EVENTS WHERE EVENT_SCHEMA = 'jds_carwash'",
];

foreach ($objectQueries as $type => $sql) {
    foreach ($pdo->query($sql)->fetchAll() as $object) {
        preg_match_all(
            '/(?<![A-Za-z0-9_$])`?([A-Za-z0-9_$]+)`?\s*\.\s*`?[A-Za-z0-9_$]+`?/',
            (string) $object['body'],
            $matches
        );
        $schemas = array_values(array_unique(array_filter(
            $matches[1] ?? [],
            static fn (string $schema): bool => in_array(strtolower($schema), $knownSchemas, true)
        )));
        foreach ($schemas as $schema) {
            if (strtolower($schema) !== 'jds_carwash') {
                $crossSchemaReferences[] = [
                    'type' => $type,
                    'name' => $object['object_name'],
                    'schema' => $schema,
                ];
            }
        }
    }
}

$grants = [];
foreach ($pdo->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN) as $grant) {
    $grants[] = (string) $grant;
}
$grantFlags = [
    'create_database' => count(array_filter(
        $grants,
        static fn (string $grant): bool => (
            preg_match('/\bCREATE\b/i', $grant) === 1
            || preg_match('/\bALL PRIVILEGES\b/i', $grant) === 1
        ) && preg_match('/ON\s+\*\.\*/i', $grant) === 1
    )) > 0,
    'create_user_or_grant_option' => count(array_filter(
        $grants,
        static fn (string $grant): bool => preg_match('/\bCREATE USER\b|\bGRANT OPTION\b/i', $grant) === 1
    )) > 0,
    'grants_available' => count($grants) > 0,
];

$pdo->commit();

echo json_encode([
    'configured_database_is_source' => $configuredDatabase === 'jds_carwash',
    'connected_database' => $identity['db'],
    'server_version' => $identity['version'],
    'server_port' => (int) $identity['port'],
    'source_read_only_flag' => (int) $identity['read_only'] === 1,
    'test_database' => $testState,
    'source_schema_object_counts' => $sourceCounts,
    'event_scheduler' => $eventScheduler['Value'] ?? 'unknown',
    'events' => $eventNames,
    'objects_with_external_schema_references' => $crossSchemaReferences,
    'privilege_flags' => $grantFlags,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
