<?php

/**
 * Simple DB-backed limiter for login / OTP endpoints.
 *
 * Each failed attempt is recorded under a bucket (e.g. "login") and an
 * identifier (email, IP). Once RATE_LIMIT_MAX_ATTEMPTS failures happen inside
 * RATE_LIMIT_WINDOW_MINUTES the endpoint answers 429 until the window passes.
 * Identifiers are stored hashed. If the table is missing (migration not run)
 * the limiter fails open so authentication keeps working.
 */
class RateLimiter
{
    public static function maxAttempts(): int
    {
        return max(1, (int) env('RATE_LIMIT_MAX_ATTEMPTS', 5));
    }

    public static function windowMinutes(): int
    {
        return max(1, (int) env('RATE_LIMIT_WINDOW_MINUTES', 15));
    }

    /** Client IP as seen by the server (forwarded headers are spoofable, so ignored). */
    public static function ip(): string
    {
        return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    }

    public static function tooManyAttempts(string $bucket, string $identifier, ?int $max = null): bool
    {
        try {
            $stmt = Database::getConnection()->prepare(
                'SELECT COUNT(*) FROM auth_attempts
                 WHERE bucket = ? AND identifier = ? AND created_at > DATE_SUB(NOW(), INTERVAL ? MINUTE)'
            );
            $stmt->execute([$bucket, self::key($identifier), self::windowMinutes()]);
            return (int) $stmt->fetchColumn() >= ($max ?? self::maxAttempts());
        } catch (Throwable $e) {
            error_log('[FEMS] RateLimiter check failed: ' . $e->getMessage());
            return false;
        }
    }

    public static function hit(string $bucket, string $identifier): void
    {
        try {
            $db = Database::getConnection();
            $db->prepare('INSERT INTO auth_attempts (bucket, identifier) VALUES (?, ?)')
                ->execute([$bucket, self::key($identifier)]);
            // Opportunistic cleanup of old rows.
            if (random_int(1, 50) === 1) {
                $db->exec('DELETE FROM auth_attempts WHERE created_at < DATE_SUB(NOW(), INTERVAL 1 DAY)');
            }
        } catch (Throwable $e) {
            error_log('[FEMS] RateLimiter hit failed: ' . $e->getMessage());
        }
    }

    public static function clear(string $bucket, string $identifier): void
    {
        try {
            Database::getConnection()
                ->prepare('DELETE FROM auth_attempts WHERE bucket = ? AND identifier = ?')
                ->execute([$bucket, self::key($identifier)]);
        } catch (Throwable $e) {
            error_log('[FEMS] RateLimiter clear failed: ' . $e->getMessage());
        }
    }

    /** Send a 429 and stop. */
    public static function reject(): void
    {
        http_response_code(429);
        header('Retry-After: ' . (self::windowMinutes() * 60));
        echo json_encode([
            'message' => 'Too many attempts. Please wait ' . self::windowMinutes() . ' minutes and try again.',
        ]);
        exit;
    }

    private static function key(string $identifier): string
    {
        return hash('sha256', strtolower(trim($identifier)));
    }
}
