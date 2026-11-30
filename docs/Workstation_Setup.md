# WorkBC Job board Windows workstation setup

### 1. Prerequisites
* NodeJS 14
* MS SQL Server
* Elastic Search 7
* Visual Studio
* .NET 6.0 SDK
* Docker Desktop
   * For Docker on a VM, you need to enable nested virtualization

### 1.a NodeJS
Download NodeJS 14 here: https://nodejs.org/en/download/
Use NVM to install it so you can have more than one version of NodeJS on your machine. It is important to note that v14 must be used in this project. Newer versions can cause issues.

### 1.b MS SQL Server
Download SQL Server 2017 or newer : https://www.microsoft.com/en-ca/download/details.aspx?id=55994
Be sure to download SQL Server Management Studio as well : https://docs.microsoft.com/en-us/sql/ssms/download-sql-server-management-studio-ssms?view=sql-server-ver15

### 1.c Elastic Search & Kibana

```
cd src
docker-compose -f docker-compose.local-dev.yml up
```

* *NOTE*: Production uses AWS OpenSearch which is a fork of Elasticsearch 7. (so don't upgrade to Elasticsearch 8)

### 1.d Visual Studio
Download Visual Studio 2022 or later: https://visualstudio.microsoft.com/downloads/
The community version will work fine for the project.

### 2. Setting up user secrets & .env file

* A number of secrets were removed fro the appsettings.json files when this application was migrated from TFS to Github
* These are stored in a spreadsheet and can be obtained from TBTB
* Get the commands from "USER-SECRETS" tab in the spreadsheets, and run them in the `/src/dotnet/WorkBC.Web` folder using Powershell
    * You might need to change the Server name in ConnectionStrings:DefaultConnection, and ConnectionStrings:MigrationRunnerConnection to include an instance name if your SQL server was installed with an instance name (e.g. localhost\SQLEXPRESS)

### 3. Setting up databases

There are two type of databases in the project:
* Elastic Search
    * This will be used when doing searches on the website for jobs.
* SQL Server database
    * This will be used to save profiles, and any other database activities.
    * A record of the XML for the jobs will also be saved in the SQL database.

### Setup
* Follow steps 1c to get Elastic Search services up and running
* Open Microsoft SQL Server Management Studio
* Connect to your localhost server
* Create a new database called "WorkBC_jobboard_dev"
* Download the backup database, saving it inside your MS SQL server instance
_(Program Files > Microsoft SQL Server > YOUR_SERVER_VERSION_FOLDER > MSSQL > Backup \\files\Personal\\[Windows Username]\WorkBC_Enterprise_DEV.bak)_
  * Backup is located on the Stuart server here: ```H:\Backups\STUART$SQL2017\WorkBC_Enterprise_DEV\FULL```
* Go back to Microsoft SQL Server Management Studio and right-click on Databases and “Restore Database…”
* Select “Device” option and find the extracted file to select it and restore
* The server needs to have mixed mode authentication to allow connections to the database
   * Right click on the server in Microsoft SQL Server Management Studio and select “Properties”
   * Click on the “Security” page in the left hand menu of the popup that appears
   * Under “Server authentication”, select the radio button for “SQL Server and Windows Authentication mode”
   * Click the “OK” button to save the changes
* A SQL server login needs to be created for the website projects to pull from the database
   * In Microsoft SQL Server Management Studio, expand the “Security” folder under the root server
   * Right click on “Logins” and select the option “New Login”
   * Enter the login name as: jobbank
   *  Select “SQL Server authentication” option
   *  Set the password and password confirmation as: password
   *  Uncheck the option “Enforce password policy”
   *  Under the “Default database” dropdown, select the option “WorkBC_jobboard_dev”
   *  On the left hand menu, click on “User Mapping”
   *  Under “Users mapped to this login”, check the checkbox for “WorkBC_jobboard_dev”
   *  Under “Database role membership”, check the option “db_owner”
   *  Click the “OK” button to create the new login
* We need to set up the database to allow TCP/IP connections
   * Open Sql Server Configuration Manager in Windows
   * On the left menu, select “SQL Server Network Configuration”
   * Double click on “Protocals for {YOUR_MS_SQL_SERVER_NAME}”
   * Double click on the option “TCP/IP”
   * In the popup that appears, click on the dropdown to the right of “Enabled” and select “Yes”
   * Click the “Apply” button to save the configuration and close the popup
* Open Services app in Windows
* Find “SQL Server” instance, right click on it and select “Restart”
* Next we need to run the SQL migrations to create the database tables for the new job board database.
    * From the `src/dotnet` folder run:
    ```dotnet ef database update --project WorkBC.Data --startup-project WorkBC.Web --context JobBoardContext```

* Import and index jobs. The importers and indexers are PHP console apps (PHP 8.3 + Composer); run them from their folders, or use the `php-cli` Docker container (see step 8):
    * NOTE: The Federal API whitelisted an IP, if it fails the IP is wrong where the request is coming from.
    ```
    # Import the Federal jobs into the SQL database (the first run takes a long time)
    cd src/importers/federal && composer install && php src/import.php
    # Index the Federal jobs in ElasticSearch
    cd src/indexers/federal && composer install && php src/index.php -r
    # Index the Innovibe (Wanted) jobs in ElasticSearch
    cd src/indexers/innovibe && composer install && php src/index.php
    ```

### 4. Running the job board web project (WorkBC.Web)

* Go to the "ClientApp" folder on disk
* Open PowerShell and run ```npm install```
* Run the following command to build the JbAccount, Jblib, and JbSearch Angular projects. It will be watching for any changes and recompile when any changes are made while running:
    * ```npm run watchAll```

* There is no solution file: open the `src/dotnet` folder (or `WorkBC.Web/WorkBC.Web.csproj`) in Visual Studio, or run it from a terminal:
    * ```dotnet run --project src/dotnet/WorkBC.Web```

### 5. Running the Admin web project

The admin site is a PHP API with a React front end. See [src/admin/README.md](../src/admin/README.md) for how to run it with or without Docker.

* The admin site does not apply database migrations; run them with `EFMigrationRunner` (`dotnet run --project src/dotnet/EFMigrationRunner`) or the `dotnet ef` command above.

### 6. Troubleshooting steps:
 1. If you are facing issues with the connection string being read during launch of the web project, please check the secrets.json file by clicking "Manage user secrets" on project settings. That is the default place from which connection string is read from.

### 7. Running the SSOT

* Download SSOT dump at https://github.com/bcgov/workbc-ssot/blob/master/ssot-full.sql.gz
* Unzip it to `ssot-full.sql`
* Load SSOT dump into Postgres database:
    ```
    cd src
    cmd /c "docker-compose -f docker-compose.local-dev.yml exec -T postgres psql --username workbc ssot < path\to\ssot-full.sql"
    docker-compose -f docker-compose.local-dev.yml kill -s SIGUSR1 ssot
    ```
* Verify that the SSOT API endpoints are appearing at http://localhost:3000 and http://localhost:8888

**Common issues:**
* You see error complaining about user `ssot_readonly` not found. This can happen if the SSOT init script didn't run upon container start. To fix this:
    ```
    cd src
    cmd /c "docker-compose -f docker-compose.local-dev.yml exec -T postgres psql --username workbc ssot < .\scripts\postgres-init\init.sql"
    ```
then retry the steps above.


### 8. Running with Docker Desktop

* Get the key/value pairs from the "ENV" tab of the spredsheet in step 2 above, and put them into a file in /src called `.env`
    * You might need to change the Server name in ConnectionStrings__DefaultConnection, and ConnectionStrings__MigrationRunnerConnection to include an instance name if your SQL server was installed with an instance name (e.g. localhost\SQLEXPRESS)
* Create a user account in SQL Server called "jobboard" with the password "password"
* Add this user to the db_owner role on WorkBC_jobboard_dev and WorkBC_enterprise_dev
* Run these commands from powershell
    ```
    cd /src
    docker-compose build
    docker-compose up
    ```
* Use http://localhost:8081 to access the main web site
* Use http://localhost:8080 to access the admin site
* The importers and indexers are PHP — run them in the `php-cli` container.
  SQL migrations stay on the `dotnet-cli` container. Some common examples:

    Run the Innovibe (Wanted) Indexer (`docker-compose-jb exec php-cli bash`)
    ```
    cd /app/workbc-indexers-innovibe
    php src/index.php
    ```

    Run the Innovibe Indexer and re-create the indexes
    ```
    cd /app/workbc-indexers-innovibe
    php src/index.php -r
    ```

    Run the Federal Importer
    ```
    cd /app/workbc-importers-federal
    php src/import.php
    ```

    Run the Federal Indexer
    ```
    cd /app/workbc-indexers-federal
    php src/index.php
    ```

    Run the Federal Indexer and re-create the indexes
    ```
    cd /app/workbc-indexers-federal
    php src/index.php -r
    ```

    Run SQL migrations (`docker-compose-jb exec dotnet-cli bash`)
    ```
    cd /app/efmigrationrunner
    dotnet EFMigrationRunner.dll
    ```

* Linux commands are case sensitive.
* You can use `-d` to see the ES-vs-Jobs diff, e.g. `php src/index.php -d`
