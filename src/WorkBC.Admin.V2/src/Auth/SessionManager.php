<?php

declare(strict_types=1);

namespace WorkBC\AdminV2\Auth;

use Predis\Client;
use Predis\Session\Handler;
use WorkBC\AdminV2\Config\AppConfig;
use WorkBC\AdminV2\Http\Request;

/** Server-side session. Stored in Redis when USE_REDIS_CACHE=true (needed with more than one replica). */
final class SessionManager
{
    private bool $started = false;

    public function __construct(private readonly AppConfig $config, private readonly ?Client $redis)
    {
    }

    public function start(Request $request): void
    {
        if ($this->started) {
            return;
        }
        $lifetime = $this->config->sessionHours * 3600;
        if ($this->redis !== null) {
            (new Handler($this->redis, ['gc_maxlifetime' => $lifetime]))->register();
        }
        ini_set('session.gc_maxlifetime', (string) $lifetime);
        session_name('jbadmin2');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => !$request->isLocalhost(),
            'httponly' => true,
            // Lax still sends the cookie on the top-level redirect back from Keycloak.
            'samesite' => 'Lax',
        ]);
        session_start();
        $this->started = true;
    }

    /** Writes and releases the session so parallel read-only API calls from the SPA do not queue on its lock. */
    public function close(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $_SESSION[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $_SESSION[$key] = $value;
    }

    public function remove(string $key): void
    {
        unset($_SESSION[$key]);
    }

    public function regenerate(): void
    {
        session_regenerate_id(true);
    }

    public function destroy(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            $params = session_get_cookie_params();
            setcookie(session_name() ?: 'jbadmin2', '', [
                'expires' => time() - 3600,
                'path' => $params['path'],
                'secure' => $params['secure'],
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            session_destroy();
        }
    }

    public function csrfToken(): string
    {
        $token = $this->get('csrf');
        if (!is_string($token) || $token === '') {
            $token = bin2hex(random_bytes(32));
            $this->set('csrf', $token);
        }

        return $token;
    }
}
