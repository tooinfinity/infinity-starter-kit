<?php

declare(strict_types=1);

namespace Tests\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Process\Process;

/**
 * Manages isolated real generated-project fixtures for installer testing.
 */
final class GeneratedProjectFixture
{
    public static function create(): string
    {
        $baseTempDir = storage_path('framework/testing');
        if (! is_dir($baseTempDir)) {
            mkdir($baseTempDir, 0755, true);
        }

        $tempDir = $baseTempDir.'/generated_project_'.uniqid();
        mkdir($tempDir, 0755, true);
        mkdir($tempDir.'/.git', 0755, true);

        $root = base_path();
        $filesOutput = shell_exec('git -C '.escapeshellarg($root).' ls-files -c -o --exclude-standard') ?: '';
        $files = array_filter(explode("\n", mb_trim($filesOutput)));

        foreach ($files as $file) {
            $source = $root.'/'.$file;
            $dest = $tempDir.'/'.$file;

            if (! is_file($source)) {
                continue;
            }

            $destDir = dirname($dest);
            if (! is_dir($destDir)) {
                mkdir($destDir, 0755, true);
            }

            copy($source, $dest);
        }

        foreach ([
            'bootstrap/cache',
            'storage/app',
            'storage/framework/cache',
            'storage/framework/sessions',
            'storage/framework/testing',
            'storage/framework/views',
            'storage/logs',
            'database',
        ] as $dir) {
            if (! is_dir($tempDir.'/'.$dir)) {
                mkdir($tempDir.'/'.$dir, 0755, true);
            }
        }

        copy($root.'/.env.example', $tempDir.'/.env');
        touch($tempDir.'/database/database.sqlite');

        $envContent = (string) file_get_contents($tempDir.'/.env');
        $envContent = (string) preg_replace('/^#?\s*DB_CONNECTION=.*$/m', 'DB_CONNECTION=sqlite', $envContent);
        $envContent = (string) preg_replace('/^#?\s*DB_DATABASE=.*$/m', 'DB_DATABASE='.$tempDir.'/database/database.sqlite', $envContent);
        file_put_contents($tempDir.'/.env', $envContent);

        // Copy vendor and node_modules using copy-on-write reflinks when supported (falling back to -a/copy on macOS/BSD)
        // so Composer and Bun can mutate lockfiles and packages in complete isolation.
        $copyArgs = PHP_OS_FAMILY === 'Darwin' ? ['cp', '-R', '-p'] : ['cp', '-a', '--reflink=auto'];

        new Process([...$copyArgs, $root.'/vendor', $tempDir.'/vendor'])
            ->setTimeout(120)
            ->mustRun();

        if (is_dir($root.'/node_modules')) {
            new Process([...$copyArgs, $root.'/node_modules', $tempDir.'/node_modules'])
                ->setTimeout(120)
                ->mustRun();
        }

        // Prepare SQLite database schema for real installation.
        self::run($tempDir, [PHP_BINARY, 'artisan', 'key:generate', '--no-interaction'], [], 60)->mustRun();

        return $tempDir;
    }

    public static function remove(string $dir): void
    {
        $base = realpath(storage_path('framework/testing'));
        $resolved = realpath($dir);

        if ($base === false || $resolved === false || dirname($resolved) !== $base || ! str_starts_with(basename($resolved), 'generated_project_')) {
            return;
        }

        new Process(['rm', '-rf', $resolved])
            ->setTimeout(60)
            ->run();
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $env
     */
    public static function run(string $dir, array $command, array $env = [], int $timeout = 300, ?string $input = null): Process
    {
        $baseEnv = getenv();
        $envClean = is_array($baseEnv) ? $baseEnv : [];

        $existing = mb_trim($envClean['NODE_OPTIONS'] ?? '');
        $dnsOption = '--dns-result-order=ipv4first';
        $nodeOptions = $existing !== '' && ! str_contains($existing, $dnsOption)
            ? "{$existing} {$dnsOption}"
            : ($existing !== '' ? $existing : $dnsOption);

        $mergedEnv = array_merge($envClean, [
            'APP_ENV' => 'local',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $dir.'/database/database.sqlite',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'NODE_OPTIONS' => $nodeOptions,
            'TMPDIR' => $dir.'/storage/framework/testing',
        ], $env);

        $process = new Process($command, $dir, $mergedEnv, $input, $timeout);
        $process->run();

        return $process;
    }

    public static function assertCleanOfInstallerArtifacts(string $tempDir, bool $authorizationEnabled = true): void
    {
        $removedPaths = [
            'chisel.php',
            'chisel-paths.php',
            'app/Console/Commands/InstallFeaturesCommand.php',
            'app/Console/Commands/SetupAdminUserCommand.php',
            'app/Chisel',
            'tests/Support',
            'tests/Feature/Authorization/SetupAdminUserCommandTest.php',
            'tests/Feature/Chisel',
            'tests/Unit/Chisel',
        ];

        if (! $authorizationEnabled) {
            $removedPaths[] = 'app/Console/Commands/SetupAuthorizationCommand.php';
            $removedPaths[] = 'app/Console/Commands/CreateAdminCommand.php';
        }

        foreach ($removedPaths as $path) {
            expect(file_exists($tempDir.'/'.$path))
                ->toBeFalse("Expected installer artifact [{$path}] to be removed from generated project.");
        }

        if ($authorizationEnabled) {
            expect(file_exists($tempDir.'/app/Console/Commands/SetupAuthorizationCommand.php'))
                ->toBeTrue('Expected SetupAuthorizationCommand.php to remain in generated project when authorization is enabled.');
            expect(file_exists($tempDir.'/app/Console/Commands/CreateAdminCommand.php'))
                ->toBeTrue('Expected CreateAdminCommand.php to remain in generated project when authorization is enabled.');
        }

        $composerJson = json_decode((string) file_get_contents($tempDir.'/composer.json'), true);
        expect($composerJson)->toBeArray()
            ->and($composerJson['require-dev']['laravel/chisel'] ?? null)->toBeNull();

        $postCreateCmds = $composerJson['scripts']['post-create-project-cmd'] ?? [];
        foreach ($postCreateCmds as $cmd) {
            expect($cmd)->not->toContain('install:features')
                ->and($cmd)->not->toContain('chisel');
        }

        $scripts = $composerJson['scripts'] ?? [];
        expect($scripts)->not->toHaveKey('docs:generate')
            ->and($scripts)->not->toHaveKey('docs:check')
            ->and($scripts)->not->toHaveKey('test:installer')
            ->and($scripts)->not->toHaveKey('test:smoke');

        if (isset($scripts['test:lint']) && is_array($scripts['test:lint'])) {
            foreach ($scripts['test:lint'] as $lintCmd) {
                expect($lintCmd)->not->toContain('chisel:docs');
            }
        }

        if (isset($scripts['test:coverage']) && is_string($scripts['test:coverage'])) {
            expect($scripts['test:coverage'])->not->toContain('--exclude-group=installer');
        }

        $phpstanContent = (string) file_get_contents($tempDir.'/phpstan.neon');
        expect($phpstanContent)->not->toContain('chisel.php')
            ->and($phpstanContent)->not->toContain('bootstrapFiles:');

        $phpunitContent = (string) file_get_contents($tempDir.'/phpunit.xml');
        expect($phpunitContent)->not->toContain('InstallFeaturesCommand.php');

        // Recursively scan generated project files for stale references
        $forbiddenTokens = [
            'InstallFeaturesCommand',
            'SetupAdminUserCommand',
            'chisel.php',
            'chisel-paths.php',
            'Laravel\\Chisel',
            'laravel/chisel',
            'install:features',
            '@chisel-',
            '@end-chisel-',
        ];

        if (! $authorizationEnabled) {
            $forbiddenTokens[] = 'SetupAuthorizationCommand';
            $forbiddenTokens[] = 'CreateAdminCommand';
        }

        $scanDirs = ['app', 'bootstrap', 'config', 'database', 'lang', 'resources', 'routes', 'tests'];
        foreach ($scanDirs as $scanDir) {
            if (! is_dir($tempDir.'/'.$scanDir)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($tempDir.'/'.$scanDir, FilesystemIterator::SKIP_DOTS)
            );

            /** @var SplFileInfo $file */
            foreach ($iterator as $file) {
                if (! $file->isFile()) {
                    continue;
                }

                $content = (string) file_get_contents($file->getPathname());
                $relativePath = str_replace($tempDir.'/', '', $file->getPathname());

                foreach ($forbiddenTokens as $token) {
                    expect($content)->not->toContain(
                        $token,
                        "Found stale reference [{$token}] in [{$relativePath}]"
                    );
                }
            }
        }

        $guidelineForbiddenTokens = [
            'Chisel',
            'FeatureRegistry',
            'install:features',
            'test:installer',
            'app.chisel',
        ];

        foreach (['AGENTS.md', 'CLAUDE.md', 'GEMINI.md'] as $guidelineFile) {
            $guidelinePath = $tempDir.'/'.$guidelineFile;
            if (file_exists($guidelinePath)) {
                $guidelineContent = (string) file_get_contents($guidelinePath);
                foreach ($guidelineForbiddenTokens as $token) {
                    expect($guidelineContent)->not->toContain(
                        $token,
                        "Found stale reference [{$token}] in generated guideline file [{$guidelineFile}]"
                    );
                }
            }
        }
    }
}
