<?php

namespace App\Services;

use App\Http\Controllers\Api\V1\SettingsController;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;

class SecurityService
{
    public static function settings(): array
    {
        return SettingsController::allSettings();
    }

    public static function maxLoginAttempts(): int
    {
        return max(1, (int) (self::settings()['security_max_login_attempts'] ?? 5));
    }

    public static function lockoutMinutes(): int
    {
        return max(1, (int) (self::settings()['security_lockout_minutes'] ?? 15));
    }

    public static function checkRateLimit(string $key): ?int
    {
        if (RateLimiter::tooManyAttempts($key, self::maxLoginAttempts())) {
            return max(1, RateLimiter::availableIn($key));
        }
        return null;
    }

    public static function recordFailure(string $key, Request $request, string $action, string $description): void
    {
        $max = self::maxLoginAttempts();
        $decaySeconds = self::lockoutMinutes() * 60;
        RateLimiter::hit($key, $decaySeconds);

        $settings = self::settings();
        if (($settings['security_audit_failed_logins'] ?? '1') === '1') {
            AuditLogger::log($request, $action, 'security', null, $description . ' (IP: ' . $request->ip() . ')');
        }

        if (RateLimiter::attempts($key) >= $max) {
            AuditLogger::log(
                $request,
                'auth.lockout',
                'security',
                null,
                "Account/terminal locked out for " . self::lockoutMinutes() . "m after {$max} failed attempts ({$description})"
            );
        }
    }

    public static function clearFailures(string $key): void
    {
        RateLimiter::clear($key);
    }

    /**
     * Validate password against configured security policy.
     * Returns an error message string if invalid, or null if valid.
     */
    public static function validatePasswordStrength(string $password): ?string
    {
        $settings = self::settings();
        $minLen = max(6, (int) ($settings['security_password_min_length'] ?? 6));

        if (strlen($password) < $minLen) {
            return "Password must be at least {$minLen} characters long.";
        }

        if (($settings['security_password_require_mixed'] ?? '0') === '1') {
            if (!preg_match('/[A-Z]/', $password) || !preg_match('/[0-9]/', $password)) {
                return 'Password must contain at least one uppercase letter and one number.';
            }
        }

        return null;
    }

    public static function tokenExpiration(): ?Carbon
    {
        $minutes = (int) (self::settings()['security_session_timeout_minutes'] ?? 480);
        if ($minutes <= 0) {
            return null;
        }
        return now()->addMinutes($minutes);
    }

    public static function singleSessionOnly(): bool
    {
        return (self::settings()['security_single_session_only'] ?? '0') === '1';
    }

    public static function isIpAllowed(Request $request): bool
    {
        $raw = trim((string) (self::settings()['security_ip_allowlist'] ?? ''));
        if ($raw === '') {
            return true;
        }

        $ip = (string) $request->ip();
        $allowed = array_values(array_filter(array_map('trim', explode(',', $raw))));
        if (empty($allowed)) {
            return true;
        }

        if (in_array($ip, $allowed, true)) {
            return true;
        }

        // Always allow localhost in local dev so admins don't accidentally lock themselves out
        if (app()->environment('local') && in_array($ip, ['127.0.0.1', '::1'], true)) {
            return true;
        }

        return false;
    }
}
