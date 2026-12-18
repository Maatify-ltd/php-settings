<?php

declare(strict_types=1);

namespace Maatify\Settings\Tooling;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * Shared release-artifact policy and process/filesystem helpers for RAV and PAV
 * (CI_WORKFLOW_STANDARD 10.2.0 §§2.5–2.6, COMPOSER_PACKAGE_STANDARD 11.0.0 §26,
 * LIBRARY_PRESENTATION_STANDARD 7.1.0 §20.2).
 *
 * Performs no network requests and requires no Composer autoloader.
 */
final class ReleaseArtifactPolicy
{
    public const PACKAGE_NAME = 'maatify/php-settings';
    public const DEFAULT_CHANNEL = 'packagist.org (GitHub dist)';

    /**
     * Consumer and release-facing files that MUST exist in every distributed artifact
     * (COMPOSER_PACKAGE_STANDARD §26, LIBRARY_PRESENTATION_STANDARD §6 & §20.2).
     *
     * @var list<string>
     */
    public const REQUIRED_FILES = [
        'composer.json',
        'README.md',
        'LICENSE',
        'CHANGELOG.md',
        'SECURITY.md',
        'SETTINGS_PACKAGE_REFERENCE.md',
        'llms.txt',
        'docs/guides/USAGE_GUIDE.md',
        'schema/settings.sql',
    ];

    /**
     * Release-facing documents whose exact SHA-256 hashes are highlighted for Lead
     * semantic review and PAV reference.
     *
     * @var list<string>
     */
    public const RELEASE_FACING_FILES = [
        'composer.json',
        'README.md',
        'LICENSE',
        'CHANGELOG.md',
        'SECURITY.md',
        'SETTINGS_PACKAGE_REFERENCE.md',
        'llms.txt',
        'docs/guides/USAGE_GUIDE.md',
    ];

    /**
     * Git environment variables that must be stripped before inspecting a repository
     * or checkout so caller overrides cannot redirect object resolution or worktrees.
     *
     * @var list<string>
     */
    private const STRIPPED_GIT_ENV = [
        'GIT_DIR',
        'GIT_WORK_TREE',
        'GIT_COMMON_DIR',
        'GIT_INDEX_FILE',
        'GIT_OBJECT_DIRECTORY',
        'GIT_ALTERNATE_OBJECT_DIRECTORIES',
        'GIT_NAMESPACE',
        'GIT_REPLACE_REF_BASE',
    ];

    /**
     * Composer environment variables that must be stripped in isolated invocations so
     * inherited host/global configuration cannot alter resolution or install mode.
     *
     * @var list<string>
     */
    private const STRIPPED_COMPOSER_ENV = [
        'COMPOSER',
        'COMPOSER_AUTH',
        'COMPOSER_BIN_DIR',
        'COMPOSER_CACHE_DIR',
        'COMPOSER_DISABLE_NETWORK',
        'COMPOSER_HOME',
        'COMPOSER_MIRROR_PATH_REPOS',
        'COMPOSER_NO_DEV',
        'COMPOSER_PREFER_LOWEST',
        'COMPOSER_PREFER_STABLE',
        'COMPOSER_ROOT_VERSION',
        'COMPOSER_VENDOR_DIR',
    ];

    public static function isValidSemverTarget(string $target): bool
    {
        return preg_match(
            '/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-((?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*)(?:\.(?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*))*))?(?:\+([0-9a-zA-Z-]+(?:\.[0-9a-zA-Z-]+)*))?$/',
            $target,
        ) === 1;
    }

    public static function isPrereleaseTarget(string $target): bool
    {
        return str_contains($target, '-');
    }

    public static function isValidCommitSha(string $sha): bool
    {
        return preg_match('/^[0-9a-f]{40}$/', $sha) === 1;
    }

    /**
     * Returns a non-null violation reason when a relative archive/installed path belongs
     * to a prohibited class (repository-development governance assets, dev/cache/vendor
     * artifacts, or secrets/credentials); returns null when allowed.
     */
    public static function prohibitedPathReason(string $relativePath): ?string
    {
        $normalized = ltrim(str_replace('\\', '/', $relativePath), '/');
        if ($normalized === '') {
            return null;
        }

        // Repository-development governance assets (COMPOSER_PACKAGE_STANDARD §26)
        if ($normalized === 'AGENTS.md' || str_ends_with($normalized, '/AGENTS.md')) {
            return 'repository-development governance instruction (AGENTS.md)';
        }
        if ($normalized === '.agents' || str_starts_with($normalized, '.agents/')) {
            return 'repository-development governance asset (.agents/)';
        }
        if ($normalized === '.claude' || str_starts_with($normalized, '.claude/')) {
            return 'repository-development governance adapter (.claude/)';
        }
        if ($normalized === 'docs/php-engineering-standards' || str_starts_with($normalized, 'docs/php-engineering-standards/')) {
            return 'pinned engineering standards snapshot (docs/php-engineering-standards/)';
        }
        if ($normalized === 'docs/decisions' || str_starts_with($normalized, 'docs/decisions/')) {
            return 'repository-internal decision records (docs/decisions/)';
        }

        // Vendor, lock, VCS, caches, IDE metadata
        if ($normalized === 'vendor' || str_starts_with($normalized, 'vendor/')) {
            return 'vendor directory';
        }
        if ($normalized === 'composer.lock') {
            return 'reusable library composer.lock';
        }
        if ($normalized === '.git' || str_starts_with($normalized, '.git/')) {
            return 'Git metadata directory (.git/)';
        }
        if (
            $normalized === '.phpunit.cache'
            || str_starts_with($normalized, '.phpunit.cache/')
            || $normalized === '.phpunit.result.cache'
            || $normalized === '.php-cs-fixer.cache'
        ) {
            return 'local tooling cache artifact';
        }
        if (
            $normalized === '.idea'
            || str_starts_with($normalized, '.idea/')
            || $normalized === '.vscode'
            || str_starts_with($normalized, '.vscode/')
            || basename($normalized) === '.DS_Store'
        ) {
            return 'IDE or OS metadata artifact';
        }

        // Secrets, credentials, and private keys
        $base = basename($normalized);
        if ($base === '.env' || str_starts_with($base, '.env.')) {
            return 'environment secret file (.env)';
        }
        if ($base === 'auth.json') {
            return 'Composer credential file (auth.json)';
        }
        if (
            str_ends_with($base, '.pem')
            || str_ends_with($base, '.key')
            || str_ends_with($base, '.p12')
            || str_ends_with($base, '.pfx')
            || $base === 'id_rsa'
            || $base === 'id_ed25519'
        ) {
            return 'private key or certificate artifact';
        }

        return null;
    }

    /**
     * Collects a deterministic, sorted map of relative paths to SHA-256 hex digests
     * for every regular file under $rootDir. Fails closed if any symlink is found.
     *
     * @return array<string, string>
     */
    public static function hashDirectory(string $rootDir): array
    {
        $realRoot = realpath($rootDir);
        if ($realRoot === false || !is_dir($realRoot)) {
            throw new RuntimeException(sprintf('Directory does not exist: %s', $rootDir));
        }

        $hashes = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($realRoot, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($iterator as $item) {
            if (!$item instanceof SplFileInfo) {
                continue;
            }
            $pathname = $item->getPathname();
            $relative = ltrim(str_replace('\\', '/', substr($pathname, strlen($realRoot))), '/');

            if ($item->isLink()) {
                throw new RuntimeException(sprintf('Unexpected symlink in artifact tree: %s', $relative));
            }
            if (!$item->isFile()) {
                continue;
            }

            $digest = hash_file('sha256', $pathname);
            if ($digest === false) {
                throw new RuntimeException(sprintf('Failed to hash file: %s', $relative));
            }
            $hashes[$relative] = $digest;
        }

        ksort($hashes, SORT_STRING);

        return $hashes;
    }

    /**
     * Builds a sanitized environment map for isolated Git/Composer subprocesses.
     *
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    public static function cleanEnvironment(array $overrides = []): array
    {
        $env = [];
        foreach (getenv() as $key => $value) {
            if (in_array($key, self::STRIPPED_GIT_ENV, true) || in_array($key, self::STRIPPED_COMPOSER_ENV, true)) {
                continue;
            }
            $env[$key] = $value;
        }

        $env['GIT_NO_REPLACE_OBJECTS'] = '1';
        $env['COMPOSER_NO_INTERACTION'] = '1';

        foreach ($overrides as $key => $value) {
            $env[$key] = $value;
        }

        return $env;
    }

    /**
     * Runs a subprocess without shell interpolation and returns exit code, stdout, and stderr.
     *
     * @param list<string> $command
     * @param array<string, string> $env
     * @return array{exit_code: int, stdout: string, stderr: string}
     */
    public static function runCommand(array $command, string $cwd, array $env): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $pipes = [];
        $process = proc_open($command, $descriptors, $pipes, $cwd, $env);
        $stdinPipe = self::pipe($pipes, 0);
        $stdoutPipe = self::pipe($pipes, 1);
        $stderrPipe = self::pipe($pipes, 2);
        if (!is_resource($process) || !is_resource($stdoutPipe) || !is_resource($stderrPipe)) {
            throw new RuntimeException('Failed to start subprocess: ' . implode(' ', $command));
        }

        if (is_resource($stdinPipe)) {
            fclose($stdinPipe);
        }
        $stdout = stream_get_contents($stdoutPipe);
        $stderr = stream_get_contents($stderrPipe);
        fclose($stdoutPipe);
        fclose($stderrPipe);

        $exitCode = proc_close($process);

        return [
            'exit_code' => $exitCode,
            'stdout' => $stdout === false ? '' : $stdout,
            'stderr' => $stderr === false ? '' : $stderr,
        ];
    }

    /** @return resource|null */
    private static function pipe(mixed $pipes, int $index): mixed
    {
        $pipe = is_array($pipes) ? ($pipes[$index] ?? null) : null;

        return is_resource($pipe) ? $pipe : null;
    }

    public static function createTempDir(string $prefix): string
    {
        $path = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR
            . $prefix
            . bin2hex(random_bytes(8));

        if (!mkdir($path, 0700, true) && !is_dir($path)) {
            throw new RuntimeException(sprintf('Unable to create temporary directory: %s', $path));
        }

        return $path;
    }

    public static function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            if (!$item instanceof SplFileInfo) {
                continue;
            }
            $pathname = $item->getPathname();
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($pathname);
            } else {
                @unlink($pathname);
            }
        }

        @rmdir($dir);
    }
}
