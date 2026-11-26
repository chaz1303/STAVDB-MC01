<?php
declare(strict_types=1);

$nodeId = getenv('NODE_ID') ?: '1';
$validNode = in_array($nodeId, ['1', '2', '3'], true) ? $nodeId : 'unknown';
?><!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Distributed Transactions - Node <?= htmlspecialchars($validNode, ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<main>
    <form id="login-form" class="login-panel">
        <h1>Sign in</h1>
        <label for="app-password">Demo password</label>
        <input id="app-password" type="password" autocomplete="current-password" required>
        <button type="submit">Sign in</button>
        <p id="login-notice" role="status"></p>
    </form>
    <div id="application" hidden>
    <header>
        <div>
            <p class="eyebrow">MCO2 · Transaction Management</p>
            <h1>Distributed Product Catalog</h1>
            <p id="node-summary">Connecting to node…</p>
        </div>
        <button id="sync-button" type="button">Retry replication</button>
    </header>
    <section class="status-grid" aria-live="polite">
        <article><span>Node</span><strong id="node-id">—</strong></article>
        <article><span>Local products</span><strong id="product-count">—</strong></article>
        <article><span>Pending replication</span><strong id="pending-count">—</strong></article>
        <article><span>Write policy</span><strong id="write-policy">—</strong></article>
    </section>
    <section id="outbox-panel" class="panel outbox-panel" hidden>
        <h2>Central replication outbox</h2>
        <p>Committed updates remain here until the owning shard acknowledges delivery.</p>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Event</th><th>Product</th><th>Target</th><th>Version</th><th>Attempts</th><th>Last error</th></tr></thead>
                <tbody id="outbox-events"></tbody>
            </table>
        </div>
    </section>
    <section class="panel">
        <div class="toolbar">
            <label for="search">Find product</label>
            <input id="search" type="search" placeholder="ID, name, or product code">
            <button id="search-button" type="button">Search</button>
            <button id="next-button" type="button" class="secondary">Next page</button>
        </div>
        <p id="notice" role="status"></p>
        <div class="table-wrap">
            <table>
                <thead><tr><th>ID</th><th>Code</th><th>Category</th><th>Product</th><th>Price</th><th>Version</th><th>Update price</th></tr></thead>
                <tbody id="products"></tbody>
            </table>
        </div>
    </section>
    <p class="footnote">Writes are serialized by Node 1. If Node 1 is unavailable, shard writes are rejected. Replication failures after a central commit remain queued for retry.</p>
    </div>
</main>
<script src="app.js" defer></script>
</body>
</html>
