<?php

declare(strict_types=1);

namespace Tests\Architecture\Support;

use JsonException;
use RuntimeException;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/**
 * Runs the Deptrac fixture analysis and reads the
 * "// EXPECT-VIOLATION: <FromLayer> on <ToLayer>" markers out of the fixtures.
 *
 * A marker belongs to the class it sits in, so the expectation is a triple of
 * depending class, from-layer and to-layer. That is stronger than counting
 * violations: it proves the right class, in the right layer, was reported.
 */
final class DeptracFixtureRun
{
    /** @var array<string, array<string, mixed>>|null */
    private static ?array $report = null;

    /**
     * The decoded Deptrac json report for the fixtures.
     *
     * @return array<string, mixed>
     *
     * @throws JsonException
     */
    public static function report(string $skeletonDir): array
    {
        if (self::$report !== null) {
            return self::$report['report'];
        }

        $process = new Process(
            [
                PHP_BINARY,
                'vendor/deptrac/deptrac/deptrac',
                'analyse',
                '--config-file=deptrac-fixtures.yaml',
                '--formatter=json',
                '--no-cache',
                '--no-progress',
                '--no-ansi',
            ],
            $skeletonDir,
            null,
            null,
            300.0,
        );
        $process->run();

        $decoded = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($decoded) || ! isset($decoded['Report']) || ! is_array($decoded['Report'])) {
            throw new RuntimeException(
                "Deptrac produced no usable fixture report.\nSTDOUT: {$process->getOutput()}\nSTDERR: {$process->getErrorOutput()}"
            );
        }

        self::$report = ['report' => $decoded];

        return $decoded;
    }

    /**
     * Every reported violation as "<depending class>|<from layer>|<to layer>".
     *
     * @return list<string>
     *
     * @throws JsonException
     */
    public static function violations(string $skeletonDir): array
    {
        $report = self::report($skeletonDir);
        $violations = [];

        /** @var array<string, array{messages?: list<array{message?: string, type?: string}>}> $files */
        $files = is_array($report['files'] ?? null) ? $report['files'] : [];

        foreach ($files as $messages) {
            foreach ($messages['messages'] ?? [] as $message) {
                if (($message['type'] ?? '') !== 'error') {
                    continue;
                }

                $text = (string) ($message['message'] ?? '');

                if (preg_match('~^(\S+) must not depend on \S+ \((\S+) on (\S+)\)$~', $text, $match) !== 1) {
                    throw new RuntimeException("Cannot read Deptrac violation message [{$text}].");
                }

                $violations[] = $match[1].'|'.$match[2].'|'.$match[3];
            }
        }

        return array_values(array_unique($violations));
    }

    /**
     * The expected violations, read from the markers in the fixtures.
     *
     * @return array<string, string>
     */
    public static function expectedViolations(string $fixtureDir): array
    {
        $expected = [];

        foreach (PhpstanFixtureRun::phpFiles($fixtureDir) as $file) {
            $lines = file($file, FILE_IGNORE_NEW_LINES);

            if ($lines === false) {
                throw new RuntimeException("Cannot read fixture [{$file}].");
            }

            $namespace = '';
            $class = '';

            foreach ($lines as $line) {
                if (preg_match('~^namespace\s+([^;{\s]+)~', $line, $match) === 1) {
                    $namespace = $match[1];

                    continue;
                }

                if (preg_match('~^\s*(?:final\s+|abstract\s+)?(?:class|interface|trait|enum)\s+(\w+)~', $line, $match) === 1) {
                    $class = $match[1];

                    continue;
                }

                if (preg_match('~//\s*EXPECT-VIOLATION:\s*(\w+)\s+on\s+(\w+)~', $line, $match) !== 1) {
                    continue;
                }

                if ($namespace === '' || $class === '') {
                    throw new RuntimeException("Marker outside a class in fixture [{$file}].");
                }

                $depender = $namespace.'\\'.$class;
                $expected[$depender.' is reported as '.$match[1].' on '.$match[2]] = $depender.'|'.$match[1].'|'.$match[2];
            }
        }

        if ($expected === []) {
            throw new RuntimeException("No EXPECT-VIOLATION markers found under [{$fixtureDir}].");
        }

        return $expected;
    }

    /**
     * The layers and the ruleset of one Deptrac config file.
     *
     * @return array{layers: mixed, ruleset: mixed}
     */
    public static function layerDefinition(string $configFile): array
    {
        /** @var array{deptrac?: array{layers?: mixed, ruleset?: mixed}} $parsed */
        $parsed = Yaml::parseFile($configFile);

        return [
            'layers' => $parsed['deptrac']['layers'] ?? null,
            'ruleset' => $parsed['deptrac']['ruleset'] ?? null,
        ];
    }
}
