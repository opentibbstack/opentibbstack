<?php

declare(strict_types=1);

namespace Tests\Architecture\Support;

use FilesystemIterator;
use JsonException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\Process\Process;

/**
 * Runs one PHPStan fixture analysis and reads the "// EXPECT: <identifier>"
 * markers out of the fixtures it covers.
 *
 * Shared by the fixture tests for the banned calls (task T4a) and for the
 * architecture rules (task T4b), because both work the same way: a config that
 * includes the real rule file, fixtures that trip every rule, and markers that
 * say which identifier each line must report.
 */
final class PhpstanFixtureRun
{
    /** @var array<string, array<string, array<int, list<string>>>> */
    private static array $cache = [];

    /**
     * The ots.* errors one fixture config reports, indexed by file and line.
     *
     * @return array<string, array<int, list<string>>>
     *
     * @throws JsonException
     */
    public static function bans(string $skeletonDir, string $configFile): array
    {
        if (isset(self::$cache[$configFile])) {
            return self::$cache[$configFile];
        }

        $process = new Process(
            [
                PHP_BINARY,
                'vendor/phpstan/phpstan/phpstan.phar',
                'analyse',
                '--configuration='.$configFile,
                '--error-format=json',
                '--no-progress',
                '--no-ansi',
            ],
            $skeletonDir,
            // PHPStan switches to its own agent report format, overriding
            // --error-format, when it detects it is running under an AI coding
            // agent. These vars are cleared for the child process so the test
            // always parses the documented json format, whoever runs it.
            [
                'AI_AGENT' => false,
                'CLAUDECODE' => false,
                'CLAUDE_CODE_ENTRYPOINT' => false,
            ],
            null,
            300.0,
        );
        $process->run();

        $decoded = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($decoded) || ! isset($decoded['files']) || ! is_array($decoded['files'])) {
            throw new RuntimeException(
                "PHPStan produced no usable fixture report for [{$configFile}].\nSTDOUT: {$process->getOutput()}\nSTDERR: {$process->getErrorOutput()}"
            );
        }

        $bans = [];

        foreach ($decoded['files'] as $file => $report) {
            $path = self::normalisePath((string) $file);

            foreach ($report['messages'] ?? [] as $message) {
                $identifier = (string) ($message['identifier'] ?? '');

                // Everything the OTS rule files report is identified ots.*. The
                // fixtures also trip a few unrelated PHPStan errors on purpose
                // (mcrypt_* no longer exists in PHP 8.4), and those are not
                // these tests' business.
                if (! str_starts_with($identifier, 'ots.')) {
                    continue;
                }

                $bans[$path][(int) $message['line']][] = $identifier;
            }
        }

        return self::$cache[$configFile] = $bans;
    }

    /**
     * Read the "// EXPECT: <identifier>" markers out of a fixture directory.
     *
     * @return array<string, array{0: string, 1: int, 2: string}>
     */
    public static function expectedBans(string $bannedDir): array
    {
        $expected = [];

        foreach (self::phpFiles($bannedDir) as $file) {
            $path = self::normalisePath($file);
            $lines = file($file, FILE_IGNORE_NEW_LINES);

            if ($lines === false) {
                throw new RuntimeException("Cannot read fixture [{$file}].");
            }

            foreach ($lines as $index => $line) {
                if (preg_match('~//\s*EXPECT:\s*(\S+)~', $line, $match) !== 1) {
                    continue;
                }

                $lineNumber = $index + 1;
                $name = basename($file).':'.$lineNumber.' reports '.$match[1];
                $expected[$name] = [$path, $lineNumber, $match[1]];
            }
        }

        if ($expected === []) {
            throw new RuntimeException("No EXPECT markers found under [{$bannedDir}].");
        }

        return $expected;
    }

    /**
     * Fixture lines that report an ots.* error without an EXPECT marker saying
     * so, which is how a widened rule is caught.
     *
     * @param  list<string>  $bannedDirs
     * @return list<string>
     *
     * @throws JsonException
     */
    public static function unexpectedBans(string $skeletonDir, string $configFile, array $bannedDirs): array
    {
        $expected = [];

        foreach ($bannedDirs as $bannedDir) {
            foreach (self::expectedBans($bannedDir) as [$file, $line, $identifier]) {
                $expected[$file][$line][] = $identifier;
            }
        }

        $unexpected = [];

        foreach (self::bans($skeletonDir, $configFile) as $file => $lines) {
            foreach ($lines as $line => $identifiers) {
                foreach (array_unique($identifiers) as $identifier) {
                    if (! in_array($identifier, $expected[$file][$line] ?? [], true)) {
                        $unexpected[] = basename($file).':'.$line.' '.$identifier;
                    }
                }
            }
        }

        return $unexpected;
    }

    /**
     * @return list<string>
     */
    public static function phpFiles(string $path): array
    {
        if (is_file($path)) {
            return [$path];
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $entry) {
            if ($entry instanceof SplFileInfo && $entry->getExtension() === 'php') {
                $files[] = $entry->getPathname();
            }
        }

        sort($files);

        return $files;
    }

    public static function normalisePath(string $path): string
    {
        $real = realpath($path);

        return str_replace('\\', '/', $real === false ? $path : $real);
    }
}
