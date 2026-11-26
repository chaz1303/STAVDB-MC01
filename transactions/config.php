<?php
declare(strict_types=1);

function tx_env(string $name, ?string $default = null): ?string
{
    $value = getenv($name);
    return $value === false ? $default : $value;
}

function tx_config(): array
{
    $node = filter_var(tx_env('NODE_ID', '1'), FILTER_VALIDATE_INT);
    if ($node === false || $node < 1 || $node > 3) {
        throw new RuntimeException('NODE_ID must be 1, 2, or 3.');
    }

    return [
        'node_id' => $node,
        'db_host' => tx_env('DB_HOST', '127.0.0.1'),
        'db_port' => tx_env('DB_PORT', '3306'),
        'db_name' => tx_env('DB_NAME', 'ecommerce_tx'),
        'db_user' => tx_env('DB_USER', 'root'),
        'db_password' => tx_env('DB_PASSWORD', ''),
        'central_api_url' => rtrim((string) tx_env('CENTRAL_API_URL', ''), '/'),
        'node2_api_url' => rtrim((string) tx_env('NODE2_API_URL', ''), '/'),
        'node3_api_url' => rtrim((string) tx_env('NODE3_API_URL', ''), '/'),
        'replication_token' => (string) tx_env('REPLICATION_TOKEN', ''),
        'app_password' => (string) tx_env('APP_PASSWORD', ''),
        'source_db' => tx_env('SOURCE_DB', 'faker'),
    ];
}

function tx_db(array $config, ?string $database = null): PDO
{
    $name = $database ?? $config['db_name'];
    $pdo = new PDO(
        "mysql:host={$config['db_host']};port={$config['db_port']};dbname={$name};charset=utf8mb4",
        $config['db_user'],
        $config['db_password'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
    $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');

    return $pdo;
}
