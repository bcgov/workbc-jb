<?php

declare(strict_types=1);

namespace WorkBC\AdminV2;

use GuzzleHttp\Client as HttpClient;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Predis\Client as RedisClient;
use WorkBC\AdminV2\Auth\AuthService;
use WorkBC\AdminV2\Auth\Roles;
use WorkBC\AdminV2\Auth\SessionManager;
use WorkBC\AdminV2\Config\AppConfig;
use WorkBC\AdminV2\Controllers\AdminAccountController;
use WorkBC\AdminV2\Controllers\JobController;
use WorkBC\AdminV2\Controllers\JobSeekerController;
use WorkBC\AdminV2\Controllers\ReportController;
use WorkBC\AdminV2\Controllers\SystemSettingController;
use WorkBC\AdminV2\Db\Database;
use WorkBC\AdminV2\Http\HttpException;
use WorkBC\AdminV2\Http\Request;
use WorkBC\AdminV2\Http\Response;
use WorkBC\AdminV2\Http\Router;
use WorkBC\AdminV2\Services\AdminUserService;
use WorkBC\AdminV2\Services\DashboardService;
use WorkBC\AdminV2\Services\JobSeekerService;
use WorkBC\AdminV2\Services\JobService;
use WorkBC\AdminV2\Services\LookupService;
use WorkBC\AdminV2\Services\ReportService;
use WorkBC\AdminV2\Services\SystemSettingService;
use WorkBC\AdminV2\Support\ElasticClient;
use WorkBC\AdminV2\Support\GraphClient;
use WorkBC\AdminV2\Support\SettingsCacheInvalidator;

/** Wires the services together and turns one HTTP request into one response. */
final class App
{
    private readonly AppConfig $config;
    private readonly Logger $logger;
    private readonly SessionManager $session;
    private readonly AuthService $auth;
    private readonly Router $router;

    public function __construct(private readonly string $publicDir)
    {
        $this->config = new AppConfig();

        $this->logger = new Logger('admin-v2');
        $handler = new StreamHandler('php://stderr', Level::fromName(ucfirst(strtolower($this->config->logLevel))));
        $handler->setFormatter(new LineFormatter("[%datetime%] %level_name%: %message% %context%\n", 'Y-m-d H:i:s', true, true));
        $this->logger->pushHandler($handler);

        $redis = null;
        if ($this->config->useRedisCache && $this->config->redisUrl !== '') {
            try {
                $redis = new RedisClient($this->config->redisUrl . (str_contains($this->config->redisUrl, '?') ? '&' : '?') . 'timeout=2');
                $redis->ping();
            } catch (\Throwable $e) {
                // Sign-in must keep working when the cache is down: sessions fall back to local files.
                $this->logger->warning('Redis is unavailable, continuing without it: ' . $e->getMessage());
                $redis = null;
            }
        }
        $http = new HttpClient($this->config->outboundHttpOptions());
        $db = new Database($this->config);

        $this->session = new SessionManager($this->config, $redis);
        $this->auth = new AuthService($this->config, $db, $this->session, $http, $this->logger);

        $lookups = new LookupService($db, $redis);
        $this->router = new Router();
        $this->routes(
            new JobSeekerController(new JobSeekerService($db, $this->config)),
            new JobController(new JobService($db, $this->config, new ElasticClient($this->config, $http))),
            new AdminAccountController(new AdminUserService($db, $this->config, new GraphClient($this->config, $http)), $this->auth),
            new SystemSettingController(new SystemSettingService($db, new SettingsCacheInvalidator($redis, $this->logger))),
            new ReportController(new ReportService($db, $lookups), new DashboardService($db, $this->logger, $redis), $lookups),
        );
    }

    public function handle(Request $request): Response
    {
        try {
            return $this->dispatch($request);
        } catch (HttpException $e) {
            $payload = ['error' => $e->getMessage()];
            if ($e->fieldErrors !== []) {
                $payload['fieldErrors'] = $e->fieldErrors;
            }

            return Response::json($payload, $e->status);
        } catch (\Throwable $e) {
            $this->logger->error(sprintf('%s %s failed: %s', $request->method, $request->path, $e->getMessage()), [
                'exception' => $e::class, 'at' => $e->getFile() . ':' . $e->getLine(),
            ]);

            return Response::json(['error' => 'Something went wrong. Please try again.'], 500);
        }
    }

    private function dispatch(Request $request): Response
    {
        if ($request->path === '/health') {
            return Response::text("It's Alive!");
        }

        $route = $this->router->match($request);
        if ($route === null) {
            if (str_starts_with($request->path, '/api/') || str_starts_with($request->path, '/app/')) {
                throw HttpException::notFound();
            }

            return $this->spa();
        }

        $this->session->start($request);
        if ($route['minRole'] === null) {
            return ($route['handler'])($request);
        }

        $user = $this->auth->currentUser($request);
        if ($user === null) {
            throw new HttpException(401, 'Your session has ended. Please sign in again.');
        }
        if (!Roles::satisfies($user->role, $route['minRole'])) {
            throw new HttpException(403, 'You do not have access to this area.');
        }
        if ($request->method === 'GET') {
            $this->session->close();
        } elseif (!hash_equals($this->session->csrfToken(), $request->header('x-csrf-token'))) {
            throw new HttpException(403, 'This page is out of date. Please refresh and try again.');
        }

        return ($route['handler'])($request, $user);
    }

    private function routes(
        JobSeekerController $jobSeekers,
        JobController $jobs,
        AdminAccountController $admins,
        SystemSettingController $settings,
        ReportController $reports,
    ): void {
        $r = $this->router;

        // ---- sign-in (public)
        $r->add('GET', '/api/me', $this->me(...), null);
        $r->add('GET', '/account/login', $this->login(...), null);
        $r->add('GET', '/signin-oidc', $this->callback(...), null);
        $r->add('POST', '/api/logout', $this->logout(...), null);

        // ---- dashboard, lookups and reports: every signed-in administrator
        $r->add('GET', '/api/dashboard', $reports->dashboard(...), Roles::REPORTING);
        $r->add('GET', '/api/lookups', $reports->lookups(...), Roles::REPORTING);
        $r->add('GET', '/api/lookups/provinces', $reports->provinces(...), Roles::REPORTING);
        $r->add('GET', '/api/lookups/cities', $reports->cities(...), Roles::REPORTING);
        $r->add('GET', '/api/lookups/locations/{id}/regions', $reports->regionsForLocation(...), Roles::REPORTING);
        $r->add('GET', '/api/reports/job-seeker-detail/excel', $reports->jobSeekerDetailExcel(...), Roles::REPORTING);
        $r->add('GET', '/api/reports/{slug}', $reports->run(...), Roles::REPORTING);
        $r->add('POST', '/api/export/xlsx', $reports->exportXlsx(...), Roles::REPORTING);

        // ---- job seekers and job postings: regular administrators and up
        $r->add('GET', '/api/job-seekers', $jobSeekers->index(...), Roles::ADMIN);
        $r->add('POST', '/api/job-seekers', $jobSeekers->create(...), Roles::ADMIN);
        $r->add('POST', '/api/job-seekers/comments/{commentId}/toggle-pin', $jobSeekers->togglePin(...), Roles::ADMIN);
        $r->add('GET', '/api/job-seekers/{id}', $jobSeekers->show(...), Roles::ADMIN);
        $r->add('PUT', '/api/job-seekers/{id}', $jobSeekers->update(...), Roles::ADMIN);
        $r->add('DELETE', '/api/job-seekers/{id}', $jobSeekers->delete(...), Roles::ADMIN);
        $r->add('POST', '/api/job-seekers/{id}/activate', $jobSeekers->activate(...), Roles::ADMIN);
        $r->add('POST', '/api/job-seekers/{id}/deactivate', $jobSeekers->deactivate(...), Roles::ADMIN);
        $r->add('POST', '/api/job-seekers/{id}/unlock', $jobSeekers->unlock(...), Roles::ADMIN);
        $r->add('POST', '/api/job-seekers/{id}/release', $jobSeekers->release(...), Roles::ADMIN);
        $r->add('POST', '/api/job-seekers/{id}/impersonate', $jobSeekers->impersonate(...), Roles::ADMIN);
        $r->add('GET', '/api/job-seekers/{id}/history', $jobSeekers->history(...), Roles::ADMIN);
        $r->add('GET', '/api/job-seekers/{id}/comments', $jobSeekers->comments(...), Roles::ADMIN);
        $r->add('POST', '/api/job-seekers/{id}/comments', $jobSeekers->addComment(...), Roles::ADMIN);

        $r->add('GET', '/api/jobs', $jobs->index(...), Roles::ADMIN);
        $r->add('DELETE', '/api/jobs/{id}', $jobs->delete(...), Roles::ADMIN);
        $r->add('GET', '/api/jobs/{id}/history', $jobs->history(...), Roles::ADMIN);

        // ---- admin accounts and system settings: super administrators only
        $r->add('GET', '/api/admin-accounts', $admins->index(...), Roles::SUPER_ADMIN);
        $r->add('POST', '/api/admin-accounts', $admins->create(...), Roles::SUPER_ADMIN);
        $r->add('POST', '/api/admin-accounts/lookup-idir', $admins->lookupIdir(...), Roles::SUPER_ADMIN);
        $r->add('GET', '/api/admin-accounts/{id}', $admins->show(...), Roles::SUPER_ADMIN);
        $r->add('PUT', '/api/admin-accounts/{id}', $admins->update(...), Roles::SUPER_ADMIN);
        $r->add('DELETE', '/api/admin-accounts/{id}', $admins->delete(...), Roles::SUPER_ADMIN);
        $r->add('POST', '/api/admin-accounts/{id}/unlock', $admins->unlock(...), Roles::SUPER_ADMIN);
        $r->add('POST', '/api/admin-accounts/{id}/release', $admins->release(...), Roles::SUPER_ADMIN);

        $r->add('GET', '/api/system-settings', $settings->index(...), Roles::SUPER_ADMIN);
        $r->add('GET', '/api/system-settings/{name}', $settings->show(...), Roles::SUPER_ADMIN);
        $r->add('PUT', '/api/system-settings/{name}', $settings->update(...), Roles::SUPER_ADMIN);
    }

    /** Who is signed in, plus what the SPA needs to talk to the API. Never returns 401 – the SPA decides what to show. */
    private function me(Request $request): Response
    {
        $user = $this->auth->currentUser($request);

        return Response::json([
            'user' => $user?->toArray(),
            // Signed in with IDIR, but that IDIR is not a job board administrator.
            'notAuthorized' => $user === null && is_string($this->session->get('idToken')),
            'csrfToken' => $this->session->csrfToken(),
            'roleLabels' => array_combine(Roles::LEVELS, Roles::LABELS),
            'jbSearchUrl' => $this->config->jbSearchUrl,
            'environment' => $this->config->appEnv,
        ]);
    }

    private function login(Request $request): Response
    {
        $returnTo = $request->str('returnTo', '/');
        if ($this->auth->currentUser($request) !== null) {
            return Response::redirect('/');
        }
        if ($this->config->keycloakClientId === '') {
            return Response::redirect('/login?error=' . rawurlencode('Sign-in is not configured (KEYCLOAK_CLIENT_ID is empty).'));
        }

        return Response::redirect($this->auth->loginUrl($request, $returnTo));
    }

    private function callback(Request $request): Response
    {
        try {
            return Response::redirect($this->auth->handleCallback($request));
        } catch (HttpException $e) {
            return Response::redirect('/login?error=' . rawurlencode($e->getMessage()));
        }
    }

    private function logout(Request $request): Response
    {
        if (!hash_equals($this->session->csrfToken(), $request->header('x-csrf-token'))) {
            throw new HttpException(403, 'This page is out of date. Please refresh and try again.');
        }

        return Response::json(['url' => $this->auth->logoutUrl($request)]);
    }

    /** Every non-API path is a client-side route: hand back the built React app. */
    private function spa(): Response
    {
        $index = @file_get_contents($this->publicDir . '/app/index.html');
        if ($index === false) {
            return Response::text("The admin UI has not been built yet. Run `npm install && npm run build` in frontend/.\n", 503);
        }

        return new Response(200, $index, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-cache']);
    }
}
