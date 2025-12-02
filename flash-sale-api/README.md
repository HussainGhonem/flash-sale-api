# High-Concurrency Flash Sale API (Laravel)

This project implements a high-concurrency flash sale API using Laravel 11/12 (latest stable), MySQL with InnoDB, and Redis for caching and queues.

## Core Requirements Implemented:

- **Product Endpoint**: `GET /api/products/{id}` returns product details and accurate available stock, with caching for performance.
- **Create Hold**: `POST /api/holds` creates a temporary reservation, reducing available stock, using database transactions and locking for concurrency safety.
- **Create Order**: `POST /api/orders` creates an order based on a hold, marking the hold as used.
- **Payment Webhook**: `POST /api/payments/webhook` handles payment results, supports idempotency, out-of-order delivery, and updates order/hold statuses.
- **Hold Expiry**: Expired holds automatically release stock via a scheduled queued job.

## Assumptions and Invariants:

- **Laravel Version**: Assumed Laravel 11/12 (latest stable) features are available.
- **Database**: MySQL with InnoDB engine is used, supporting transactions and row-level locking.
- **Cache/Queue**: Redis is assumed for both cache and queue drivers for optimal performance and concurrency handling.
- **Hold Expiry Duration**: Holds expire exactly after 2 minutes.
- **Idempotency Keys**: `idempotency_key` in the payment webhook is unique per webhook request.
- **Single Product**: For simplicity, the application primarily focuses on a single product for the flash sale.

## Setup Instructions:

1.  **Clone the repository:**
    ```bash
    git clone <repository-url>
    cd flash-sale-api
    ```

2.  **Install Composer dependencies:**
    ```bash
    composer install
    ```

3.  **Configure Environment Variables:**
    Copy the `.env.example` file to `.env` and update the database and Redis connection details.
    ```bash
    cp .env.example .env
    php artisan key:generate
    ```
    Ensure your `.env` file has database credentials set up for MySQL, and Redis configured for `CACHE_DRIVER` and `QUEUE_CONNECTION`.

    ```dotenv
    DB_CONNECTION=mysql
    DB_HOST=127.0.0.1
    DB_PORT=3306
    DB_DATABASE=flash_sale
    DB_USERNAME=root
    DB_PASSWORD=

    CACHE_DRIVER=redis
    QUEUE_CONNECTION=redis

    REDIS_HOST=127.0.0.1
    REDIS_PASSWORD=null
    REDIS_PORT=6379
    ```

4.  **Run Database Migrations and Seed the Product:**
    ```bash
    php artisan migrate --seed
    ```
    This will create the necessary tables and seed a single product (ID 1, Name: "Flash Sale Item", Price: $10.00, Stock: 100).

5.  **Start the Queue Worker:**
    In a separate terminal, start the queue worker to process jobs (e.g., `ReleaseExpiredHolds`):
    ```bash
    php artisan queue:work
    ```

6.  **Run the Scheduler (for hold expiry job):**
    To enable the `ReleaseExpiredHolds` job to run periodically, you need to configure your server's cron job to call the Laravel scheduler every minute:
    ```bash
    * * * * * cd /path-to-your-project && php artisan schedule:run >> /dev/null 2>&1
    ```
    (Replace `/path-to-your-project` with the actual path to your `flash-sale-api` directory.)

7.  **Start the Laravel Development Server:**
    ```bash
    php artisan serve
    ```
    The API will be available at `http://127.0.0.1:8000/api/`.

## API Endpoints:

### Get Product Details
`GET /api/products/{id}`

**Example Request:**
```bash
curl http://127.0.0.1:8000/api/products/1
```

**Example Response (Success):**
```json
{
    "id": 1,
    "name": "Flash Sale Item",
    "price": "10.00",
    "available_stock": 100
}
```

### Create Hold
`POST /api/holds`

**Request Body:**
```json
{
    "product_id": 1,
    "qty": 1
}
```

**Example Request:**
```bash
curl -X POST -H "Content-Type: application/json" -d "{\"product_id\": 1, \"qty\": 1}" http://127.0.0.1:8000/api/holds
```

**Example Response (Success):**
```json
{
    "hold_id": "some-uuid-string",
    "expires_at": "2023-10-27T10:30:00.000000Z"
}
```

### Create Order
`POST /api/orders`

**Request Body:**
```json
{
    "hold_id": "some-uuid-string"
}
```

**Example Request:**
```bash
curl -X POST -H "Content-Type: application/json" -d "{\"hold_id\": \"some-uuid-string\"}" http://127.0.0.1:8000/api/orders
```

**Example Response (Success):**
```json
{
    "order_id": 1,
    "status": "pending"
}
```

### Payment Webhook
`POST /api/payments/webhook`

**Request Body:**
```json
{
    "order_id": 1,
    "status": "success",
    "idempotency_key": "unique-webhook-identifier"
}
```

**Example Request:**
```bash
curl -X POST -H "Content-Type: application/json" -d "{\"order_id\": 1, \"status\": \"success\", \"idempotency_key\": \"unique-webhook-identifier\"}" http://127.0.0.1:8000/api/payments/webhook
```

**Example Response (Success):**
```json
{
    "message": "Order paid successfully",
    "order_id": 1,
    "status": "paid"
}
```

## Running Tests:

To run the automated tests, execute the following command from the project root:

```bash
php artisan test
```

## Logging and Metrics:

- **Logs**: Structured logs are written to `storage/logs/laravel.log` by default. You can configure logging channels in `config/logging.php`.
- **Metrics**: Basic metrics are captured via `Log::info` calls at critical points in the application (e.g., hold creation, order creation, webhook processing, duplicate webhook detection, hold expiry). You would typically integrate these logs with a log aggregation system (e.g., ELK stack) and a monitoring solution (e.g., Prometheus/Grafana) for real-time dashboards and alerts.
