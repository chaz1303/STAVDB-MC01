<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib.php';

try {
    $config = tx_config();
    $pdo = tx_db($config);
    $action = (string) ($_GET['action'] ?? '');
    $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');

    if ($action === 'csrf' && $method === 'GET') {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_SESSION['csrf_token'] ??= bin2hex(random_bytes(32));
        tx_json(['csrf_token' => $_SESSION['csrf_token'], 'node_id' => $config['node_id']]);
    }

    if ($action === 'session' && $method === 'GET') {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        tx_json(['authenticated' => ($_SESSION['authenticated'] ?? false) === true]);
    }

    if ($action === 'login' && $method === 'POST') {
        tx_require_csrf();
        if ($config['app_password'] === '') {
            throw new TxApiException(503, 'Set APP_PASSWORD on this node before enabling the app.');
        }
        $body = tx_read_json();
        $password = (string) ($body['password'] ?? '');
        if (!hash_equals($config['app_password'], $password)) {
            throw new TxApiException(401, 'Incorrect app password.');
        }
        session_regenerate_id(true);
        $_SESSION['authenticated'] = true;
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        tx_json(['csrf_token' => $_SESSION['csrf_token']]);
    }

    if ($action === 'products' && $method === 'GET') {
        tx_require_user();
        $search = trim((string) ($_GET['search'] ?? ''));
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $limit = 50;
        $offset = ($page - 1) * $limit;
        if ($search === '') {
            $query = $pdo->prepare(
                'SELECT p.id, p.product_code, p.category, p.name, p.price, v.version
                 FROM products p JOIN product_versions v ON v.product_id = p.id
                 ORDER BY p.id LIMIT ? OFFSET ?'
            );
            $query->bindValue(1, $limit, PDO::PARAM_INT);
            $query->bindValue(2, $offset, PDO::PARAM_INT);
        } else {
            $query = $pdo->prepare(
                'SELECT p.id, p.product_code, p.category, p.name, p.price, v.version
                 FROM products p JOIN product_versions v ON v.product_id = p.id
                 WHERE CAST(p.id AS CHAR) = ? OR p.name LIKE ? OR p.product_code LIKE ?
                 ORDER BY p.id LIMIT ? OFFSET ?'
            );
            $query->bindValue(1, $search);
            $query->bindValue(2, '%' . $search . '%');
            $query->bindValue(3, '%' . $search . '%');
            $query->bindValue(4, $limit, PDO::PARAM_INT);
            $query->bindValue(5, $offset, PDO::PARAM_INT);
        }
        $query->execute();
        tx_json(['products' => $query->fetchAll(), 'page' => $page, 'page_size' => $limit]);
    }

    if ($action === 'status' && $method === 'GET') {
        tx_require_user();
        $count = (int) $pdo->query('SELECT COUNT(*) FROM products')->fetchColumn();
        $pending = 0;
        $pendingEvents = [];
        if ($config['node_id'] === 1) {
            $pending = (int) $pdo->query(
                'SELECT COUNT(*) FROM replication_outbox WHERE delivered_at IS NULL'
            )->fetchColumn();
            $pendingQuery = $pdo->query(
                'SELECT e.event_id, e.product_id, e.target_node, e.version, o.attempts, o.last_error
                 FROM replication_events e
                 JOIN replication_outbox o ON o.event_id = e.event_id
                 WHERE o.delivered_at IS NULL
                 ORDER BY e.event_id DESC
                 LIMIT 25'
            );
            $pendingEvents = $pendingQuery->fetchAll();
        }
        tx_json([
            'node_id' => $config['node_id'],
            'product_count' => $count,
            'pending_replications' => $pending,
            'pending_events' => $pendingEvents,
            'partition' => $config['node_id'] === 1 ? 'all products' : ($config['node_id'] === 2 ? 'even product IDs' : 'odd product IDs'),
            'write_policy' => 'All writes require the central node.',
        ]);
    }

    if ($action === 'write' && $method === 'POST') {
        $body = tx_read_json();
        $peerRequest = isset($_SERVER['HTTP_X_REPLICATION_TOKEN']);
        if ($peerRequest) {
            tx_require_replication_auth($config);
        } else {
            tx_require_user();
            tx_require_csrf();
        }
        $productId = filter_var($body['product_id'] ?? null, FILTER_VALIDATE_INT);
        $expectedVersion = filter_var($body['expected_version'] ?? null, FILTER_VALIDATE_INT);
        $price = (string) ($body['price'] ?? '');
        if ($productId === false || $productId < 1 || $expectedVersion === false || $expectedVersion < 1) {
            throw new TxApiException(400, 'product_id and expected_version must be positive integers.');
        }
        if (!preg_match('/^\d{1,10}(?:\.\d{1,2})?$/', $price)) {
            throw new TxApiException(400, 'price must be a non-negative amount with at most two decimal places.');
        }

        $originNode = $peerRequest
            ? filter_var($body['origin_node'] ?? null, FILTER_VALIDATE_INT)
            : $config['node_id'];
        if ($originNode === false || $originNode < 1 || $originNode > 3) {
            throw new TxApiException(400, 'origin_node must be 1, 2, or 3.');
        }
        if ($originNode !== 1 && ($productId % 2 === 0 ? 2 : 3) !== $originNode) {
            throw new TxApiException(409, 'Product is outside the requesting shard partition.');
        }

        if ($config['node_id'] !== 1) {
            if ($peerRequest) {
                throw new TxApiException(403, 'Shard-to-shard writes are not supported.');
            }
            try {
                $result = tx_http_request(
                    $config['central_api_url'],
                    'write',
                    [
                        'product_id' => $productId,
                        'expected_version' => $expectedVersion,
                        'price' => $price,
                        'origin_node' => $config['node_id'],
                    ],
                    $config['replication_token'],
                    true
                );
            } catch (TxApiException $error) {
                throw $error;
            } catch (Throwable $error) {
                throw new TxApiException(503, 'Central node is unavailable; shard writes are rejected without a local change.');
            }
            try {
                tx_pull_and_apply($pdo, $config);
                $versionQuery = $pdo->prepare('SELECT version FROM product_versions WHERE product_id = ?');
                $versionQuery->execute([$productId]);
                $localVersion = $versionQuery->fetchColumn();
                $result['replicated'] = $localVersion !== false && (int) $localVersion >= (int) $result['version'];
                $result['replication_error'] = $result['replicated']
                    ? null
                    : 'Central commit succeeded; shard replication is still pending.';
            } catch (Throwable $error) {
                error_log("Shard pull failed after central commit for product {$productId}: {$error->getMessage()}");
                $result['replicated'] = false;
                $result['replication_error'] = 'Central commit succeeded; shard replication is pending. Use Retry replication when Node 1 is available.';
            }
            tx_json($result);
        }
        $result = tx_write_price($pdo, $productId, $price, $expectedVersion);
        tx_json($result);
    }

    if ($action === 'apply' && $method === 'POST') {
        tx_require_replication_auth($config);
        if ($config['node_id'] === 1) {
            throw new TxApiException(400, 'Replication events are applied only to shard nodes.');
        }
        $event = tx_read_json();
        if ((int) ($event['product_id'] ?? 0) % 2 === 0 ? $config['node_id'] !== 2 : $config['node_id'] !== 3) {
            throw new TxApiException(409, 'Product is not assigned to this node.');
        }
        $applied = tx_apply_event($pdo, $event);
        tx_json(['applied' => $applied, 'product_id' => (int) $event['product_id']]);
    }

    if ($action === 'pending' && $method === 'GET') {
        tx_require_replication_auth($config);
        if ($config['node_id'] !== 1) {
            throw new TxApiException(400, 'Only the central node has a replication outbox.');
        }
        $targetNode = filter_var($_GET['node_id'] ?? null, FILTER_VALIDATE_INT);
        if ($targetNode !== 2 && $targetNode !== 3) {
            throw new TxApiException(400, 'node_id must be 2 or 3.');
        }
        $events = tx_pull_pending($pdo, $targetNode);
        tx_json(['events' => array_map('tx_event_payload', $events)]);
    }

    if ($action === 'ack' && $method === 'POST') {
        tx_require_replication_auth($config);
        if ($config['node_id'] !== 1) {
            throw new TxApiException(400, 'Only the central node accepts replication acknowledgements.');
        }
        $body = tx_read_json();
        $eventId = filter_var($body['event_id'] ?? null, FILTER_VALIDATE_INT);
        $nodeId = filter_var($body['node_id'] ?? null, FILTER_VALIDATE_INT);
        if ($eventId === false || $eventId < 1 || $nodeId !== 2 && $nodeId !== 3) {
            throw new TxApiException(400, 'event_id and node_id are invalid.');
        }
        tx_ack_event($pdo, $eventId, $nodeId);
        tx_json(['acknowledged' => true]);
    }

    if ($action === 'sync' && $method === 'POST') {
        tx_require_user();
        tx_require_csrf();
        if ($config['node_id'] === 1) {
            $results = tx_push_pending($pdo, $config);
            tx_json(['attempted' => count($results), 'deliveries' => $results]);
        }

        $applied = tx_pull_and_apply($pdo, $config);
        tx_json(['attempted' => $applied, 'message' => 'Shard sync completed.']);
    }

    throw new TxApiException(404, 'Unknown API action.');
} catch (TxApiException $error) {
    tx_json(['error' => $error->getMessage()], $error->httpStatus);
} catch (Throwable $error) {
    error_log($error->__toString());
    tx_json(['error' => 'The request could not be completed. Check the node configuration and application log.'], 500);
}
