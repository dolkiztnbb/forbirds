<?php
declare(strict_types=1);

namespace ForBirds;

/** Persistent login with a fixed, server-enforced configurable lifetime (not sliding). */
final class AuthSession
{
    private static int $lifetime;

    public static function start(array $config): void
    {
        self::$lifetime = $config['session_lifetime'];
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.save_path', $config['storage'] . '/sessions');
        // Cookie persistence alone is insufficient: PHP must retain the session too.
        ini_set('session.gc_maxlifetime', (string) self::$lifetime);
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '100');
        session_name('forbirds_session');
        session_set_cookie_params([
            'lifetime' => self::$lifetime, 'path' => '/', 'secure' => $config['secure_cookie'],
            'httponly' => true, 'samesite' => 'Lax',
        ]);
        if (!session_start()) throw new \RuntimeException('Cannot start session.');
        // Upgrade a still-valid login created before persistent sessions were introduced.
        if (isset($_SESSION['user_id']) && !isset($_SESSION['auth_expires_at'])) {
            $_SESSION['auth_expires_at'] = time() + self::$lifetime;
            $params = session_get_cookie_params();
            setcookie(session_name(), session_id(), [
                'expires' => $_SESSION['auth_expires_at'], 'path' => $params['path'],
                'secure' => $params['secure'], 'httponly' => true, 'samesite' => 'Lax',
            ]);
        }
        if (self::expire()) session_regenerate_id(true);
        $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    }

    public static function login(int $id, int $lifetime): void
    {
        self::$lifetime = $lifetime;
        session_regenerate_id(true);
        $_SESSION = ['user_id' => $id, 'csrf' => bin2hex(random_bytes(32)),
            'auth_expires_at' => time() + self::$lifetime];
    }

    /** Also usable on read-and-close SSE snapshots, without writing/locking a session. */
    public static function expire(?int $now = null): bool
    {
        if (!isset($_SESSION['user_id'])) return false;
        $deadline = $_SESSION['auth_expires_at'] ?? null;
        if (is_int($deadline) && $deadline > ($now ?? time())) return false;
        // Drop identity, privileged privacy flags and the old CSRF token together.
        $_SESSION = ['csrf' => bin2hex(random_bytes(32))];
        return true;
    }
}
