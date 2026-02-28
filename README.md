# Puntu API – CORE Gateway & domain popup

PHP client and REST API for the **CORE Gateway (CPP)** Payload 2.0, plus an Entri-style **domain popup** to search, buy, manage, and configure DNS for domains.

## Contents

- **`src/CoreGatewayClient.php`** – CORE Gateway API client (domain, contact, host, zone).
- **`public/`** – REST API (`index.php`) and domain popup UI (`index.html`, `router.php`).
- **`src/sample.php`** / **`src/sample_extended.php`** – CLI samples using the client.

## Environment

Set these (or rely on defaults for eval):

| Variable | Description | Default |
|----------|-------------|--------|
| `CORE_MEMBER_ID` | CORE member ID (e.g. `CORE-703`) | `CORE-703` |
| `CORE_ATP` | Authentication token (ATP) | *(none)* |
| `CORE_CLIENT_NAME` | Client name for transaction.id | `puntu-api` |
| `CORE_PRODUCTION` | Use production gateway (`true`/`false`) | `false` |
| `CORE_PROVIDER_CHAIN_SPEC` | Billing/provider chain spec (for domain/contact create) | *(none)* |
| `CORE_PROVIDER_CHAIN_TYPE` | Provider chain type (e.g. `billing`) | `billing` |
| `CORE_DEFAULT_NS1` | Default nameserver 1 when user leaves it empty (avoids "Required parameter missing" for TLDs that require NS) | *(none)* |
| `CORE_DEFAULT_NS2` | Default nameserver 2 when user leaves it empty | *(none)* |

Get your ATP from the [CORE eval Control Panel](https://cpng-eval.corenic.net/#/client/edit/703) (or production equivalent). For **domain purchase** and **contact create**, many registries require a **provider chain** (billing/product setup). If you see "Object does not exist" when buying a domain, get your provider chain spec from the CORE Control Panel and set `CORE_PROVIDER_CHAIN_SPEC` (and optionally `CORE_PROVIDER_CHAIN_TYPE`) in the environment.

## Run the domain popup and API

### Option 1: PHP built-in server (local)

From the project root:

```bash
php -S localhost:8000 -t public public/router.php
```

Then open **http://localhost:8000** in a browser. Click **Add domain** to open the modal (Search → Buy → Manage → DNS).

- **API base:** `http://localhost:8000/api/`
- **Popup:** `http://localhost:8000/`

### Option 2: Docker

Build and run with the router and popup:

```bash
docker compose up --build
```

Then open **http://localhost:8000** (if you map port 8000 in `docker-compose.yml`; see below).

To map the port, add to `docker-compose.yml`:

```yaml
services:
  app:
    build: .
    ports:
      - "8000:8000"
    volumes:
      - ./src:/app/src
      - ./public:/app/public
    environment:
      - CORE_MEMBER_ID=${CORE_MEMBER_ID:-CORE-703}
      - CORE_ATP=${CORE_ATP}
      - CORE_CLIENT_NAME=${CORE_CLIENT_NAME:-puntu-api}
      - CORE_PRODUCTION=${CORE_PRODUCTION:-false}
    command: php -S 0.0.0.0:8000 -t public public/router.php
```

Run with: `CORE_ATP=your-atp docker compose up`.

## API endpoints

All return JSON. `success: true` and `result.code: 10000` indicate success.

- **POST** `/api/domain/check` – Check availability. Body: `{ "domains": ["example.com"], "registryId": ".com" }`
- **POST** `/api/contact/create` – Create contact. Body: `{ "registryId": ".com", "contact": { "name", "email", "organization", "address", "city", "state", "postalcode", "countrycode", "phone" } }`
- **POST** `/api/domain/create` – Register domain. Body: `{ "domainName", "registryId", "periodValue", "periodUnit", "contact", "ns1?", "ns2?" }`
- **GET** `/api/domain/inquire?name=example.com&registryId=.com`
- **POST** `/api/domain/renew` – Body: `{ "domainName", "registryId", "periodValue", "periodUnit" }`
- **POST** `/api/domain/delete` – Body: `{ "domainName", "registryId" }`
- **POST** `/api/domain/modify` – Update nameservers. Body: `{ "domainName", "registryId", "ns1", "ns2" }`
- **POST** `/api/zone/create` – Body: `{ "zoneId", "domainName", "ns1?", "ns2?", "records?" }`
- **GET** `/api/zone/inquire?zoneId=...`
- **POST** `/api/zone/modify` – Body: `{ "zoneId", "records": ["www IN A 1.2.3.4", ...] }`
- **POST** `/api/zone/delete` – Body: `{ "zoneId" }`

## Zone / DNS support

Zone (DNS record) APIs depend on your CORE member and registry. If zone.inquire or zone.modify is not supported for a TLD, use **domain.modify** to set nameservers and configure DNS at your DNS provider instead.

## Run CLI samples

```bash
php src/sample.php
php src/sample_extended.php
```

With Docker (includes curl):

```bash
docker compose run --rm app php src/sample.php
docker compose run --rm app php src/sample_extended.php
```
