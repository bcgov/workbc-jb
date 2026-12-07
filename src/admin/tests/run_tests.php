<?php

declare(strict_types=1);

/**
 * Dependency-free test runner for the parts that need no database:  php tests/run_tests.php
 */

use WorkBC\Admin\Auth\Roles;
use WorkBC\Admin\Config\AppConfig;
use WorkBC\Admin\Http\HttpException;
use WorkBC\Admin\Http\Request;
use WorkBC\Admin\Http\Router;
use WorkBC\Admin\Services\DashboardService;
use WorkBC\Admin\Services\JobSeekerService;
use WorkBC\Admin\Services\JobService;
use WorkBC\Admin\Support\DisplayName;
use WorkBC\Admin\Support\IdentityPasswordHasher;
use WorkBC\Admin\Support\Matrix;
use WorkBC\Admin\Support\SqlFile;
use WorkBC\Admin\Support\XlsxWriter;

require dirname(__DIR__) . '/vendor/autoload.php';
date_default_timezone_set('America/Vancouver');

$passed = 0;
$failed = 0;
$check = static function (string $name, mixed $expected, mixed $actual) use (&$passed, &$failed): void {
    if ($expected === $actual) {
        $passed++;

        return;
    }
    $failed++;
    echo "FAIL {$name}\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n";
};

// ---- ASP.NET Core Identity V3 password hashes
// Known-answer vector: fixed salt, so the layout and PBKDF2 parameters are pinned.
$salt = str_repeat("\x01", 16);
$hash = IdentityPasswordHasher::hash('Passw0rd', $salt);
$bytes = base64_decode($hash);
$check('hash length', 1 + 12 + 16 + 32, strlen($bytes));
$check('hash header', "\x01" . pack('N3', 1, 10000, 16), substr($bytes, 0, 13));
$check('hash subkey', hash_pbkdf2('sha256', 'Passw0rd', $salt, 10000, 32, true), substr($bytes, 29));
$check('verify ok', true, IdentityPasswordHasher::verify($hash, 'Passw0rd'));
$check('verify wrong', false, IdentityPasswordHasher::verify($hash, 'passw0rd'));
$check('verify garbage', false, IdentityPasswordHasher::verify('not-a-hash', 'x'));
$check('random salts differ', true, IdentityPasswordHasher::hash('a') !== IdentityPasswordHasher::hash('a'));
$check('rule length', 'Passwords must be at least 6 characters.', IdentityPasswordHasher::validate('Ab1'));
$check('rule digit', "Passwords must have at least one digit ('0'-'9').", IdentityPasswordHasher::validate('Abcdefg'));
$check('rule upper', "Passwords must have at least one uppercase ('A'-'Z').", IdentityPasswordHasher::validate('abcdef1'));
$check('rule ok', null, IdentityPasswordHasher::validate('Abcdef1'));

// ---- IDIR display names
$check('clean', 'Jane Doe', DisplayName::clean('Doe, Jane AEST:EX'));
$check('clean keeps middle initial', 'Jane M Doe', DisplayName::clean('Doe, Jane M AEST:EX'));
$check('clean contractor', 'Jane Doe', DisplayName::clean('XT:Doe, Jane AEST:IN'));
$check('clean fallback', 'Jane Doe', DisplayName::clean('Jane Doe'));
$check('surname', 'Doe', DisplayName::surname('XT:Doe, Jane AEST:IN'));
$check('given', 'Jane', DisplayName::givenName('Doe, Jane AEST:EX'));
$check('fake guid shape', 1, preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', DisplayName::fakeGuid('jdoe')));

// ---- SQL resources
$check('params', 'WHERE a = :Start AND b = :End', SqlFile::toPdoParams('WHERE a = @Start AND b = @End'));
$check('email literal untouched', "x = 'a@@b' AND c = :C", SqlFile::toPdoParams("x = 'a@@b' AND c = @C"));
$sqlDir = dirname(__DIR__) . '/resources/sql';
$files = glob($sqlDir . '/*.sql') ?: [];
$check('20 report queries', 20, count($files));
foreach ($files as $file) {
    $sql = SqlFile::load(basename($file, '.sql'));
    $check(basename($file) . ' has no @param left', 0, preg_match('/(?<![@\w])@[A-Za-z_]/', $sql));
}
$check('noc placeholder', false, str_contains(SqlFile::load('JobsByNocCode.Run', ['categoryPredicate' => '']), '{categoryPredicate}'));
$check('noc report reads its own period CTE, not the Jobs table', false, str_contains(SqlFile::load('JobsByNocCode.Run'), '"Jobs"'));

// ---- XLSX
$xlsx = new XlsxWriter('Report: 1/2', [10, 20]);
$xlsx->addRow(['City', 'Jobs'], true);
$xlsx->addRow(['Victoria <&>', 12]);
$xlsx->addRow(["a\x00b", null, 1.5]);
$path = $xlsx->save();
$zip = new ZipArchive();
$check('xlsx opens', true, $zip->open($path));
$sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
if (function_exists('xml_parser_create')) {
    $check('xlsx well-formed', 1, xml_parse(xml_parser_create('UTF-8'), $sheet, true));
} else {
    echo "note: ext-xml not loaded, skipped the XML well-formedness check\n";
}
$check('xlsx bold header', true, str_contains($sheet, '<c r="A1" s="1" t="inlineStr">'));
$check('xlsx escaped', true, str_contains($sheet, 'Victoria &lt;&amp;&gt;'));
$check('xlsx number', true, str_contains($sheet, '<c r="B2"><v>12</v></c>'));
$check('xlsx control chars stripped', true, str_contains($sheet, '>ab<'));
$check('xlsx skips empty cell', true, str_contains($sheet, '<c r="C3"><v>1.5</v></c>') && !str_contains($sheet, 'r="B3"'));
$check('xlsx sheet name cleaned', true, str_contains((string) $zip->getFromName('xl/workbook.xml'), 'name="Report  1 2"'));
$zip->close();
unlink($path);
$check('column letters', ['A', 'Z', 'AA', 'AZ', 'BA'], array_map(XlsxWriter::columnLetters(...), [0, 25, 26, 51, 52]));

// ---- matrix reports
$rows = [
    ['Label' => 'Vancouver Island', 'CalendarYear' => 2026, 'CalendarMonth' => 10, 'Users' => 5],
    ['Label' => 'Vancouver Island', 'CalendarYear' => 2026, 'CalendarMonth' => 11, 'Users' => 7],
    ['Label' => 'Cariboo', 'CalendarYear' => 2026, 'CalendarMonth' => 11, 'Users' => 2],
];
$pivot = Matrix::pivot($rows, Matrix::MONTHLY, 'Users');
$check('pivot headings', ['Oct 2026', 'Nov 2026'], $pivot['headings']);
$check('pivot values', [[5, 7], [0, 2]], array_column($pivot['rows'], 'values'));
$check('pivot totals', [12, 2], array_column($pivot['rows'], 'total'));
$check('footer', [5, 9, 14], Matrix::footer($pivot['rows'], 2));
$running = Matrix::pivot([
    ['Label' => 'Registered', 'IsTotal' => true, 'FiscalYear' => 2025, 'Value' => 100],
    ['Label' => 'Registered', 'IsTotal' => true, 'FiscalYear' => 2026, 'Value' => 140],
], Matrix::YEARLY, 'Value');
$check('running total uses last period', 140, $running['rows'][0]['total']);
$check('fiscal heading', ['2024/25', '2025/26'], $running['headings']);
$check('weekly heading', 'Feb 29-29', Matrix::heading(5, Matrix::WEEKLY, 'Feb', 29));
$sorted = Matrix::sort([
    ['label' => 'small', 'sortOrder' => 0, 'total' => 1],
    ['label' => 'last', 'sortOrder' => 2, 'total' => 99],
    ['label' => 'big', 'sortOrder' => 0, 'total' => 9],
]);
$check('sort', ['big', 'small', 'last'], array_column($sorted, 'label'));

$d = static fn (string $s): DateTimeImmutable => new DateTimeImmutable($s);
$feb = Matrix::weeklyPeriods($d('2026-02-01'), $d('2026-02-28'));
$check('feb 2026 has 4 weeks', 4, count($feb));
$check('feb week 4 ends month', true, $feb[3]['endOfMonth']);
$mar = Matrix::weeklyPeriods($d('2026-03-01'), $d('2026-03-31'));
$check('mar has 5 weeks', 5, count($mar));
$check('mar week 5', ['start' => '2026-03-29', 'end' => '2026-03-31', 'fy' => 2026, 'eofy' => true],
    ['start' => $mar[4]['start'], 'end' => $mar[4]['end'], 'fy' => $mar[4]['fiscalYear'], 'eofy' => $mar[4]['endOfFiscalYear']]);
$check('april starts next fiscal year', 2027, Matrix::weeklyPeriods($d('2026-04-01'), $d('2026-04-30'))[0]['fiscalYear']);
$check('fiscal year span', 12 * 4 + 11, count(Matrix::weeklyPeriods($d('2025-04-01'), $d('2026-03-31'))));

$now = $d('2026-11-30 10:00');
$check('yearly to date', 'TOTAL TO DATE', Matrix::totalHeading(Matrix::YEARLY, $d('2026-04-01'), $d('2027-03-31'), $now));
$check('yearly past', 'ALL YEARS', Matrix::totalHeading(Matrix::YEARLY, $d('2024-04-01'), $d('2026-03-31'), $now));
$check('monthly ytd', 'YTD TOTAL', Matrix::totalHeading(Matrix::MONTHLY, $d('2025-12-01'), $d('2026-11-30'), $now));
$check('monthly year', 'YEARLY TOTAL', Matrix::totalHeading(Matrix::MONTHLY, $d('2025-01-01'), $d('2025-12-31'), $now));
$check('monthly period', 'PERIOD TOTAL', Matrix::totalHeading(Matrix::MONTHLY, $d('2026-01-01'), $d('2026-03-31'), $now));
$check('weekly mtd', 'MTD TOTAL', Matrix::totalHeading(Matrix::WEEKLY, $d('2026-11-01'), $d('2026-11-30'), $now));
$check('weekly past', 'MONTHLY TOTAL', Matrix::totalHeading(Matrix::WEEKLY, $d('2026-09-01'), $d('2026-09-30'), $now));

// ---- search helpers
$check('job id prefix', 'abc%', JobService::searchTerm('abc'));
$check('like wildcards escaped', '50\\%\\_x%', JobService::searchTerm('50%_x'));
$check('job board url', 'cmngcwkx000b414hoydcgrydd', JobService::searchTerm('https://www.workbc.ca/search-and-prepare-job/find-jobs#/job-details/cmngcwkx000b414hoydcgrydd'));
$check('job bank url', '44123456', JobService::searchTerm('https://www.jobbank.gc.ca/jobsearch/jobposting/44123456?source=searchresults'));
$check('pasted address is a url', true, JobService::isUrl('https://www.workbc.ca/x#/job-details/abc'));
$check('words are not a url', false, JobService::isUrl('baker'));

$params = [];
$check('empty search', 'TRUE', JobSeekerService::searchPredicate('  ', $params));
$predicate = JobSeekerService::searchPredicate('jane doe', $params);
$check('two-word search params', ['s' => 'jane doe%', 's1' => 'jane%', 's2' => 'doe%', 's3' => '%'], $params);
preg_match_all('/:(\w+)/', $predicate, $m);
$check('every placeholder is bound', [], array_values(array_diff(array_unique($m[1]), array_keys($params))));
$check('every bound value is used', [], array_values(array_diff(array_keys($params), $m[1])));
$check('deleted email suffix hidden', 'a@b.ca', JobSeekerService::displayEmail('a@b.ca.0001', JobSeekerService::STATUS_DELETED));
$check('active email untouched', 'a@b.ca.0001', JobSeekerService::displayEmail('a@b.ca.0001', JobSeekerService::STATUS_ACTIVE));

// ---- dashboard gap filling
$at = strtotime('2026-11-30 09:00');
$months = DashboardService::fillMonths([['Key' => '2026-11', 'Count' => 4], ['Key' => '2025-12', 'Count' => 9]], $at);
$check('12 months', 12, count($months));
$check('first month', ['month' => '2025-12', 'label' => 'Dec 2025', 'count' => 9], $months[0]);
$check('last month', 4, $months[11]['count']);
$days = DashboardService::fillDays([['Key' => '2026-11-30', 'Federal' => 3, 'External' => 1]], ['Federal' => 'federal', 'External' => 'external'], $at);
$check('30 days', 30, count($days));
$check('first day is zero filled', ['date' => '2026-11-01', 'label' => 'Nov 1', 'federal' => 0, 'external' => 0], $days[0]);
$check('today', ['date' => '2026-11-30', 'label' => 'Nov 30', 'federal' => 3, 'external' => 1], $days[29]);

// ---- roles and routing
$check('super admin can do admin things', true, Roles::satisfies(Roles::SUPER_ADMIN, Roles::ADMIN));
$check('reporting cannot', false, Roles::satisfies(Roles::REPORTING, Roles::ADMIN));
$check('unknown level', null, Roles::fromLevel(7));
$router = new Router();
$router->add('GET', '/api/reports/{slug}', static fn () => null, Roles::REPORTING);
$router->add('DELETE', '/api/jobs/{id}', static fn () => null, Roles::ADMIN);
$request = new Request('GET', '/api/reports/jobs-by-city', [], [], '');
$check('route role', Roles::REPORTING, $router->match($request)['minRole'] ?? null);
$check('route param', 'jobs-by-city', $request->param('slug'));
$check('no route', null, $router->match(new Request('GET', '/job-seekers', [], [], '')));
try {
    $router->match(new Request('GET', '/api/jobs/123', [], [], ''));
    $check('405', true, false);
} catch (HttpException $e) {
    $check('405', 405, $e->status);
}
$forwarded = new Request('GET', '/', [], ['host' => 'internal:8080', 'x-forwarded-host' => 'admin.example.ca'], '');
$check('base url behind the load balancer', 'https://admin.example.ca', $forwarded->baseUrl());
$check('localhost stays http', 'http://localhost:8080', (new Request('GET', '/', [], ['host' => 'localhost:8080'], ''))->baseUrl());
$check('direct localhost request is local', true, (new Request('GET', '/', [], ['host' => 'localhost:8080'], ''))->isLocalhost());
$check('forwarded request is never local', false, (new Request('GET', '/', [], ['host' => 'localhost', 'x-forwarded-for' => '203.0.113.9'], ''))->isLocalhost());
$check('spoofed forwarded host is not local', false, (new Request('GET', '/', [], ['host' => 'admin.example.com', 'x-forwarded-host' => 'localhost'], ''))->isLocalhost());

// --- configuration inherited from the .NET admin container ---
$check('npgsql string', ['host' => 'db.internal', 'port' => '5433', 'database' => 'jobboard', 'user' => 'jb', 'password' => 'p=w;d'],
    AppConfig::parseNpgsql('Host=db.internal;Port=5433;Database=jobboard;Username=jb;Password="p=w;d"'));
$check('npgsql server/user id aliases', ['host' => 'h', 'database' => 'd', 'user' => 'u', 'password' => 'x'],
    AppConfig::parseNpgsql('Server=h; Database=d; User Id=u; Password=x; Pooling=true'));
$check('npgsql empty', [], AppConfig::parseNpgsql(''));
$check('redis plain', 'tcp://cache:6379', AppConfig::redisUrlFromStackExchange('cache:6379'));
$check('redis default port', 'tcp://cache:6379', AppConfig::redisUrlFromStackExchange('cache'));
$check('redis tls + password', 'rediss://cache.aws:6380?password=s%3Dcret', AppConfig::redisUrlFromStackExchange('cache.aws:6380,password=s=cret,ssl=True,abortConnect=False'));
$check('redis empty', '', AppConfig::redisUrlFromStackExchange(''));

$legacyEnv = [
    'ASPNETCORE_ENVIRONMENT' => 'Development',
    'ConnectionStrings__DefaultConnection' => 'Host=aurora.internal;Username=jbuser;Password=pw;Database=devworkbc',
    'ConnectionStrings__ElasticSearchServer' => 'https://search.internal/',
    'ConnectionStrings__Redis' => 'redis.internal:6379,ssl=true',
    'IndexSettings__ElasticUser' => 'es-user',
    'IndexSettings__ElasticPassword' => 'es-pass',
    'AppSettings__UseRedisCache' => 'true',
    'AppSettings__JbSearchUrl' => 'https://dev.workbc.ca/search-and-prepare-job/find-jobs/',
    'Keycloak__Domain' => 'https://dev.loginproxy.gov.bc.ca/',
    'Keycloak__ClientId' => 'workbc-jb-admin',
    'Keycloak__ClientSecret' => 'kc-secret',
    'Keycloak__DevModeBypassEnabled' => 'false',
    'AzureAdSettings__ClientCertificate' => 'QUJD',
    'ProxySettings__UseProxy' => 'true',
    'ProxySettings__ProxyHost' => 'proxy.internal',
    'ProxySettings__ProxyPort' => '3128',
];
$phpStyle = ['APP_ENV', 'DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD', 'ELASTIC_URL', 'ELASTIC_USER', 'ELASTIC_PASSWORD',
    'USE_REDIS_CACHE', 'REDIS_URL', 'JB_SEARCH_URL', 'KEYCLOAK_DOMAIN', 'KEYCLOAK_CLIENT_ID', 'KEYCLOAK_CLIENT_SECRET',
    'DEV_MODE_BYPASS_ENABLED', 'AZURE_CLIENT_CERTIFICATE', 'PROXY_USE', 'PROXY_HOST', 'PROXY_PORT', 'PROXY_IGNORE_SSL_ERRORS'];
foreach ($phpStyle as $key) {
    putenv($key);
    unset($_ENV[$key]);
}
foreach ($legacyEnv as $key => $value) {
    putenv("{$key}={$value}");
}
$legacy = new AppConfig();
$check('legacy env: environment', true, $legacy->isDevelopment());
$check('legacy env: dsn', 'pgsql:host=aurora.internal;port=5432;dbname=devworkbc', $legacy->dbDsn);
$check('legacy env: db user', 'jbuser', $legacy->dbUser);
$check('legacy env: db password', 'pw', $legacy->dbPassword);
$check('legacy env: elastic url', 'https://search.internal', $legacy->elasticUrl);
$check('legacy env: elastic user', 'es-user', $legacy->elasticUser);
$check('legacy env: redis on', true, $legacy->useRedisCache);
$check('legacy env: redis url', 'rediss://redis.internal:6379', $legacy->redisUrl);
$check('legacy env: search url', 'https://dev.workbc.ca/search-and-prepare-job/find-jobs', $legacy->jbSearchUrl);
$check('legacy env: keycloak domain', 'https://dev.loginproxy.gov.bc.ca', $legacy->keycloakDomain);
$check('legacy env: keycloak client', 'workbc-jb-admin', $legacy->keycloakClientId);
$check('legacy env: keycloak secret', 'kc-secret', $legacy->keycloakClientSecret);
$check('legacy env: bypass off', false, $legacy->devModeBypassEnabled);
$check('legacy env: graph certificate', 'QUJD', $legacy->azureClientCertificate);
$check('legacy env: proxy', ['proxy.internal', 3128, true, true], [$legacy->proxyHost, $legacy->proxyPort, $legacy->proxyUse, $legacy->proxyIgnoreSslErrors]);

putenv('DB_HOST=override-host');
putenv('KEYCLOAK_CLIENT_ID=override-client');
$override = new AppConfig();
$check('own variables win over the .NET ones', ['pgsql:host=override-host;port=5432;dbname=devworkbc', 'override-client'], [$override->dbDsn, $override->keycloakClientId]);
foreach (array_merge(array_keys($legacyEnv), ['DB_HOST', 'KEYCLOAK_CLIENT_ID']) as $key) {
    putenv($key);
}

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
