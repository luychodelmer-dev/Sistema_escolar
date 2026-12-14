<?php
/**
 * Configuración de Conexión a la Base de Datos (MySQL / MariaDB)
 * Compatible con hosting compartido cPanel (Yachay), XAMPP/Laragon local y servidores VPS.
 */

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

// 1. Comprobar si existe una URL de conexión completa (ej. MYSQL_URL o DATABASE_URL mysql://...)
$connUrl = $findEnv(['MYSQL_URL', 'DATABASE_URL']);
$host = '';
$port = '3306';
$dbname = '';
$username = '';
$password = '';
$charset = 'utf8mb4';

if ($connUrl !== '' && stripos($connUrl, 'mysql://') === 0) {
    $parsed = parse_url($connUrl);
    if ($parsed) {
        $host     = $parsed['host'] ?? 'localhost';
        $port     = (string) ($parsed['port'] ?? '3306');
        $username = isset($parsed['user']) ? urldecode($parsed['user']) : 'root';
        $password = isset($parsed['pass']) ? urldecode($parsed['pass']) : '';
        $dbname   = ltrim($parsed['path'] ?? 'db_apafa_colegio', '/');
    }
}

// 2. Si no viene en formato URL, leer variable por variable o desde database.local.php
if ($host === '') {
    $host     = $findEnv(['SISTEMA_ESCOLAR_DB_HOST', 'DB_HOST', 'MYSQL_HOST'], $localConfig['host'] ?? 'localhost');
    $port     = $findEnv(['SISTEMA_ESCOLAR_DB_PORT', 'DB_PORT', 'MYSQL_PORT'], (string) ($localConfig['port'] ?? '3306'));
    $dbname   = $findEnv(['SISTEMA_ESCOLAR_DB_NAME', 'DB_NAME', 'MYSQL_DATABASE'], $localConfig['dbname'] ?? 'db_apafa_colegio');
    $username = $findEnv(['SISTEMA_ESCOLAR_DB_USER', 'DB_USER', 'MYSQL_USER'], $localConfig['username'] ?? 'root');
    $password = $findEnv(['SISTEMA_ESCOLAR_DB_PASSWORD', 'DB_PASSWORD', 'MYSQL_PASSWORD'], $localConfig['password'] ?? '');
    $charset  = $findEnv(['SISTEMA_ESCOLAR_DB_CHARSET', 'DB_CHARSET'], $localConfig['charset'] ?? 'utf8mb4');
}

try {
    $dsn = "mysql:host={$host};port={$port};dbname={$dbname};charset={$charset}";
    $pdoOptions = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT            => 10,
        // Permite reutilizar parámetros nombrados repetidos (:term, :busqueda) de forma segura en MySQL
        PDO::ATTR_EMULATE_PREPARES   => true,
    ];

    $pdo = new PDO($dsn, $username, $password, $pdoOptions);
    $pdo->exec("SET NAMES {$charset}");
    $pdo->exec("SET time_zone = '-05:00'");
} catch (PDOException $exception) {
    error_log("Error de conexión MySQL (host={$host}, db={$dbname}): " . $exception->getMessage());
    http_response_code(500);
    if (getenv('APP_DEBUG') === '1') {
        $maskedHost = htmlspecialchars($host);
        $maskedUser = htmlspecialchars($username);
        $maskedDb   = htmlspecialchars($dbname);
        $errorMsg   = htmlspecialchars($exception->getMessage());
        exit("No se pudo conectar con la base de datos MySQL.<br><small style='color:#666;'>Detalle: {$errorMsg} (Host: {$maskedHost}, BD: {$maskedDb}, Usuario: {$maskedUser})</small>");
    }
    exit('No se pudo conectar con la base de datos en este momento. Inténtalo nuevamente o contacta al administrador.');
}
