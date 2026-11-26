<?php
declare(strict_types=1);

final class TestClient
{
    private string $cookieFile;
    private string $csrfToken;

    public function __construct(public readonly string $baseUrl)
    {
        $cookieFile = tempnam(sys_get_temp_dir(), 'tx-cookie-');
        if (!is_string($cookieFile)) {
            throw new RuntimeException('Unable to create a temporary HTTP cookie file.');
        }
        $this->cookieFile = $cookieFile;
        $response = $this->request('csrf');
        if ($response['status'] !== 200 || !isset($response['data']['csrf_token'])) {
            throw new RuntimeException("Cannot initialize app session at {$baseUrl}.");
        }
        $this->csrfToken = $response['data']['csrf_token'];
        $password = getenv('APP_PASSWORD') ?: '';
        if ($password === '') {
            throw new RuntimeException('Set APP_PASSWORD to the shared demo login password.');
        }
        $login = $this->request('login', 'POST', ['password' => $password]);
        if ($login['status'] !== 200 || !isset($login['data']['csrf_token'])) {
            $reason = $login['data']['error'] ?? 'Unexpected login response.';
            throw new RuntimeException("Cannot sign in to {$baseUrl} (HTTP {$login['status']}): {$reason}");
        }
        $this->csrfToken = $login['data']['csrf_token'];
    }

    public function handle(string $action, string $method = 'GET', array $body = [], array $query = []): CurlHandle
    {
        $url = $this->baseUrl . '/api.php?action=' . rawurlencode($action);
        if ($query !== []) {
            $url .= '&' . http_build_query($query);
        }
        $headers = ['Accept: application/json'];
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_COOKIEFILE => $this->cookieFile,
            CURLOPT_COOKIEJAR => $this->cookieFile,
            CURLOPT_HTTPHEADER => $headers,
        ];
        if ($method === 'POST') {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_THROW_ON_ERROR);
            $options[CURLOPT_HTTPHEADER] = [
                'Accept: application/json',
                'Content-Type: application/json',
                'X-CSRF-Token: ' . $this->csrfToken,
            ];
        }
        $handle = curl_init();
        if ($handle === false) {
            throw new RuntimeException('Unable to initialize cURL.');
        }
        curl_setopt_array($handle, $options);
        return $handle;
    }

    public function request(string $action, string $method = 'GET', array $body = [], array $query = []): array
    {
        $handle = $this->handle($action, $method, $body, $query);
        $raw = curl_exec($handle);
        if ($raw === false) {
            $message = curl_error($handle);
            unset($handle);
            throw new RuntimeException("Request to {$this->baseUrl} failed: {$message}");
        }
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        unset($handle);
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new RuntimeException("Node returned invalid JSON (HTTP {$status}).");
        }
        return ['status' => $status, 'data' => $data];
    }

    public function close(): void
    {
        if (is_file($this->cookieFile)) {
            unlink($this->cookieFile);
        }
    }
}

function assert_test(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function product(TestClient $client, int $productId): array
{
    $response = $client->request('products', 'GET', [], ['search' => (string) $productId]);
    assert_test($response['status'] === 200, 'Could not read the selected product.');
    foreach ($response['data']['products'] as $row) {
        if ((int) $row['id'] === $productId) {
            return $row;
        }
    }
    throw new RuntimeException("Product {$productId} is absent from the requested node.");
}

function response_product(array $response, int $productId): array
{
    foreach (($response['data']['products'] ?? []) as $row) {
        if ((int) $row['id'] === $productId) {
            return $row;
        }
    }
    throw new RuntimeException("Concurrent read did not return product {$productId}.");
}

function run_concurrent(array $handles): array
{
    $multi = curl_multi_init();
    foreach ($handles as $handle) {
        curl_multi_add_handle($multi, $handle);
    }
    do {
        $result = curl_multi_exec($multi, $running);
        if ($result === CURLM_CALL_MULTI_PERFORM) {
            continue;
        }
        if ($running > 0) {
            if (curl_multi_select($multi, 1.0) === -1) {
                usleep(100000);
            }
        }
    } while ($running > 0 && $result === CURLM_OK);

    $responses = [];
    foreach ($handles as $handle) {
        $raw = curl_multi_getcontent($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $responses[] = [
            'status' => $status,
            'data' => is_string($raw) ? json_decode($raw, true) : null,
        ];
        curl_multi_remove_handle($multi, $handle);
        unset($handle);
    }
    curl_multi_close($multi);
    return $responses;
}

function sync_node(TestClient $client): void
{
    $response = $client->request('sync', 'POST', []);
    assert_test($response['status'] === 200, 'Node synchronization failed.');
}

function update_body(int $productId, array $row, string $price): array
{
    return [
        'product_id' => $productId,
        'expected_version' => (int) $row['version'],
        'price' => $price,
    ];
}

function next_price(array $row, int $amount = 1): string
{
    return number_format((float) $row['price'] + $amount / 100, 2, '.', '');
}

function pause_for_operator(string $message): void
{
    fwrite(STDOUT, $message . PHP_EOL . 'Press Enter when ready: ');
    fgets(STDIN);
}

function wait_until_available(TestClient $client): void
{
    for ($attempt = 0; $attempt < 30; $attempt++) {
        try {
            if ($client->request('status')['status'] === 200) {
                return;
            }
        } catch (Throwable $error) {
            usleep(1000000);
        }
        usleep(1000000);
    }
    throw new RuntimeException("Node did not recover at {$client->baseUrl} within 60 seconds.");
}

function log_result(string $path, string $case, int $iteration, string $status, array $details): void
{
    $record = [
        'timestamp' => gmdate(DATE_ATOM),
        'case' => $case,
        'iteration' => $iteration,
        'status' => $status,
        'details' => $details,
    ];
    file_put_contents($path, json_encode($record, JSON_THROW_ON_ERROR) . PHP_EOL, FILE_APPEND | LOCK_EX);
    fwrite(STDOUT, "{$case} run {$iteration}: {$status}\n");
}

$clients = [];
try {
    $urls = [
        1 => getenv('NODE1_URL') ?: '',
        2 => getenv('NODE2_URL') ?: '',
        3 => getenv('NODE3_URL') ?: '',
    ];
    foreach ($urls as $nodeId => $url) {
        if ($url === '') {
            throw new RuntimeException("Set NODE{$nodeId}_URL before running the integration tests.");
        }
        $clients[$nodeId] = new TestClient(rtrim($url, '/'));
    }
    $productId = filter_var(getenv('TEST_PRODUCT_ID') ?: null, FILTER_VALIDATE_INT);
    if ($productId === false || $productId < 1) {
        throw new RuntimeException('Set TEST_PRODUCT_ID to a product present in the source dataset.');
    }
    $ownerId = $productId % 2 === 0 ? 2 : 3;
    $logPath = getenv('TEST_LOG') ?: __DIR__ . '/results.jsonl';
    if (!is_dir(dirname($logPath)) && !mkdir(dirname($logPath), 0775, true) && !is_dir(dirname($logPath))) {
        throw new RuntimeException('Unable to create the test log directory.');
    }

    for ($iteration = 1; $iteration <= 3; $iteration++) {
        sync_node($clients[1]);
        sync_node($clients[$ownerId]);
        $centralRow = product($clients[1], $productId);
        $shardRow = product($clients[$ownerId], $productId);
        assert_test(
            (int) $centralRow['version'] === (int) $shardRow['version']
                && (string) $centralRow['price'] === (string) $shardRow['price'],
            'Central and owning shard differ before the test run.'
        );

        $readResults = run_concurrent([
            $clients[1]->handle('products', 'GET', [], ['search' => (string) $productId]),
            $clients[$ownerId]->handle('products', 'GET', [], ['search' => (string) $productId]),
        ]);
        assert_test($readResults[0]['status'] === 200 && $readResults[1]['status'] === 200, 'Concurrent reads failed.');
        $centralRead = response_product($readResults[0], $productId);
        $shardRead = response_product($readResults[1], $productId);
        assert_test(
            (int) $centralRead['version'] === (int) $shardRead['version']
                && (string) $centralRead['price'] === (string) $shardRead['price'],
            'Concurrent readers observed different product versions.'
        );
        log_result($logPath, 'step3-case1-concurrent-reads', $iteration, 'passed', [
            'product_id' => $productId,
            'node_ids' => [1, $ownerId],
            'versions' => [(int) $centralRead['version'], (int) $shardRead['version']],
        ]);

        $writeBody = update_body($productId, $centralRow, next_price($centralRow, $iteration));
        $readWriteResults = run_concurrent([
            $clients[1]->handle('products', 'GET', [], ['search' => (string) $productId]),
            $clients[$ownerId]->handle('products', 'GET', [], ['search' => (string) $productId]),
            $clients[1]->handle('write', 'POST', $writeBody),
        ]);
        assert_test(
            $readWriteResults[0]['status'] === 200
                && $readWriteResults[1]['status'] === 200
                && $readWriteResults[2]['status'] === 200,
            'Concurrent update with readers did not complete successfully.'
        );
        sync_node($clients[1]);
        sync_node($clients[$ownerId]);
        $centralRow = product($clients[1], $productId);
        $shardRow = product($clients[$ownerId], $productId);
        assert_test(
            (int) $centralRow['version'] === (int) $shardRow['version']
                && (string) $centralRow['price'] === (string) $shardRow['price'],
            'Replicas did not converge after the concurrent update.'
        );
        log_result($logPath, 'step3-case2-write-with-concurrent-reads', $iteration, 'passed', [
            'product_id' => $productId,
            'writer_status' => $readWriteResults[2]['status'],
            'result_version' => (int) $centralRow['version'],
            'result_price' => $centralRow['price'],
        ]);

        $version = (int) $centralRow['version'];
        $conflictA = [
            'product_id' => $productId,
            'expected_version' => $version,
            'price' => next_price($centralRow, $iteration + 10),
        ];
        $conflictB = [
            'product_id' => $productId,
            'expected_version' => $version,
            'price' => next_price($centralRow, $iteration + 20),
        ];
        $conflictResults = run_concurrent([
            $clients[1]->handle('write', 'POST', $conflictA),
            $clients[$ownerId]->handle('write', 'POST', $conflictB),
        ]);
        $statuses = [$conflictResults[0]['status'], $conflictResults[1]['status']];
        sort($statuses);
        assert_test($statuses === [200, 409], 'Conflicting writes did not yield one commit and one stale-version rejection.');
        sync_node($clients[1]);
        sync_node($clients[$ownerId]);
        $centralRow = product($clients[1], $productId);
        $shardRow = product($clients[$ownerId], $productId);
        assert_test(
            (int) $centralRow['version'] === $version + 1
                && (int) $centralRow['version'] === (int) $shardRow['version']
                && (string) $centralRow['price'] === (string) $shardRow['price'],
            'Conflicting-write result or replica version is inconsistent.'
        );
        log_result($logPath, 'step3-case3-conflicting-writes', $iteration, 'passed', [
            'product_id' => $productId,
            'response_statuses' => $statuses,
            'final_version' => (int) $centralRow['version'],
            'final_price' => $centralRow['price'],
        ]);

        if (getenv('SKIP_FAILURE_TESTS') === '1') {
            continue;
        }

        $beforeFailure = product($clients[$ownerId], $productId);
        $failedWrite = update_body($productId, $beforeFailure, next_price($beforeFailure, $iteration + 30));
        pause_for_operator("Step 4 cases 1-2, run {$iteration}: stop Node 1's web service.");
        $failureResponse = $clients[$ownerId]->request('write', 'POST', $failedWrite);
        assert_test($failureResponse['status'] === 503, 'Shard write was not rejected while Node 1 was unavailable.');
        $afterFailure = product($clients[$ownerId], $productId);
        assert_test(
            (int) $beforeFailure['version'] === (int) $afterFailure['version']
                && (string) $beforeFailure['price'] === (string) $afterFailure['price'],
            'Rejected central-outage write changed the local shard.'
        );
        log_result($logPath, 'step4-case1-shard-write-rejected-central-unavailable', $iteration, 'passed', [
            'response_status' => $failureResponse['status'],
            'local_version_unchanged' => true,
        ]);
        pause_for_operator("Step 4 cases 1-2, run {$iteration}: restart Node 1's web service.");
        wait_until_available($clients[1]);
        $retryResponse = $clients[$ownerId]->request('write', 'POST', $failedWrite);
        assert_test($retryResponse['status'] === 200, 'The write could not be retried after Node 1 recovered.');
        sync_node($clients[$ownerId]);
        $centralRow = product($clients[1], $productId);
        $shardRow = product($clients[$ownerId], $productId);
        assert_test(
            (int) $centralRow['version'] === (int) $shardRow['version']
                && (string) $centralRow['price'] === (string) $shardRow['price'],
            'Replicas did not converge after central recovery and retry.'
        );
        log_result($logPath, 'step4-case2-central-recovery-and-retry', $iteration, 'passed', [
            'retry_status' => $retryResponse['status'],
            'final_version' => (int) $centralRow['version'],
        ]);

        $centralRow = product($clients[1], $productId);
        $shardRow = product($clients[$ownerId], $productId);
        $pendingUpdate = update_body($productId, $centralRow, next_price($centralRow, $iteration + 40));
        pause_for_operator("Step 4 cases 3-4, run {$iteration}: stop Node {$ownerId}'s web service.");
        $pendingResponse = $clients[1]->request('write', 'POST', $pendingUpdate);
        assert_test(
            $pendingResponse['status'] === 200 && ($pendingResponse['data']['replicated'] ?? true) === false,
            'Central commit did not report the failed shard delivery.'
        );
        $centralStatus = $clients[1]->request('status');
        assert_test(
            (int) ($centralStatus['data']['pending_replications'] ?? 0) > 0,
            'Failed shard delivery was not retained in the central outbox.'
        );
        log_result($logPath, 'step4-case3-central-to-shard-delivery-failure', $iteration, 'passed', [
            'central_commit_version' => $pendingResponse['data']['version'],
            'pending_replications' => (int) $centralStatus['data']['pending_replications'],
        ]);
        pause_for_operator("Step 4 cases 3-4, run {$iteration}: restart Node {$ownerId}'s web service.");
        wait_until_available($clients[$ownerId]);
        sync_node($clients[1]);
        sync_node($clients[$ownerId]);
        $centralRow = product($clients[1], $productId);
        $shardRow = product($clients[$ownerId], $productId);
        $centralStatus = $clients[1]->request('status');
        assert_test(
            (int) $centralRow['version'] === (int) $shardRow['version']
                && (string) $centralRow['price'] === (string) $shardRow['price']
                && (int) $centralStatus['data']['pending_replications'] === 0,
            'Shard recovery did not deliver the queued central event.'
        );
        log_result($logPath, 'step4-case4-shard-recovery-and-replay', $iteration, 'passed', [
            'product_id' => $productId,
            'final_version' => (int) $centralRow['version'],
            'pending_replications' => (int) $centralStatus['data']['pending_replications'],
        ]);
    }

    $summary = getenv('SKIP_FAILURE_TESTS') === '1'
        ? 'All concurrency scenarios passed; failure/recovery scenarios were skipped.'
        : 'All integration scenarios passed.';
    fwrite(STDOUT, "{$summary} Results: {$logPath}\n");
} catch (Throwable $error) {
    if (isset($logPath)) {
        log_result($logPath, 'integration-suite', isset($iteration) ? $iteration : 0, 'failed', [
            'error' => $error->getMessage(),
        ]);
    }
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
} finally {
    foreach ($clients as $client) {
        $client->close();
    }
}
