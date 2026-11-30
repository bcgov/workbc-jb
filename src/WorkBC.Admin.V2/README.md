# WorkBC Job Board Admin V2

A PHP + React replacement for the .NET MVC admin site (`WorkBC.Admin`). It is what the `admin`
service in `docker-compose.yml` builds, so CI publishes it as the `jb-admin` image and it runs in the
existing `admin` container on the existing admin host. The old `WorkBC.Admin` project is still in the
repository, unchanged, but is no longer built or deployed.

| | |
|---|---|
| Back end | PHP 8.3, PDO (PostgreSQL), no framework — `src/` |
| Front end | React 18 + TypeScript + Vite, Recharts for charts — `frontend/` |
| Image | `php:8.3.37-apache-bookworm`, port 8080 |
| Local URL | http://localhost:8080 (Docker Compose service `admin`) |

## What it does

Everything the .NET admin does, behind the same three roles (Reporting, Admin, Super Admin):

- **Sign-in** with IDIR through Keycloak (OpenID Connect). Only IDIR accounts listed in `AdminUsers` get in.
- **Dashboard** (new): job seeker and job posting totals, registration and import trends, jobs by region, city, industry and source.
- **Job Seekers**: search, add, edit, view, activate, deactivate, delete, log in as a job seeker, account history, comments (with pinning), record locking.
- **Job Postings**: search, version history, delete (removes the posting from the database and the search index).
- **Reports**: the ten existing reports, each with charts and Excel / CSV / copy / print export.
- **Admin Accounts**: IDIR lookup (Microsoft Graph), add, change account type, delete, record locking.
- **System Settings**: edit text, number, yes/no and HTML settings; saving clears the job board's settings cache in Redis.

## Run it

### Docker Compose

```bash
cd src
docker-compose -f docker-compose.yml -f docker-compose.linux-dev.yml up admin
```

Set `APP_ENV=Development` and `DEV_MODE_BYPASS_ENABLED=true` in `src/.env` to skip IDIR sign-in locally.
The bypass only works when the browser talks to `localhost` directly; a request that came through a proxy
or load balancer is never treated as local.

### Without Docker

```bash
cd src/WorkBC.Admin.V2
cp .env.example .env            # fill in the database settings
composer install
(cd frontend && npm ci && npm run build)
php -S localhost:8080 -t public public/index.php
```

For front-end work run `npm run dev` in `frontend/` (http://localhost:5173/app/); it proxies `/api`,
`/account` and `/signin-oidc` to the PHP server on port 8080 (override with `ADMIN_V2_BACKEND`).

### Tests

```bash
php tests/run_tests.php         # no database needed
(cd frontend && npm run typecheck)
```

## Configuration

All settings are environment variables; `.env.example` lists every one with an explanation.

Each setting also falls back to the variable the .NET admin used, so the image starts with the
configmap and secret the `admin` container already has and no deployment change is needed:

| Setting | .NET variable used when the PHP one is not set |
|---|---|
| `APP_ENV` | `ASPNETCORE_ENVIRONMENT` |
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` | `ConnectionStrings__DefaultConnection` (Npgsql string) |
| `ELASTIC_URL`, `ELASTIC_USER`, `ELASTIC_PASSWORD` | `ConnectionStrings__ElasticSearchServer`, `IndexSettings__ElasticUser`, `IndexSettings__ElasticPassword` |
| `USE_REDIS_CACHE`, `REDIS_URL` | `AppSettings__UseRedisCache`, `ConnectionStrings__Redis` (StackExchange string) |
| `JB_SEARCH_URL`, `JB_ACCOUNT_URL`, `ADMIN_LOCK_HOURS` | `AppSettings__JbSearchUrl`, `AppSettings__JbAccountUrl`, `AppSettings__AdminLockHours` |
| `KEYCLOAK_DOMAIN`, `KEYCLOAK_REALM`, `KEYCLOAK_CLIENT_ID`, `KEYCLOAK_CLIENT_SECRET` | `Keycloak__Domain`, `Keycloak__Realm`, `Keycloak__ClientId`, `Keycloak__ClientSecret` |
| `AZURE_TENANT_ID`, `AZURE_CLIENT_ID`, `AZURE_CLIENT_CERTIFICATE` | `AzureAdSettings__TenantId`, `AzureAdSettings__ClientId`, `AzureAdSettings__ClientCertificate` |
| `PROXY_USE`, `PROXY_HOST`, `PROXY_PORT` | `ProxySettings__UseProxy`, `ProxySettings__ProxyHost`, `ProxySettings__ProxyPort` |

Sign-in uses the same Keycloak client and the same callback, `https://<admin-host>/signin-oidc`,
as the .NET admin, so the redirect URI already registered for an environment keeps working.

Sessions are stored in Redis when the Redis cache is enabled and reachable. Otherwise they are files
inside the container, which needs a single replica or session affinity on the load balancer.

The image does not apply database migrations (the .NET admin did at start-up). The deploy workflows
run the `jb-migrate` job for that.

## Layout

```
public/index.php      front controller (API + serves the built React app from public/app)
src/App.php           wiring, routes, role and CSRF checks
src/Auth              Keycloak sign-in, session, roles
src/Controllers       one per area
src/Services          business logic ported from the .NET services
src/Support           Excel writer, Graph and Elasticsearch clients, report pivot helper
resources/sql         report queries, kept as in the .NET Dapper services so they can be diffed
frontend/src          React app (pages/, components/)
docker/apache.conf    Apache virtual host used by the image
tests/run_tests.php   unit checks
```

## API

JSON under `/api`. Every non-GET request needs the `X-CSRF-Token` header (the token comes from `GET /api/me`).
Errors are `{ "error": "...", "fieldErrors": { ... } }` with 401 (not signed in), 403 (role or CSRF),
409 (conflict), 422 (validation) or 423 (record locked by another admin). `GET /health` is the liveness probe.

## Differences from the .NET admin

- The landing page is the new dashboard.
- Job seeker search is case-insensitive.
- Changing only the employment-group checkboxes is now recorded in the account history.
- Changing a job seeker's email to one already in use is rejected.
- An admin cannot delete their own admin account.
- Sign-out is a POST, so a link on another site cannot sign an admin out.
