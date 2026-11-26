<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

try {
    $config = tx_config();
    $sourceDb = (string) $config['source_db'];
    if (!preg_match('/^[A-Za-z0-9_]+$/', $sourceDb)) {
        throw new RuntimeException('SOURCE_DB may contain only letters, numbers, and underscores.');
    }
    $source = tx_db($config, $sourceDb);
    $target = tx_db($config);

    $where = match ($config['node_id']) {
        1 => '',
        2 => ' WHERE MOD(id, 2) = 0',
        3 => ' WHERE MOD(id, 2) = 1',
    };

    $target->beginTransaction();
    try {
        $target->exec('DELETE FROM replication_outbox');
        $target->exec('DELETE FROM replication_events');
        $target->exec('DELETE FROM product_versions');
        $target->exec('DELETE FROM products');

        $statement = $source->query(
            'SELECT id, productCode, category, name, price FROM Products' . $where . ' ORDER BY id'
        );
        $insertProduct = $target->prepare(
            'INSERT INTO products (id, product_code, category, name, price) VALUES (?, ?, ?, ?, ?)'
        );
        $insertVersion = $target->prepare(
            'INSERT INTO product_versions (product_id, version) VALUES (?, 1)'
        );
        while ($product = $statement->fetch()) {
            $insertProduct->execute([
                $product['id'],
                $product['productCode'],
                $product['category'],
                $product['name'],
                $product['price'],
            ]);
            $insertVersion->execute([$product['id']]);
        }
        $target->commit();
    } catch (Throwable $error) {
        if ($target->inTransaction()) {
            $target->rollBack();
        }
        throw $error;
    }

    $count = (int) $target->query('SELECT COUNT(*) FROM products')->fetchColumn();
    echo "Node {$config['node_id']} loaded {$count} products.\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
