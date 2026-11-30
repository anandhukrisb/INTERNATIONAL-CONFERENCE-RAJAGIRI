<?php

$env_path = __DIR__ . '/../.env';
$env = file_exists($env_path) ? @parse_ini_file($env_path) : [];
if (!is_array($env) || empty($env)) {
    $env = [];
    if (file_exists($env_path)) {
        $lines = file($env_path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || strpos($line, '#') === 0 || strpos($line, ';') === 0) continue;
            if (strpos($line, '=') !== false) {
                list($key, $val) = explode('=', $line, 2);
                $env[trim($key)] = trim(trim($val), '"\'');
            }
        }
    }
}

$host     = $env['DB_HOST'] ?? getenv('DB_HOST') ?: '';
$db_name  = $env['DB_NAME'] ?? getenv('DB_NAME') ?: '';
$username = $env['DB_USER'] ?? getenv('DB_USER') ?: '';
$password = $env['DB_PASSWORD'] ?? getenv('DB_PASSWORD') ?: '';
$charset  = 'utf8mb4';

$dsn = "mysql:host=$host;dbname=$db_name;charset=$charset";
$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION, 
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,       
    PDO::ATTR_EMULATE_PREPARES   => false,                  
];

try {
    $pdo = new PDO($dsn, $username, $password, $options);
} catch (\Throwable $e) {
    error_log("Database connection error: " . $e->getMessage());
    throw new Exception("Database connection failed. Please contact the administrator.");
}
?>
