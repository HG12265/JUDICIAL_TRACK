<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Server-Side Input Validation Helpers
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class Validator
{
    public static function cleanString(?string $value, int $maxLength = 255): string
    {
        $trimmed = trim((string) ($value ?? ''));
        if (mb_strlen($trimmed, 'UTF-8') > $maxLength) {
            return mb_substr($trimmed, 0, $maxLength, 'UTF-8');
        }
        return $trimmed;
    }

    public static function requireNonEmpty(?string $value, string $fieldLabel, int $maxLength = 255): string
    {
        $cleaned = trim((string) ($value ?? ''));
        if ($cleaned === '') {
            throw new InvalidArgumentException(sprintf('%s is required.', $fieldLabel));
        }
        if (mb_strlen($cleaned, 'UTF-8') > $maxLength) {
            throw new InvalidArgumentException(sprintf('%s must not exceed %d characters.', $fieldLabel, $maxLength));
        }
        return $cleaned;
    }

    public static function validateCode(?string $value, string $fieldLabel, int $maxLength = 50): string
    {
        $cleaned = strtoupper(self::requireNonEmpty($value, $fieldLabel, $maxLength));
        if (!preg_match('/^[A-Z0-9][A-Z0-9_-]{1,' . ($maxLength - 1) . '}$/', $cleaned)) {
            throw new InvalidArgumentException(
                sprintf('%s must start with a letter or digit and use only uppercase letters, digits, hyphens, or underscores.', $fieldLabel)
            );
        }
        return $cleaned;
    }

    public static function validateUsername(?string $value): string
    {
        $cleaned = strtolower(self::requireNonEmpty($value, 'Username', 80));
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{2,79}$/', $cleaned)) {
            throw new InvalidArgumentException(
                'Username must be 3 to 80 characters and contain only letters, digits, dots, hyphens, or underscores.'
            );
        }
        return $cleaned;
    }

    public static function validateOptionalEmail(?string $value): ?string
    {
        $cleaned = trim((string) ($value ?? ''));
        if ($cleaned === '') {
            return null;
        }
        if (strlen($cleaned) > 180 || filter_var($cleaned, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Official email address format is invalid.');
        }
        return strtolower($cleaned);
    }

    public static function validateOptionalPhone(?string $value): ?string
    {
        $cleaned = trim((string) ($value ?? ''));
        if ($cleaned === '') {
            return null;
        }
        if (!preg_match('/^[0-9+\-\s()]{6,30}$/', $cleaned)) {
            throw new InvalidArgumentException('Official phone number format is invalid.');
        }
        return $cleaned;
    }

    public static function validatePositiveInt(mixed $value, string $fieldLabel, int $min = 1, int $max = PHP_INT_MAX): int
    {
        $filtered = filter_var($value, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => $min, 'max_range' => $max],
        ]);
        if ($filtered === false) {
            throw new InvalidArgumentException(sprintf('%s must be a valid integer between %d and %d.', $fieldLabel, $min, $max));
        }
        return (int) $filtered;
    }

    public static function validateOptionalPositiveInt(mixed $value, string $fieldLabel): ?int
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        return self::validatePositiveInt($value, $fieldLabel);
    }

    public static function validatePasswordPolicy(string $password): void
    {
        if (strlen($password) < 10) {
            throw new InvalidArgumentException('Password must be at least 10 characters long.');
        }
        if (strlen($password) > 128) {
            throw new InvalidArgumentException('Password must not exceed 128 characters.');
        }
        if (!preg_match('/[A-Z]/', $password)) {
            throw new InvalidArgumentException('Password must include at least one uppercase letter.');
        }
        if (!preg_match('/[a-z]/', $password)) {
            throw new InvalidArgumentException('Password must include at least one lowercase letter.');
        }
        if (!preg_match('/[0-9]/', $password)) {
            throw new InvalidArgumentException('Password must include at least one digit.');
        }
        if (!preg_match('/[^A-Za-z0-9]/', $password)) {
            throw new InvalidArgumentException('Password must include at least one special character.');
        }
    }
}
