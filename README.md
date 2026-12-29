#  Getting Started

[![Lifecycle:Maturing](https://img.shields.io/badge/Lifecycle-Maturing-007EC6)](https://github.com/bcgov/workbc-main)

# Code Structure

See [Workstation_Setup.md](docs/Workstation_Setup.md) for instructions related to developer workstation setup.
See [Linux_Setup.md](docs/Linux_Setup.md) for instructions related to Linux developer setup.

## Repository layout

```
src/
├── admin/                     Job Board admin site (PHP 8.3 API + React/Vite SPA)
├── importers/
│   ├── federal/               jobbank.gc.ca XML feed → ImportedJobsFederal + Jobs (PHP)
│   └── innovibe/              Innovibe API → ImportedJobsWanted + Jobs (PHP)
├── indexers/
│   ├── federal/               ImportedJobsFederal → Elasticsearch jobs_en / jobs_fr (PHP)
│   └── innovibe/              ImportedJobsWanted → Elasticsearch jobs_en (PHP)
├── notifications/
│   └── job-alerts/            Daily job alert emails (PHP)
├── dotnet/                    The public job board (still .NET 6 + Angular 12) and its libraries
│   ├── WorkBC.Web/            Public API + Angular SPAs (ClientApp/)
│   ├── WorkBC.Data/           Entity Framework models & migrations
│   ├── WorkBC.Shared/         Helpers, constants and services shared by the .NET projects
│   ├── WorkBC.ElasticSearch.Models/   Typed Elasticsearch documents, requests and filters
│   ├── WorkBC.ElasticSearch.Search/   Elasticsearch query builders for the search interface
│   ├── WorkBC.Tests/          xunit unit + integration tests
│   └── EFMigrationRunner/     Applies the database migrations on deploy
├── scripts/                   Database reset / migration scripts and load tests
├── php-cli.Dockerfile         Operator shell image with all five PHP console apps
└── docker-compose*.yml        Build (CI) and local development stacks
```

There is no Visual Studio solution file. Build a .NET project directly, e.g.
`dotnet build src/dotnet/WorkBC.Web/WorkBC.Web.csproj` (it builds the libraries it references).

## Websites

* [admin](src/admin) - The admin interface for the Job Board: a PHP JSON API with a React front end. ECR image: `jb-admin`.
* [dotnet/WorkBC.Web](src/dotnet/WorkBC.Web) - The public interface for the Job Board: a .NET 6 API with an Angular front end. ECR image: `jb`.
    * The Angular application is in [WorkBC.Web/ClientApp](src/dotnet/WorkBC.Web/ClientApp), and it is split into 3 projects:
        * [jb-search](src/dotnet/WorkBC.Web/ClientApp/projects/jb-search) - single page application for the search interface
        * [jb-account](src/dotnet/WorkBC.Web/ClientApp/projects/jb-account) - single page application for the My Account interface
        * [jb-lib](src/dotnet/WorkBC.Web/ClientApp/projects/jb-lib) - library of components shared between jb-search and jb-account

## Scheduled tasks (PHP console applications)

* [importers/federal](src/importers/federal) - Pulls job XML from https://jobbank.gc.ca/, writes to the ImportedJobsFederal and Jobs tables. Supports `--reimport` and `--maxjobs`. ECR image: `jb-importers-federal`.
* [importers/innovibe](src/importers/innovibe) - Imports jobs from the Innovibe API into the ImportedJobsWanted table and syncs to the Jobs table. ECR image: `jb-importers-innovibe`.
* [indexers/federal](src/indexers/federal) - Reads the ImportedJobsFederal table and indexes jobs in Elasticsearch (`jobs_en` / `jobs_fr`). Supports `-r`/`-o`/`-n`/`-d`. ECR image: `jb-indexers-federal`.
* [indexers/innovibe](src/indexers/innovibe) - Reads the ImportedJobsWanted table (Innovibe JSON) and indexes jobs in Elasticsearch (`jobs_en`). Supports `-r`/`-o`/`-n`/`-d`. ECR image: `jb-indexers-wanted`.
* [notifications/job-alerts](src/notifications/job-alerts) - Sends the job alert emails (matches saved alerts against Elasticsearch, emails via SES/SMTP/SendGrid). ECR image: `jb-notifications`.

The importers and indexers run in production as the `jb-importer-indexer` Kubernetes CronJob, the notifier as `jb-notifications`.

### PHP CLI container

The [php-cli.Dockerfile](src/php-cli.Dockerfile) builds a combined shell container with both **importers**, both **indexers** and the **job alert notifier**. ECR image: `jb-cli-innovibe` (the name is historical — the container includes all five).

Available commands inside the container:

```bash
# Federal importer (jobbank.gc.ca)
cd /app/workbc-importers-federal
php src/import.php                  # daily diff import
php src/import.php --reimport       # re-sync staging → Jobs only
php src/import.php --maxjobs=50     # bounded test run

# Innovibe importer
cd /app/workbc-importers-innovibe
php src/import.php                  # yesterday + today
php src/import.php --bulk           # full re-import

# Federal indexer (ImportedJobsFederal → Elasticsearch)
cd /app/workbc-indexers-federal
php src/index.php                   # index pending jobs + purge
php src/index.php -r                # recreate indexes + reindex all
php src/index.php -d                # diff ES vs Jobs (debug)

# Innovibe indexer (ImportedJobsWanted → Elasticsearch)
cd /app/workbc-indexers-innovibe
php src/index.php                   # index pending jobs + purge
php src/index.php -r                # recreate indexes + reindex all
php src/index.php -d                # diff ES vs Jobs (debug)

# Job alert notifier
cd /app/workbc-notifications-jobalerts
php src/notify.php                  # send the alerts that are due today

# Postgres
psql "host=$DB_HOST port=$DB_PORT user=$DB_USER dbname=$DB_NAME"
```

The former `-v2` paths (`/app/workbc-importers-federal-v2`, `/app/workbc-indexers-federal-v2`,
`/app/workbc-indexers-innovibe-v2`, `/app/workbc-notifications-jobalerts-v2`) remain as symlinks.

## Troubleshooting steps

* If the appSettings of a .NET project are not being read properly or their values appear to be overwritten, check its user secrets (`dotnet user-secrets list --project src/dotnet/WorkBC.Web`). User secrets take precedence over `appsettings.json`.

## License

    Copyright 2022 Province of British Columbia

    Licensed under the Apache License, Version 2.0 (the "License");
    you may not use this file except in compliance with the License.
    You may obtain a copy of the License at

       http://www.apache.org/licenses/LICENSE-2.0

    Unless required by applicable law or agreed to in writing, software
    distributed under the License is distributed on an "AS IS" BASIS,
    WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
    See the License for the specific language governing permissions and
    limitations under the License.
