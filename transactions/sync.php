<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

try {
    $config = tx_config();
    $pdo = tx_db($config);
    if ($config['node_id'] === 1) {
        $deliveries = tx_push_pending($pdo, $config);
        $failed = count(array_filter($deliveries, static fn (array $delivery): bool => !$delivery['delivered']));
        echo json_encode(
            ['node_id' => 1, 'attempted' => count($deliveries), 'failed' => $failed, 'deliveries' => $deliveries],
            JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR
        ) . PHP_EOL;
        exit($failed === 0 ? 0 : 1);
    }

    $applied = tx_pull_and_apply($pdo, $config);
    echo json_encode(
        ['node_id' => $config['node_id'], 'events_checked' => $applied],
        JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR
    ) . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
