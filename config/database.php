<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Phase 02 PostgreSQL PDO Connection Foundation
 *
 * Security notes:
 * - Direct web execution of this file is denied (403 Forbidden).
 * - Uses native PostgreSQL prepared statements (ATTR_EMULATE_PREPARES = false).
 * - Never exposes passwords, DSN strings, SQL errors, or stack traces to public users.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class DatabaseConfigException extends RuntimeException
{
}

final class DatabaseConnectionException extends RuntimeException
{
}

final class JudicialTrackDatabase
{
    /**
     * Load key=value pairs from an environment file without exposing values globally if unneeded.
     *
     * @return array<string, string>
     */
    public static function loadEnv(string $envFilePath): array
    {
        if (!is_file($envFilePath) || !is_readable($envFilePath)) {
            return [];
        }

        $lines = file($envFilePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return [];
        }

        $values = [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }

            $equalsPos = strpos($trimmed, '=');
            if ($equalsPos === false) {
                continue;
            }

            $key = trim(substr($trimmed, 0, $equalsPos));
            $val = trim(substr($trimmed, $equalsPos + 1));

            if ($key === '') {
                continue;
            }

            if (
                (str_starts_with($val, '"') && str_ends_with($val, '"'))
                || (str_starts_with($val, "'") && str_ends_with($val, "'"))
            ) {
                $val = substr($val, 1, -1);
            }

            $values[$key] = $val;
        }

        return $values;
    }

    /**
     * Resolve configuration for 'dev' or 'test' profile.
     *
     * @return array{
     *   profile: string,
     *   host: string,
     *   port: int,
     *   dbname: string,
     *   user: string,
     *   password: string,
     *   sslmode: string,
     *   connect_timeout: int,
     *   debug: bool
     * }
     */
    public static function resolveConfig(string $profile = 'dev', ?string $projectRoot = null): array
    {
        if (!in_array($profile, ['dev', 'test'], true)) {
            throw new DatabaseConfigException('Invalid database configuration profile requested.');
        }

        $root = $projectRoot ?? dirname(__DIR__);
        $env = [];

        $baseEnvPath = $root . DIRECTORY_SEPARATOR . '.env';
        if (is_file($baseEnvPath)) {
            $env = array_merge($env, self::loadEnv($baseEnvPath));
        }

        if ($profile === 'test') {
            $testEnvPath = $root . DIRECTORY_SEPARATOR . '.env.test';
            if (is_file($testEnvPath)) {
                $env = array_merge($env, self::loadEnv($testEnvPath));
            }
        }

        $getVar = static function (string $key, ?string $default = null) use ($env): string {
            $procVal = getenv($key);
            if ($procVal !== false && $procVal !== '') {
                return (string) $procVal;
            }
            if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
                return (string) $_ENV[$key];
            }
            if (array_key_exists($key, $env) && $env[$key] !== '') {
                return $env[$key];
            }
            if ($default !== null) {
                return $default;
            }
            throw new DatabaseConfigException(sprintf('Missing required database environment variable: %s', $key));
        };

        $prefix = $profile === 'test' ? 'TEST_DB_' : 'DB_';

        $host = $getVar($prefix . 'HOST', '127.0.0.1');
        $portRaw = $getVar($prefix . 'PORT', '5432');
        $dbname = $getVar($prefix . 'NAME');
        $user = $getVar($prefix . 'USER');
        $password = $getVar($prefix . 'PASSWORD');
        $sslmode = $getVar($prefix . 'SSLMODE', 'prefer');
        $timeoutRaw = $getVar($prefix . 'CONNECT_TIMEOUT', '5');
        $debug = strtolower($getVar('APP_DEBUG', 'false')) === 'true';

        if (str_starts_with($password, 'CHANGE_ME')) {
            throw new DatabaseConfigException(
                sprintf('Placeholder password detected for %sPASSWORD. Configure real local credentials first.', $prefix)
            );
        }

        $port = filter_var($portRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if ($port === false) {
            throw new DatabaseConfigException('Invalid PostgreSQL port number.');
        }

        $timeout = filter_var($timeoutRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 60]]);
        if ($timeout === false) {
            $timeout = 5;
        }

        return [
            'profile'         => $profile,
            'host'            => $host,
            'port'            => $port,
            'dbname'          => $dbname,
            'user'            => $user,
            'password'        => $password,
            'sslmode'         => $sslmode,
            'connect_timeout' => $timeout,
            'debug'           => $debug,
        ];
    }

    /**
     * Create a hardened PDO connection to PostgreSQL.
     */
    public static function connect(string $profile = 'dev', ?string $projectRoot = null): PDO
    {
        if (!extension_loaded('pdo_pgsql')) {
            throw new DatabaseConnectionException('The PHP pdo_pgsql extension is not loaded.');
        }

        $config = self::resolveConfig($profile, $projectRoot);

        $dsn = sprintf(
            'pgsql:host=%s;port=%d;dbname=%s;sslmode=%s;connect_timeout=%d',
            $config['host'],
            $config['port'],
            $config['dbname'],
            $config['sslmode'],
            $config['connect_timeout']
        );

        try {
            $pdo = new PDO($dsn, $config['user'], $config['password'], [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_STRINGIFY_FETCHES  => false,
            ]);

            $pdo->exec("SET TIME ZONE 'UTC'");
            $pdo->exec("SET application_name = 'judicial_track'");

            return $pdo;
        } catch (PDOException $e) {
            // Log sanitized error internally; never expose credentials or raw SQLSTATE details publicly
            error_log(sprintf('[JUDICIAL_TRACK][DB][%s] Connection failed (%s).', $profile, $e->getCode()));
            throw new DatabaseConnectionException(
                'Unable to establish a secure database connection. Check server status and configuration.'
            );
        }
    }
}
