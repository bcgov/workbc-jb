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

    /**
     * Runs $work while holding a short lock for this session. Redis sessions have no lock of their own, so
     * without this the SPA's parallel API calls would all renew the same sign-in token at the same moment.
     * File sessions are already serialised by PHP.
     *
     * @template T
     * @param callable():T $work
     * @return T
     */
    public function exclusive(callable $work): mixed
    {
        if ($this->redis === null || session_status() !== PHP_SESSION_ACTIVE) {
            return $work();
        }
        $key = 'jbadmin2:session-lock:' . hash('sha256', (string) session_id());
        $owner = bin2hex(random_bytes(8));
        $held = false;
        try {
            for ($waited = 0; $waited < 100 && !$held; $waited++) {
                $held = $this->redis->set($key, $owner, 'EX', 20, 'NX') !== null;
                if (!$held) {
                    usleep(100_000);
                }
            }
        } catch (\Throwable) {
            // Redis trouble: carry on without the lock rather than fail the request.
        }
        try {
            return $work();
        } finally {
            if ($held) {
                try {
                    if ($this->redis->get($key) === $owner) {
                        $this->redis->del([$key]);
                    }
                } catch (\Throwable) {
                }
            }
        }
    }

    /** Re-reads the session from the store, picking up what another request wrote since this one started. */
    public function reload(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_reset();
        }
    }

    /** Writes the session to the store now and keeps it open for the rest of the request. */
    public function flush(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
            session_start();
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
