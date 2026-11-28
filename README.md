# Laravel Order Workflow

A small JSON API for ordering fictional products. It demonstrates three rules that matter when requests race or clients retry. Stock must stay available to only one buyer, orders must follow an explicit lifecycle, and retrying a successful command must preserve its original result without repeating its effects.

## Features

- Create orders with stock reservations, confirm them, and restore stock on cancellation.
- Replay successful commands using idempotency keys and stored responses.

## Run locally

Use PHP 8.4.1 or later, Composer, and PDO SQLite.

```bash
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate --seed
php artisan serve --host=127.0.0.1
```

The seed creates Copper Kite (ID 1, stock 10) and Paper Lantern (ID 2, stock 3). Use the open demo routes on localhost.

## Lifecycle

```mermaid
stateDiagram-v2
    [*] --> Pending: Create and reserve stock
    Pending --> Confirmed: Confirm
    Pending --> Cancelled: Cancel and restore stock
    Confirmed --> Cancelled: Cancel and restore stock
    Cancelled --> [*]
```

The first request to create an order reserves stock immediately. Confirmation preserves the reservation. Cancellation releases it, and the cancelled state is terminal.

## API

Every operation requires an `Idempotency-Key` header with 1–128 ASCII letters, digits, dots, underscores, or hyphens. Use a new key for each distinct operation and retain it for retries.

| Method and path | Input | Success |
| --- | --- | --- |
| `POST /api/orders` | JSON with `customer` and a list of 1–20 items. Each item has a unique positive integer `product_id` and an integer `quantity` from 1–1000. | `201`, pending order |
| `POST /api/orders/{order}/confirm` | No body | `200`, confirmed order |
| `POST /api/orders/{order}/cancel` | No body | `200`, cancelled order |

```bash
curl -i http://127.0.0.1:8000/api/orders \
  -H 'Content-Type: application/json' -H 'Idempotency-Key: demo-create-1' \
  -d '{"customer":"Ada Finch","items":[{"product_id":1,"quantity":2},{"product_id":2,"quantity":1}]}'

curl -i -X POST http://127.0.0.1:8000/api/orders/1/confirm \
  -H 'Idempotency-Key: demo-confirm-1'

curl -i -X POST http://127.0.0.1:8000/api/orders/1/cancel \
  -H 'Idempotency-Key: demo-cancel-1'
```

Success returns the order under `data` with its ID, customer, status, and lines. Errors use `error.code` and `error.message`. A `422 invalid_request` also includes `error.fields`. Unknown products or orders return `404`. Insufficient stock, an invalid transition, or a key used with different intent returns `409`.

## Architecture

```mermaid
flowchart LR
    HTTP[Orders API] --> Request[Form Request]
    Request --> Controller[OrderController]
    Controller --> Workflow[OrderWorkflow]
    Workflow --> Operation[IdempotentOperation]
    Operation -->|One transaction| DB[(Orders, stock, and operation records)]
```

- Form Requests validate inputs. The constructor-injected controller delegates to `OrderWorkflow` and shapes the HTTP response.
- `OrderWorkflow` enforces the enum's lifecycle. Creation acquires product locks in ascending ID order where supported and guards each decrement against the available quantity. A transition locks the order before checking its status. Cancellation restores stock with atomic product updates in the same order.
- `IdempotentOperation` owns the transaction. Its first write claims or locks a unique hashed key. Business changes and the successful response snapshot commit together. Any failure rolls back the key claim and stock changes. The transaction may retry recognized concurrency errors.
- The request fingerprint includes the operation and its normalized inputs. Reordered lines represent the same intent. A matching key replays the original status and response, even after a later transition. Failed operations can be retried with the same key because they leave no committed record.

## Database design

| Table | Role |
| --- | --- |
| `products` | Fictional product names and remaining stock |
| `orders` | Customer label and current lifecycle status |
| `order_items` | Reserved quantities with foreign keys and one line per product per order |
| `order_operations` | Unique key hash, request fingerprint, and saved success response |

## Tests and trade-offs

```bash
composer test
```

The suite uses in-memory SQLite and exercises the HTTP routes, repeated commands, insufficient stock, rollback, and both cancellation paths. SQLite serializes writes across the database and does not implement row-level `SELECT … FOR UPDATE` behavior. The project also provides a MySQL/InnoDB connection. Set `DB_CONNECTION=mysql` plus `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD` to use an isolated MySQL database with PDO MySQL. Validate row locks and deadlock behavior on that engine before relying on them.

- Keys are global in this single-tenant demo and successful snapshots are retained indefinitely. A deployed service would need caller-scoped keys and a retention policy.
- Pending and confirmed orders retain their reservation until cancellation. The demo has no reservation expiry, fulfillment, payment processing, or customer accounts.
- `order_operations` stores successful order data, including the customer label, to replay the historical response. Use fictional data in the demo.
