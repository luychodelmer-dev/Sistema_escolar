<?php
/**
 * Configuración de Conexión Dual a la Base de Datos (MySQL / MariaDB y PostgreSQL)
 * - En cPanel / producción web: usa MySQL/MariaDB por defecto.
 * - En entorno local sin internet (u otro con postgresql://): usa PostgreSQL sin afectar MySQL.
 */

if (!function_exists('db_driver')) {
    function db_driver(PDO $pdo): string
    {
        return strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
    }

    function db_is_pgsql(PDO $pdo): bool
    {
        return db_driver($pdo) === 'pgsql';
    }

    function db_bool(PDO $pdo, bool $value): int|string
    {
        return db_is_pgsql($pdo) ? ($value ? 'true' : 'false') : ($value ? 1 : 0);
    }
}

$localConfigPath = __DIR__ . '/database.local.php';

$localConfig = [];
if (file_exists($localConfigPath)) {
    $localConfig = require $localConfigPath;
}

$findEnv = static function (array $aliases, string $default = '') use ($localConfig): string {
    foreach ($aliases as $alias) {
        $val = $localConfig[$alias]
            ?? $_ENV[$alias]
            ?? $_SERVER[$alias]
            ?? getenv($alias);

        if ($val !== false && $val !== null && trim((string) $val) !== '') {
            return trim((string) $val);
        }
    }
    return $default;
};

// 1. Detectar si hay URL completa (MYSQL_URL, DATABASE_URL, POSTGRES_URL, NEON_DATABASE_URL)
$connUrl = $findEnv(['MYSQL_URL', 'DATABASE_URL', 'POSTGRES_URL', 'POSTGRES_PRISMA_URL', 'NEON_DATABASE_URL']);
$driver = strtolower($findEnv(['SISTEMA_ESCOLAR_DB_DRIVER', 'DB_DRIVER'], (string) ($localConfig['driver'] ?? '')));

$host = '';
$port = '';
$dbname = '';
$username = '';
$password = '';
$charset = 'utf8mb4';
$sslmode = '';
$pgOptions = '';

if ($connUrl !== '') {
    $scheme = strtolower((string) parse_url($connUrl, PHP_URL_SCHEME));
    $parsed = parse_url($connUrl);
    if ($parsed && in_array($scheme, ['postgres', 'postgresql'], true)) {
        $driver   = 'pgsql';
        $host     = $parsed['host'] ?? 'localhost';
        $port     = (string) ($parsed['port'] ?? '5432');
        $username = isset($parsed['user']) ? urldecode($parsed['user']) : 'postgres';
        $password = isset($parsed['pass']) ? urldecode($parsed['pass']) : '';
        $dbname   = ltrim($parsed['path'] ?? 'db_apafa_colegio', '/');

        parse_str($parsed['query'] ?? '', $queryParams);
        $defaultSsl = ($host === 'localhost' || $host === '127.0.0.1') ? 'prefer' : 'require';
        $sslmode  = $queryParams['sslmode'] ?? $defaultSsl;
        if (!empty($queryParams['options'])) {
            $pgOptions = $queryParams['options'];
        }
    } elseif ($parsed && $scheme === 'mysql') {
        $driver   = 'mysql';
        $host     = $parsed['host'] ?? 'localhost';
        $port     = (string) ($parsed['port'] ?? '3306');
        $username = isset($parsed['user']) ? urldecode($parsed['user']) : 'root';
        $password = isset($parsed['pass']) ? urldecode($parsed['pass']) : '';
        $dbname   = ltrim($parsed['path'] ?? 'db_apafa_colegio', '/');
    }
}

if ($driver === '') {
    $driver = 'mysql';
}

// 2. Si no vino en URL, leer variables individuales según el motor activo
if ($host === '') {
    if ($driver === 'pgsql') {
        $host     = $findEnv(['SISTEMA_ESCOLAR_DB_HOST', 'DB_HOST', 'POSTGRES_HOST', 'PGHOST'], $localConfig['host'] ?? 'localhost');
        $port     = $findEnv(['SISTEMA_ESCOLAR_DB_PORT', 'DB_PORT', 'POSTGRES_PORT', 'PGPORT'], (string) ($localConfig['port'] ?? '5432'));
        $dbname   = $findEnv(['SISTEMA_ESCOLAR_DB_NAME', 'DB_NAME', 'POSTGRES_DATABASE', 'PGDATABASE'], $localConfig['dbname'] ?? 'db_apafa_colegio');
        $username = $findEnv(['SISTEMA_ESCOLAR_DB_USER', 'DB_USER', 'POSTGRES_USER', 'PGUSER'], $localConfig['username'] ?? 'postgres');
        $password = $findEnv(['SISTEMA_ESCOLAR_DB_PASSWORD', 'DB_PASSWORD', 'POSTGRES_PASSWORD', 'PGPASSWORD'], $localConfig['password'] ?? '');
        $defaultSsl = ($host === 'localhost' || $host === '127.0.0.1') ? 'prefer' : 'require';
        $sslmode  = $findEnv(['SISTEMA_ESCOLAR_DB_SSLMODE', 'DB_SSLMODE', 'PGSSLMODE'], $localConfig['sslmode'] ?? $defaultSsl);
    } else {
        $host     = $findEnv(['SISTEMA_ESCOLAR_DB_HOST', 'DB_HOST', 'MYSQL_HOST'], $localConfig['host'] ?? 'localhost');
        $port     = $findEnv(['SISTEMA_ESCOLAR_DB_PORT', 'DB_PORT', 'MYSQL_PORT'], (string) ($localConfig['port'] ?? '3306'));
        $dbname   = $findEnv(['SISTEMA_ESCOLAR_DB_NAME', 'DB_NAME', 'MYSQL_DATABASE'], $localConfig['dbname'] ?? 'db_apafa_colegio');
        $username = $findEnv(['SISTEMA_ESCOLAR_DB_USER', 'DB_USER', 'MYSQL_USER'], $localConfig['username'] ?? 'root');
        $password = $findEnv(['SISTEMA_ESCOLAR_DB_PASSWORD', 'DB_PASSWORD', 'MYSQL_PASSWORD'], $localConfig['password'] ?? '');
        $charset  = $findEnv(['SISTEMA_ESCOLAR_DB_CHARSET', 'DB_CHARSET'], $localConfig['charset'] ?? 'utf8mb4');
    }
}

try {
    $pdoOptions = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT            => 10,
        // Permite reutilizar parámetros nombrados repetidos (:term, :busqueda) en ambos motores
        PDO::ATTR_EMULATE_PREPARES   => true,
    ];

    if ($driver === 'pgsql') {
        $dsn = "pgsql:host={$host};port={$port};dbname={$dbname}";
        if ($sslmode !== '') {
            $dsn .= ";sslmode={$sslmode}";
        }

        $endpointId = '';
        if (strpos($host, '.neon.tech') !== false) {
            $parts = explode('.', $host);
            $endpointId = preg_replace('/-pooler$/', '', $parts[0] ?? '') ?? '';
        } elseif ($pgOptions !== '' && preg_match('/endpoint=([a-zA-Z0-9\-]+)/', $pgOptions, $m)) {
            $endpointId = $m[1];
        }

        try {
            $pdo = new PDO($dsn, $username, $password, $pdoOptions);
        } catch (PDOException $primaryException) {
            $msg = $primaryException->getMessage();
            $needsEndpointFallback = $endpointId !== ''
                && strpos($password, 'endpoint=') === false
                && (stripos($msg, 'Endpoint ID is not specified') !== false || stripos($msg, 'SNI') !== false);
            if (!$needsEndpointFallback) {
                throw $primaryException;
            }
            $pdo = new PDO($dsn, $username, "endpoint={$endpointId}$" . $password, $pdoOptions);
        }

        $pdo->exec("SET TIME ZONE '-05:00'");
    } else {
        $dsn = "mysql:host={$host};port={$port};dbname={$dbname};charset={$charset}";
        $pdo = new PDO($dsn, $username, $password, $pdoOptions);
        $pdo->exec("SET NAMES {$charset}");
        $pdo->exec("SET time_zone = '-05:00'");
    }
} catch (PDOException $exception) {
    $motorLabel = strtoupper($driver);
    error_log("Error de conexión {$motorLabel} (host={$host}, db={$dbname}): " . $exception->getMessage());
    http_response_code(500);
    if (getenv('APP_DEBUG') === '1') {
        $maskedHost = htmlspecialchars($host);
        $maskedUser = htmlspecialchars($username);
        $maskedDb   = htmlspecialchars($dbname);
        $errorMsg   = htmlspecialchars($exception->getMessage());
        exit("No se pudo conectar con la base de datos {$motorLabel}.<br><small style='color:#666;'>Detalle: {$errorMsg} (Host: {$maskedHost}, BD: {$maskedDb}, Usuario: {$maskedUser})</small>");
    }
    exit('No se pudo conectar con la base de datos en este momento. Inténtalo nuevamente o contacta al administrador.');
}
