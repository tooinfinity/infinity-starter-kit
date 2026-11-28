<?php

declare(strict_types=1);

use App\Chisel\Installer\Profile;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\Support\GeneratedApplicationSmokePipeline;
use Tests\Support\GeneratedProjectFixture;

/**
 * Boots an isolated generated-project fixture and executes `artisan install:features` non-interactively.
 *
 * @param  array{auth_features: list<string>, optional_modules: list<string>}  $answers
 * @return array{dir: string, cleanup: Closure(): void}
 */
function installGeneratedApp(array $answers): array
{
    $projectDir = GeneratedProjectFixture::create();

    try {
        // Remove composer.lock so ComposerLockSynchronizer does not invoke network-dependent `composer update`
        // in offline/sandboxed test environments while still pruning composer.json.
        File::delete($projectDir.'/composer.lock');

        $encodedAnswers = json_encode($answers, JSON_THROW_ON_ERROR);
        $installProcess = GeneratedProjectFixture::run(
            $projectDir,
            [PHP_BINARY, 'artisan', 'install:features', '--no-interaction', '--answers='.$encodedAnswers],
            ['LARAVEL_INSTALLER_NO_NODE' => 'true'],
            300,
        );

        expect($installProcess->getExitCode())->toBe(
            0,
            "Non-interactive `install:features` failed for answers {$encodedAnswers}:\n"
            .$installProcess->getOutput()."\n".$installProcess->getErrorOutput()
        );

        return [
            'dir' => $projectDir,
            'cleanup' => static function () use ($projectDir): void {
                GeneratedProjectFixture::remove($projectDir);
            },
        ];
    } catch (Throwable $throwable) {
        GeneratedProjectFixture::remove($projectDir);

        throw $throwable;
    }
}

/**
 * Verifies generated app boot, migrations, routes, TypeScript, Vite build, and clean installer removal.
 */
function assertGeneratedAppCompilesAndBoots(string $projectDir, string $label, bool $hasAuthorization): void
{
    GeneratedProjectFixture::assertCleanOfInstallerArtifacts($projectDir, $hasAuthorization);

    $about = GeneratedProjectFixture::run($projectDir, [PHP_BINARY, 'artisan', 'about']);
    expect($about->getExitCode())->toBe(0, "[{$label}] `artisan about` failed:\n".$about->getOutput()."\n".$about->getErrorOutput());

    $migrateStatus = GeneratedProjectFixture::run($projectDir, [PHP_BINARY, 'artisan', 'migrate:status']);
    expect($migrateStatus->getExitCode())->toBe(0, "[{$label}] `artisan migrate:status` failed:\n".$migrateStatus->getOutput()."\n".$migrateStatus->getErrorOutput())
        ->and($migrateStatus->getOutput())->not->toContain('Pending');

    $routeList = GeneratedProjectFixture::run($projectDir, [PHP_BINARY, 'artisan', 'route:list', '--json']);
    expect($routeList->getExitCode())->toBe(0, "[{$label}] `artisan route:list` failed:\n".$routeList->getOutput()."\n".$routeList->getErrorOutput());

    $ts = GeneratedProjectFixture::run($projectDir, ['bun', 'run', 'test:types']);
    expect($ts->getExitCode())->toBe(0, "[{$label}] `bun run test:types` failed:\n".$ts->getOutput()."\n".$ts->getErrorOutput());

    $build = GeneratedProjectFixture::run($projectDir, ['bun', 'run', 'build']);
    expect($build->getExitCode())->toBe(0, "[{$label}] `bun run build` failed:\n".$build->getOutput()."\n".$build->getErrorOutput())
        ->and(file_exists($projectDir.'/public/build/manifest.json'))->toBeTrue("[{$label}] Vite manifest missing after build.");
}

/**
 * @param  list<string>  $presentTables
 * @param  list<string>  $absentTables
 * @param  array<string, list<string>>  $presentColumns
 * @param  array<string, list<string>>  $absentColumns
 */
function assertGeneratedSchema(
    string $projectDir,
    string $label,
    array $presentTables,
    array $absentTables,
    array $presentColumns,
    array $absentColumns,
): void {
    $script = sprintf(
        'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(%s::class)->bootstrap(); '
        .'$presentTables = %s; $absentTables = %s; $presentColumns = %s; $absentColumns = %s; $errors = []; '
        .'foreach ($presentTables as $t) { if (! %s::hasTable($t)) { $errors[] = "Missing table: {$t}"; } } '
        .'foreach ($absentTables as $t) { if (%s::hasTable($t)) { $errors[] = "Unexpected table: {$t}"; } } '
        .'foreach ($presentColumns as $t => $cols) { foreach ($cols as $c) { if (! %s::hasColumn($t, $c)) { $errors[] = "Missing column {$t}.{$c}"; } } } '
        .'foreach ($absentColumns as $t => $cols) { foreach ($cols as $c) { if (%s::hasColumn($t, $c)) { $errors[] = "Unexpected column {$t}.{$c}"; } } } '
        .'echo json_encode(["ok" => empty($errors), "errors" => $errors]);',
        Kernel::class,
        var_export($presentTables, true),
        var_export($absentTables, true),
        var_export($presentColumns, true),
        var_export($absentColumns, true),
        Schema::class,
        Schema::class,
        Schema::class,
        Schema::class,
    );

    $process = GeneratedProjectFixture::run($projectDir, [PHP_BINARY, '-r', $script]);
    expect($process->getExitCode())->toBe(0, "[{$label}] Schema check failed:\n".$process->getErrorOutput());

    /** @var array{ok: bool, errors: list<string>}|null $result */
    $result = json_decode($process->getOutput(), true);
    expect($result)->toBeArray()
        ->and($result['ok'])->toBeTrue("[{$label}] Schema mismatch: ".implode(', ', $result['errors'] ?? []));
}

/**
 * @param  list<string>  $paths
 * @return array<string, array{status: int, inertia: bool}>
 */
function handleGeneratedRequests(string $projectDir, string $label, array $paths): array
{
    $script = sprintf(
        'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(%s::class)->bootstrap(); '
        .'$inertia = $app->make(%s::class); $results = []; '
        .'foreach (%s as $path) { '
        .'$baseReq = %s::create($path, "GET"); '
        .'$version = $inertia->version($baseReq); '
        .'$server = ["HTTP_X_INERTIA" => "true"]; '
        .'if ($version !== null) { $server["HTTP_X_INERTIA_VERSION"] = $version; } '
        .'$res = $app->handle(%s::create($path, "GET", [], [], [], $server)); '
        .'$results[$path] = ["status" => $res->getStatusCode(), "inertia" => $res->headers->get("X-Inertia") === "true"]; '
        .'} echo json_encode($results);',
        Kernel::class,
        HandleInertiaRequests::class,
        var_export($paths, true),
        Request::class,
        Request::class,
    );

    $process = GeneratedProjectFixture::run($projectDir, [PHP_BINARY, '-r', $script]);
    expect($process->getExitCode())->toBe(0, "[{$label}] HTTP request check failed:\n".$process->getErrorOutput());

    /** @var array<string, array{status: int, inertia: bool}>|null $decoded */
    $decoded = json_decode($process->getOutput(), true);
    expect($decoded)->toBeArray();

    return $decoded;
}

describe('Representative Generated Application Combinations', function (): void {
    it('installs full profile non-interactively and passes full smoke pipeline and generated test suite', function (): void {
        $profile = Profile::fromName(Profile::FULL);
        $app = installGeneratedApp(Profile::answersFor(Profile::FULL));

        try {
            $dir = $app['dir'];

            // Build frontend assets first so Vite manifest exists for GeneratedApplicationSmokePipeline
            $build = GeneratedProjectFixture::run($dir, ['bun', 'run', 'build']);
            expect($build->getExitCode())->toBe(0, "Frontend build failed:\n".$build->getOutput()."\n".$build->getErrorOutput());

            GeneratedApplicationSmokePipeline::validateApplicationBoot($dir, $profile);
            GeneratedApplicationSmokePipeline::validateDatabase($dir, $profile);
            GeneratedApplicationSmokePipeline::validateRoutesAndConfig($dir, $profile);
            GeneratedApplicationSmokePipeline::validateFrontend($dir, $profile);
            GeneratedApplicationSmokePipeline::validateTypeScript($dir, $profile);
            GeneratedApplicationSmokePipeline::validateHttpRequests($dir, $profile);
            GeneratedApplicationSmokePipeline::validateFeatureAbsence($dir, $profile);

            $pest = GeneratedProjectFixture::run(
                $dir,
                [PHP_BINARY, 'vendor/bin/pest', '--testsuite=Feature', '--parallel'],
                ['APP_ENV' => 'testing'],
            );
            expect($pest->getExitCode())->toBe(0, "Generated app Pest suite failed:\n".$pest->getOutput()."\n".$pest->getErrorOutput());
        } finally {
            ($app['cleanup'])();
        }
    });

    it('installs minimal profile non-interactively with all optional modules and extra auth features stripped', function (): void {
        $profile = Profile::fromName(Profile::MINIMAL);
        $app = installGeneratedApp(Profile::answersFor(Profile::MINIMAL));

        try {
            $dir = $app['dir'];

            $build = GeneratedProjectFixture::run($dir, ['bun', 'run', 'build']);
            expect($build->getExitCode())->toBe(0, "Frontend build failed:\n".$build->getOutput()."\n".$build->getErrorOutput());

            GeneratedApplicationSmokePipeline::validateApplicationBoot($dir, $profile);
            GeneratedApplicationSmokePipeline::validateDatabase($dir, $profile);
            GeneratedApplicationSmokePipeline::validateRoutesAndConfig($dir, $profile);
            GeneratedApplicationSmokePipeline::validateFrontend($dir, $profile);
            GeneratedApplicationSmokePipeline::validateTypeScript($dir, $profile);
            GeneratedApplicationSmokePipeline::validateHttpRequests($dir, $profile);
            GeneratedApplicationSmokePipeline::validateFeatureAbsence($dir, $profile);

            $userModel = (string) file_get_contents($dir.'/app/Models/User.php');
            expect($userModel)
                ->not->toContain('implements ')
                ->not->toContain('HasRoles')
                ->not->toContain('TwoFactorAuthenticatable')
                ->not->toContain('MustVerifyEmail')
                ->not->toContain('HasLocalePreference')
                ->not->toContain('notificationPreferences')
                ->not->toContain('canManage');

            $pest = GeneratedProjectFixture::run(
                $dir,
                [PHP_BINARY, 'vendor/bin/pest', '--testsuite=Feature', '--parallel'],
                ['APP_ENV' => 'testing'],
            );
            expect($pest->getExitCode())->toBe(0, "Minimal generated app Pest suite failed:\n".$pest->getOutput()."\n".$pest->getErrorOutput());
        } finally {
            ($app['cleanup'])();
        }
    });

    it('verifies User model and shared frontend coupling when authorization, notifications, localization, email-verification are ON without two-factor or user-management', function (): void {
        $app = installGeneratedApp([
            'auth_features' => ['login', 'logout', 'registration', 'email-verification', 'password-update'],
            'optional_modules' => ['authorization', 'notifications', 'localization'],
        ]);

        try {
            $dir = $app['dir'];
            $label = 'auth+notif+loc-no-2fa-no-users';

            assertGeneratedAppCompilesAndBoots($dir, $label, true);

            assertGeneratedSchema(
                $dir,
                $label,
                presentTables: ['users', 'roles', 'permissions', 'notifications', 'notification_preferences'],
                absentTables: ['settings', 'activity_log'],
                presentColumns: ['users' => ['email_verified_at', 'locale']],
                absentColumns: ['users' => ['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at', 'is_active']],
            );

            $userModel = (string) file_get_contents($dir.'/app/Models/User.php');
            expect($userModel)
                ->toContain('implements HasLocalePreference, MustVerifyEmail')
                ->toContain('use HasRoles;')
                ->toContain('function notificationPreferences(')
                ->not->toContain('TwoFactorAuthenticatable')
                ->not->toContain('canManage');

            $composer = json_decode((string) file_get_contents($dir.'/composer.json'), true);
            expect(isset($composer['require']['spatie/laravel-permission']))->toBeTrue()
                ->and(isset($composer['require']['erag/laravel-lang-sync-inertia']))->toBeTrue()
                ->and(isset($composer['require']['spatie/laravel-data']))->toBeFalse()
                ->and(isset($composer['require']['spatie/laravel-activitylog']))->toBeFalse();

            $responses = handleGeneratedRequests($dir, $label, ['/', '/login', '/register']);
            expect($responses['/']['status'])->toBe(200)
                ->and($responses['/login']['status'])->toBe(200)
                ->and($responses['/login']['inertia'])->toBeTrue()
                ->and($responses['/register']['status'])->toBe(200);

            $pest = GeneratedProjectFixture::run(
                $dir,
                [PHP_BINARY, 'vendor/bin/pest', '--testsuite=Feature', '--parallel'],
                ['APP_ENV' => 'testing'],
            );
            expect($pest->getExitCode())->toBe(0, "[{$label}] Generated app Pest suite failed:\n".$pest->getOutput()."\n".$pest->getErrorOutput());
        } finally {
            ($app['cleanup'])();
        }
    });

    it('verifies shared spatie/laravel-data retention and User model coupling with user-management and two-factor ON but audit-trails, notifications, localization, email-verification OFF', function (): void {
        $app = installGeneratedApp([
            'auth_features' => ['login', 'logout', 'two-factor'],
            'optional_modules' => ['authorization', 'user-management'],
        ]);

        try {
            $dir = $app['dir'];
            $label = 'users+2fa-no-audit-no-notif-no-loc';

            assertGeneratedAppCompilesAndBoots($dir, $label, true);

            assertGeneratedSchema(
                $dir,
                $label,
                presentTables: ['users', 'roles', 'permissions'],
                absentTables: ['settings', 'notifications', 'notification_preferences', 'activity_log'],
                presentColumns: ['users' => ['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at', 'is_active']],
                absentColumns: ['users' => ['email_verified_at', 'locale']],
            );

            $userModel = (string) file_get_contents($dir.'/app/Models/User.php');
            expect($userModel)
                ->not->toContain('implements ')
                ->toContain('use HasRoles;')
                ->toContain('use TwoFactorAuthenticatable;')
                ->toContain('function canManage(')
                ->not->toContain('MustVerifyEmail')
                ->not->toContain('HasLocalePreference')
                ->not->toContain('notificationPreferences');

            $composer = json_decode((string) file_get_contents($dir.'/composer.json'), true);
            expect(isset($composer['require']['spatie/laravel-data']))->toBeTrue()
                ->and(isset($composer['require']['spatie/laravel-permission']))->toBeTrue()
                ->and(isset($composer['require']['spatie/laravel-activitylog']))->toBeFalse()
                ->and(isset($composer['require']['erag/laravel-lang-sync-inertia']))->toBeFalse();

            $pest = GeneratedProjectFixture::run(
                $dir,
                [PHP_BINARY, 'vendor/bin/pest', '--testsuite=Feature', '--parallel'],
                ['APP_ENV' => 'testing'],
            );
            expect($pest->getExitCode())->toBe(0, "[{$label}] Generated app Pest suite failed:\n".$pest->getOutput()."\n".$pest->getErrorOutput());
        } finally {
            ($app['cleanup'])();
        }
    });

    it('verifies auth-less localization combination boots, builds, and serves public routes without auth', function (): void {
        $app = installGeneratedApp([
            'auth_features' => [],
            'optional_modules' => ['localization'],
        ]);

        try {
            $dir = $app['dir'];
            $label = 'authless-localization';

            assertGeneratedAppCompilesAndBoots($dir, $label, false);

            assertGeneratedSchema(
                $dir,
                $label,
                presentTables: ['users'],
                absentTables: ['roles', 'permissions', 'settings', 'notifications', 'notification_preferences', 'activity_log'],
                presentColumns: ['users' => ['locale']],
                absentColumns: ['users' => ['email_verified_at', 'two_factor_secret', 'is_active']],
            );

            $userModel = (string) file_get_contents($dir.'/app/Models/User.php');
            expect($userModel)
                ->toContain('implements HasLocalePreference')
                ->not->toContain('MustVerifyEmail')
                ->not->toContain('HasRoles')
                ->not->toContain('TwoFactorAuthenticatable');

            $responses = handleGeneratedRequests($dir, $label, ['/', '/login']);
            expect($responses['/']['status'])->toBe(200)
                ->and($responses['/login']['status'])->toBe(404);

            $pest = GeneratedProjectFixture::run(
                $dir,
                [PHP_BINARY, 'vendor/bin/pest', '--testsuite=Feature', '--parallel'],
                ['APP_ENV' => 'testing'],
            );
            expect($pest->getExitCode())->toBe(0, "[{$label}] Generated app Pest suite failed:\n".$pest->getOutput()."\n".$pest->getErrorOutput());
        } finally {
            ($app['cleanup'])();
        }
    });
})->group('installer-e2e');
