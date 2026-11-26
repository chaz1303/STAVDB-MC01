const productsElement = document.querySelector('#products');
const noticeElement = document.querySelector('#notice');
const searchElement = document.querySelector('#search');
let csrfToken = '';
let currentPage = 1;
let currentNodeId = 0;
let syncBusy = false;

async function request(action, options = {}) {
    const response = await fetch(`api.php?action=${encodeURIComponent(action)}${options.query || ''}`, {
        method: options.method || 'GET',
        headers: {
            Accept: 'application/json',
            ...(options.body ? { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken } : {}),
        },
        body: options.body ? JSON.stringify(options.body) : undefined,
    });
    const result = await response.json();
    if (!response.ok) {
        throw new Error(result.error || `Request failed (${response.status})`);
    }
    return result;
}

function showNotice(message, error = false) {
    noticeElement.textContent = message;
    noticeElement.className = error ? 'error' : 'success';
}

async function refreshStatus() {
    const status = await request('status');
    currentNodeId = Number(status.node_id);
    document.querySelector('#node-id').textContent = status.node_id;
    document.querySelector('#product-count').textContent = status.product_count.toLocaleString();
    document.querySelector('#pending-count').textContent = status.pending_replications.toLocaleString();
    document.querySelector('#write-policy').textContent = status.write_policy;
    document.querySelector('#node-summary').textContent = `Node ${status.node_id} · ${status.partition}`;
    renderOutbox(status.pending_events || [], currentNodeId === 1);
}

function renderOutbox(events, visible) {
    const panel = document.querySelector('#outbox-panel');
    const body = document.querySelector('#outbox-events');
    panel.hidden = !visible;
    body.replaceChildren();
    if (events.length === 0) {
        const row = document.createElement('tr');
        const cell = document.createElement('td');
        cell.colSpan = 6;
        cell.textContent = 'No pending replication events.';
        row.append(cell);
        body.append(row);
        return;
    }

    for (const event of events) {
        const row = document.createElement('tr');
        const fields = [
            event.event_id,
            event.product_id,
            `Node ${event.target_node}`,
            event.version,
            event.attempts,
            event.last_error || 'Awaiting delivery',
        ];
        for (const value of fields) {
            const cell = document.createElement('td');
            cell.textContent = String(value);
            row.append(cell);
        }
        body.append(row);
    }
}

function renderProducts(rows) {
    productsElement.replaceChildren();
    for (const product of rows) {
        const row = document.createElement('tr');
        const values = [product.id, product.product_code || '', product.category || '', product.name || ''];
        for (const value of values) {
            const cell = document.createElement('td');
            cell.textContent = value;
            row.append(cell);
        }
        const priceCell = document.createElement('td');
        priceCell.textContent = product.price ?? '—';
        row.append(priceCell);
        const versionCell = document.createElement('td');
        versionCell.textContent = product.version;
        row.append(versionCell);

        const actionCell = document.createElement('td');
        const form = document.createElement('form');
        form.className = 'price-form';
        const input = document.createElement('input');
        input.type = 'number';
        input.min = '0';
        input.step = '0.01';
        input.value = product.price ?? '0.00';
        input.setAttribute('aria-label', `New price for product ${product.id}`);
        const button = document.createElement('button');
        button.textContent = 'Save';
        const formVersion = product.version;
        form.append(input, button);
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            button.disabled = true;
            try {
                const result = await request('write', {
                    method: 'POST',
                    body: {
                        product_id: Number(product.id),
                        expected_version: Number(formVersion),
                        price: input.value,
                    },
                });
                showNotice(
                    result.replicated
                        ? `Product ${result.product_id} updated at version ${result.version} and replicated.`
                        : `Product ${result.product_id} committed centrally; replication is pending: ${result.replication_error}`
                );
                await loadProducts();
                await refreshStatus();
            } catch (error) {
                showNotice(error.message, true);
            } finally {
                button.disabled = false;
            }
        });
        actionCell.append(form);
        row.append(actionCell);
        productsElement.append(row);
    }
}

async function loadProducts() {
    const query = new URLSearchParams({ page: String(currentPage), search: searchElement.value.trim() });
    const result = await request('products', { query: `&${query.toString()}` });
    renderProducts(result.products);
}

async function initialize() {
    try {
        const session = await request('csrf');
        csrfToken = session.csrf_token;
        const auth = await request('session');
        if (auth.authenticated) {
            showApplication();
        }
    } catch (error) {
        document.querySelector('#login-notice').textContent = error.message;
    }
}

function showApplication() {
    document.querySelector('#login-form').hidden = true;
    document.querySelector('#application').hidden = false;
    Promise.all([refreshStatus(), loadProducts()]).catch((error) => showNotice(error.message, true));
    window.setInterval(async () => {
        if (currentNodeId === 1 || syncBusy) {
            return;
        }
        syncBusy = true;
        try {
            const result = await request('sync', { method: 'POST', body: {} });
            if (result.attempted > 0) {
                await Promise.all([refreshStatus(), loadProducts()]);
            }
        } catch (error) {
            showNotice(`Replica refresh pending: ${error.message}`, true);
        } finally {
            syncBusy = false;
        }
    }, 5000);
}

document.querySelector('#login-form').addEventListener('submit', async (event) => {
    event.preventDefault();
    const notice = document.querySelector('#login-notice');
    try {
        const result = await request('login', {
            method: 'POST',
            body: { password: document.querySelector('#app-password').value },
        });
        csrfToken = result.csrf_token;
        showApplication();
    } catch (error) {
        notice.textContent = error.message;
    }
});

document.querySelector('#search-button').addEventListener('click', () => {
    currentPage = 1;
    loadProducts().catch((error) => showNotice(error.message, true));
});
document.querySelector('#next-button').addEventListener('click', () => {
    currentPage += 1;
    loadProducts().catch((error) => showNotice(error.message, true));
});
document.querySelector('#sync-button').addEventListener('click', async () => {
    try {
        const result = await request('sync', { method: 'POST', body: {} });
        showNotice(`Replication retry completed; ${result.attempted} event(s) attempted.`);
        await Promise.all([refreshStatus(), loadProducts()]);
    } catch (error) {
        showNotice(error.message, true);
    }
});

initialize();
