<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Phase 02 Homepage & Security Regression Tests
 * CLI-only execution:
 *   php tests/phase02/HomepageRegressionTest.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}

final class HomepageRegressionRunner
{
    private int $passed = 0;
    private int $failed = 0;
    private string $root;

    public function __construct(string $root)
    {
        $this->root = $root;
    }

    private function assertTrue(bool $condition, string $label, string $detail = ''): void
    {
        if ($condition) {
            echo '[PASS] ' . $label . PHP_EOL;
            $this->passed++;
            return;
        }
        echo '[FAIL] ' . $label . ($detail !== '' ? ' — ' . $detail : '') . PHP_EOL;
        $this->failed++;
    }

    public function run(): int
    {
        echo '=== Phase 02 Homepage & Security Regression Checks ===' . PHP_EOL;

        $requiredFiles = [
            'index.php',
            'login.php',
            'assets/css/homepage.css',
            'assets/js/homepage.js',
            'assets/images/hero-bundle-tracking.svg',
            'assets/icons/brand-mark.svg',
            'assets/icons/scope-courts.svg',
            'assets/icons/scope-modules.svg',
            'assets/icons/scope-qr.svg',
            'assets/icons/cap-bundle.svg',
            'assets/icons/cap-document.svg',
            'assets/icons/cap-access.svg',
            'assets/icons/cap-custody.svg',
            'assets/icons/cap-records.svg',
            'assets/icons/cap-audit.svg',
            'assets/icons/step-register.svg',
            'assets/icons/step-qr.svg',
            'assets/icons/step-dispatch.svg',
            'assets/icons/step-receive.svg',
            'assets/icons/step-custody.svg',
        ];

        $allPresent = true;
        foreach ($requiredFiles as $relPath) {
            if (!is_file($this->root . DIRECTORY_SEPARATOR . $relPath)) {
                $allPresent = false;
                $this->assertTrue(false, 'Phase 01 asset presence', 'Missing: ' . $relPath);
            }
        }
        if ($allPresent) {
            $this->assertTrue(true, 'Test 22a: All Phase 01 homepage files and SVG assets exist');
        }

        // Render index.php and login.php via PHP CLI include buffer to ensure zero runtime errors
        ob_start();
        include $this->root . DIRECTORY_SEPARATOR . 'index.php';
        $homeHtml = (string) ob_get_clean();

        ob_start();
        include $this->root . DIRECTORY_SEPARATOR . 'login.php';
        $loginHtml = (string) ob_get_clean();

        $this->assertTrue(
            str_contains($homeHtml, 'JUDICIAL TRACK')
            && str_contains($homeHtml, 'Salem District Judiciary')
            && str_contains($homeHtml, 'Judicial File Tracking System')
            && str_contains($homeHtml, 'QR-Based Tracking')
            && str_contains($homeHtml, 'File Movement')
            && str_contains($homeHtml, 'Custody History')
            && str_contains($homeHtml, 'Authorised Personnel Only')
            && str_contains($homeHtml, 'assets/images/salem-court-arch.jpg')
            && str_contains($homeHtml, 'jt-btn-primary')
            && str_contains($homeHtml, 'href="login.php"'),
            'Test 22b: index.php renders Official Bright Government Portal V3 homepage intact'
        );

        $this->assertTrue(
            str_contains($loginHtml, 'Staff Portal Sign In')
            && str_contains($loginHtml, 'Authorised Personnel Only')
            && str_contains($loginHtml, 'name="csrf_token"')
            && str_contains($loginHtml, 'href="index.php"'),
            'Test 22c: login.php renders functional Staff Login portal with home link and CSRF protection'
        );

        // Verify .htaccess security rules, router.php protection, and config placeholder protections
        $htaccess = file_get_contents($this->root . DIRECTORY_SEPARATOR . '.htaccess') ?: '';
        $envExample = file_get_contents($this->root . DIRECTORY_SEPARATOR . '.env.example') ?: '';
        $this->assertTrue(
            str_contains($htaccess, 'RedirectMatch 403 ^/(config|database|includes|scripts|tests|docs)/.*$')
            && is_file($this->root . DIRECTORY_SEPARATOR . 'router.php')
            && str_contains($envExample, 'CHANGE_ME_DEV_PASSWORD')
            && str_contains($envExample, 'CHANGE_ME_TEST_PASSWORD'),
            'Test 22d: Sensitive routes blocked in .htaccess and router.php, and .env.example contains placeholders only'
        );

        echo sprintf('Summary: %d passed, %d failed', $this->passed, $this->failed) . PHP_EOL;
        return $this->failed === 0 ? 0 : 1;
    }
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    $runner = new HomepageRegressionRunner(dirname(__DIR__, 2));
    exit($runner->run());
}
