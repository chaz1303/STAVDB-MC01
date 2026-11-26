<?php
declare(strict_types=1);

final class TxApiException extends RuntimeException
{
    public function __construct(public readonly int $httpStatus, string $message)
    {
        parent::__construct($message);
    }
}

function tx_json(array $body, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit;
}

function tx_read_json(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        return [];
    }
    try {
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        throw new TxApiException(400, 'Request body must be valid JSON.');
    }
    if (!is_array($data)) {
        throw new TxApiException(400, 'Request body must be a JSON object.');
    }
    return $data;
}

function tx_require_replication_auth(array $config): void
{
    $token = (string) ($_SERVER['HTTP_X_REPLICATION_TOKEN'] ?? '');
    if ($config['replication_token'] === '' || !hash_equals($config['replication_token'], $token)) {
        throw new TxApiException(401, 'Invalid replication credentials.');
    }
}

function tx_require_csrf(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    $provided = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    $expected = (string) ($_SESSION['csrf_token'] ?? '');
    if ($expected === '' || !hash_equals($expected, $provided)) {
        throw new TxApiException(403, 'Invalid or expired request token. Reload the page.');
    }
}

function tx_require_user(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    if (($_SESSION['authenticated'] ?? false) !== true) {
        throw new TxApiException(401, 'Sign in to use the transaction demo.');
    }
}

function tx_http_request(string $baseUrl, string $action, array $data, string $token, bool $post): array
{
    if ($baseUrl === '') {
        throw new RuntimeException('Remote node URL is not configured.');
    }
    $url = $baseUrl . '/api.php?action=' . rawurlencode($action);
    $headers = "Accept: application/json\r\nX-Replication-Token: {$token}\r\n";
    if ($post) {
        $headers .= "Content-Type: application/json\r\n";
        $content = json_encode($data, JSON_THROW_ON_ERROR);
        $method = 'POST';
    } else {
        $url .= '&' . http_build_query($data);
        $content = '';
        $method = 'GET';
    }
    $context = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => $headers,
            'content' => $content,
            'timeout' => 4,
            'ignore_errors' => true,
        ],
    ]);
    $response = @file_get_contents($url, false, $context);
    $status = 0;
    foreach (($http_response_header ?? []) as $header) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $matches)) {
            $status = (int) $matches[1];
            break;
        }
    }
    if ($response === false || $status < 200 || $status >= 300) {
        $detail = 'Remote request failed';
        if (is_string($response) && $response !== '') {
            $decoded = json_decode($response, true);
            if (is_array($decoded) && isset($decoded['error'])) {
                $detail = (string) $decoded['error'];
            }
        }
        if ($status >= 400) {
            throw new TxApiException($status, $detail);
        }
        throw new RuntimeException($detail . ($status > 0 ? " (HTTP {$status})" : ' (unreachable)'));
    }
    try {
        $decoded = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        throw new RuntimeException('Remote node returned invalid JSON.');
    }
    if (!is_array($decoded)) {
        throw new RuntimeException('Remote node returned an unexpected response.');
    }
    return $decoded;
}

function tx_event_payload(array $event): array
{
    return [
        'event_id' => (int) $event['event_id'],
        'product_id' => (int) $event['product_id'],
        'version' => (int) $event['version'],
        'product_code' => $event['product_code'],
        'category' => $event['category'],
        'name' => $event['name'],
        'price' => $event['price'],
    ];
}

function tx_apply_event(PDO $pdo, array $event): bool
{
    $productId = filter_var($event['product_id'] ?? null, FILTER_VALIDATE_INT);
    $version = filter_var($event['version'] ?? null, FILTER_VALIDATE_INT);
    if ($productId === false || $productId < 1 || $version === false || $version < 1) {
        throw new TxApiException(400, 'Replication event has an invalid product ID or version.');
    }

    $pdo->beginTransaction();
    try {
        $versionQuery = $pdo->prepare('SELECT version FROM product_versions WHERE product_id = ? FOR UPDATE');
        $versionQuery->execute([$productId]);
        $currentVersion = $versionQuery->fetchColumn();
        if ($currentVersion === false) {
            throw new TxApiException(404, 'Product is not part of this node partition.');
        }
        if ((int) $currentVersion >= $version) {
            $pdo->commit();
            return false;
        }

        $update = $pdo->prepare(
            'UPDATE products SET product_code = ?, category = ?, name = ?, price = ? WHERE id = ?'
        );
        $update->execute([
            $event['product_code'] ?? null,
            $event['category'] ?? null,
            $event['name'] ?? null,
            $event['price'] ?? null,
            $productId,
        ]);
        $saveVersion = $pdo->prepare('UPDATE product_versions SET version = ? WHERE product_id = ?');
        $saveVersion->execute([$version, $productId]);
        $pdo->commit();
        return true;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function tx_node_url(array $config, int $nodeId): string
{
    if ($nodeId === 2) {
        return $config['node2_api_url'];
    }
    if ($nodeId === 3) {
        return $config['node3_api_url'];
    }
    throw new InvalidArgumentException('Replication targets must be Node 2 or Node 3.');
}

function tx_ack_event(PDO $pdo, int $eventId, int $nodeId): void
{
    $statement = $pdo->prepare(
        'UPDATE replication_outbox SET delivered_at = COALESCE(delivered_at, CURRENT_TIMESTAMP), last_error = NULL
         WHERE event_id = ? AND target_node = ?'
    );
    $statement->execute([$eventId, $nodeId]);
}

function tx_record_delivery_failure(PDO $pdo, int $eventId, int $nodeId, string $error): void
{
    $statement = $pdo->prepare(
        'UPDATE replication_outbox SET attempts = attempts + 1, last_error = ?
         WHERE event_id = ? AND target_node = ? AND delivered_at IS NULL'
    );
    $statement->execute([substr($error, 0, 1000), $eventId, $nodeId]);
}

function tx_try_deliver(PDO $pdo, array $config, array $event): ?string
{
    $nodeId = (int) $event['target_node'];
    try {
        tx_http_request(
            tx_node_url($config, $nodeId),
            'apply',
            tx_event_payload($event),
            $config['replication_token'],
            true
        );
        tx_ack_event($pdo, (int) $event['event_id'], $nodeId);
        return null;
    } catch (Throwable $error) {
        error_log("Replication delivery failed for event {$event['event_id']} to Node {$nodeId}: {$error->getMessage()}");
        tx_record_delivery_failure($pdo, (int) $event['event_id'], $nodeId, $error->getMessage());
        return $error->getMessage();
    }
}

function tx_pull_pending(PDO $pdo, int $nodeId): array
{
    $statement = $pdo->prepare(
        'SELECT e.event_id, e.product_id, e.target_node, e.version, e.product_code, e.category, e.name, e.price
         FROM replication_events e
         JOIN replication_outbox o ON o.event_id = e.event_id
         WHERE o.target_node = ? AND o.delivered_at IS NULL
         ORDER BY e.event_id'
    );
    $statement->execute([$nodeId]);
    return $statement->fetchAll();
}

function tx_push_pending(PDO $pdo, array $config): array
{
    $statement = $pdo->query(
        'SELECT e.event_id, e.product_id, e.target_node, e.version, e.product_code, e.category, e.name, e.price
         FROM replication_events e
         JOIN replication_outbox o ON o.event_id = e.event_id
         WHERE o.delivered_at IS NULL
         ORDER BY e.event_id'
    );
    $results = [];
    foreach ($statement->fetchAll() as $event) {
        $error = tx_try_deliver($pdo, $config, $event);
        $results[] = [
            'event_id' => (int) $event['event_id'],
            'target_node' => (int) $event['target_node'],
            'delivered' => $error === null,
            'error' => $error,
        ];
    }
    return $results;
}

function tx_pull_and_apply(PDO $pdo, array $config): int
{
    if ($config['node_id'] === 1) {
        throw new LogicException('The central node does not pull its own replication events.');
    }

    $pending = tx_http_request(
        $config['central_api_url'],
        'pending',
        ['node_id' => $config['node_id']],
        $config['replication_token'],
        false
    );
    $applied = 0;
    foreach ($pending['events'] ?? [] as $event) {
        tx_apply_event($pdo, $event);
        tx_http_request(
            $config['central_api_url'],
            'ack',
            ['event_id' => (int) $event['event_id'], 'node_id' => $config['node_id']],
            $config['replication_token'],
            true
        );
        $applied++;
    }
    return $applied;
}

function tx_write_price(
    PDO $pdo,
    int $productId,
    string $price,
    int $expectedVersion
): array
{
    $ownerNode = $productId % 2 === 0 ? 2 : 3;
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    $pdo->beginTransaction();
    try {
        $select = $pdo->prepare(
            'SELECT p.id, p.product_code, p.category, p.name, p.price, v.version
             FROM products p JOIN product_versions v ON v.product_id = p.id
             WHERE p.id = ? FOR UPDATE'
        );
        $select->execute([$productId]);
        $product = $select->fetch();
        if ($product === false) {
            throw new TxApiException(404, 'Product was not found on the central node.');
        }
        if ((int) $product['version'] !== $expectedVersion) {
            throw new TxApiException(409, 'Product changed since it was loaded. Refresh and retry.');
        }

        $update = $pdo->prepare('UPDATE products SET price = ? WHERE id = ?');
        $update->execute([$price, $productId]);
        $nextVersion = (int) $product['version'] + 1;
        $version = $pdo->prepare('UPDATE product_versions SET version = ? WHERE product_id = ?');
        $version->execute([$nextVersion, $productId]);

        $event = $pdo->prepare(
            'INSERT INTO replication_events
                (product_id, target_node, version, product_code, category, name, price)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $event->execute([
            $productId,
            $ownerNode,
            $nextVersion,
            $product['product_code'],
            $product['category'],
            $product['name'],
            $price,
        ]);
        $eventId = (int) $pdo->lastInsertId();
        $outbox = $pdo->prepare('INSERT INTO replication_outbox (event_id, target_node) VALUES (?, ?)');
        $outbox->execute([$eventId, $ownerNode]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }

    return [
        'product_id' => $productId,
        'price' => $price,
        'version' => $nextVersion,
        'replicated' => false,
        'replication_error' => 'Awaiting shard pull or a central retry.',
    ];
}
