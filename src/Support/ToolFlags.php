<?php

declare(strict_types=1);

namespace Jengo\Base\Support;

use InvalidArgumentException;

/**
 * Passes extra package manager flags through Jengo commands.
 *
 * Accepted token forms:
 *   --pkg:<manager>:<flag>[=<value>]          every command that uses the manager
 *   --@<step>:pkg:<manager>:<flag>[=<value>]  only one installer step
 *
 * Direct flags win over the environment variables:
 *   JENGO_COMPOSER_FLAGS for composer
 *   JENGO_PM_FLAGS       for npm, pnpm, yarn and bun
 */
class ToolFlags
{
    public const MANAGERS = ['composer', 'npm', 'pnpm', 'yarn', 'bun'];

    public const ENV_COMPOSER = 'JENGO_COMPOSER_FLAGS';
    public const ENV_PM = 'JENGO_PM_FLAGS';

    /**
     * Parse one --pkg:* or --@step:pkg:* token.
     * Returns null when the token is not a tool flag token.
     *
     * @return array{step: ?string, manager: string, flag: string, value: ?string}|null
     */
    public static function parseToken(string $token): ?array
    {
        if (str_starts_with($token, '--pkg:')) {
            $step = null;
            $parts = explode(':', substr($token, 6), 2);

            if (count($parts) !== 2) {
                throw new InvalidArgumentException("Invalid tool flag [{$token}]. Use --pkg:<manager>:<flag>[=<value>].");
            }

            [$manager, $flagPart] = $parts;
        } elseif (str_starts_with($token, '--@')) {
            $parts = explode(':', substr($token, 3), 4);

            if (count($parts) !== 4 || $parts[1] !== 'pkg') {
                throw new InvalidArgumentException("Invalid step flag [{$token}]. Use --@<step>:pkg:<manager>:<flag>[=<value>].");
            }

            [$step, , $manager, $flagPart] = $parts;

            if ($step === '' || !preg_match('/^[a-z0-9][a-z0-9-]*$/', $step)) {
                throw new InvalidArgumentException("Invalid step ID in [{$token}].");
            }
        } else {
            return null;
        }

        if (!in_array($manager, self::MANAGERS, true)) {
            throw new InvalidArgumentException(
                "Unknown package manager [{$manager}] in [{$token}]. Use one of: " . implode(', ', self::MANAGERS) . '.'
            );
        }

        [$flag, $value] = self::parseFlagPart($flagPart, $token);

        return [
            'step'    => $step,
            'manager' => $manager,
            'flag'    => $flag,
            'value'   => $value,
        ];
    }

    /**
     * Parse all tool flag tokens from an argv array.
     * Tokens that are not tool flags are ignored.
     *
     * @param array<int, string> $argv
     *
     * @return array<int, array{step: ?string, manager: string, flag: string, value: ?string}>
     */
    public static function fromArgv(array $argv): array
    {
        $flags = [];

        foreach ($argv as $token) {
            if (!is_string($token)) {
                continue;
            }

            $parsed = self::parseToken($token);

            if ($parsed !== null) {
                $flags[] = $parsed;
            }
        }

        return $flags;
    }

    /**
     * Return argv with all tool flag tokens removed.
     *
     * @param array<int, string> $argv
     *
     * @return array<int, string>
     */
    public static function stripFromArgv(array $argv): array
    {
        $kept = [];

        foreach ($argv as $index => $token) {
            if ($index === 0 || !is_string($token)) {
                $kept[] = $token;
                continue;
            }

            if (self::parseToken($token) === null) {
                $kept[] = $token;
            }
        }

        return $kept;
    }

    /**
     * Resolve the argument list for one manager and one optional step.
     *
     * Order of precedence: step flag, general flag, then environment variable.
     *
     * @param array<int, string>|null $argv
     * @param array<string, mixed>|null $env
     *
     * @return array<int, string>
     */
    public static function resolve(string $manager, ?string $step = null, ?array $argv = null, ?array $env = null): array
    {
        $entries    = self::fromArgv($argv ?? ($_SERVER['argv'] ?? []));
        $general    = [];
        $stepFlags  = [];

        foreach ($entries as $entry) {
            if ($entry['manager'] !== $manager) {
                continue;
            }

            if ($entry['step'] === null) {
                $general[] = $entry;
            } elseif ($step !== null && $entry['step'] === $step) {
                $stepFlags[] = $entry;
            }
        }

        // A flag given for the step replaces the general flag with the same name.
        $overrideNames = array_unique(array_column($stepFlags, 'flag'));
        $general       = array_values(array_filter(
            $general,
            static fn (array $entry): bool => !in_array($entry['flag'], $overrideNames, true)
        ));

        $resolved = array_merge($general, $stepFlags);

        if ($resolved !== []) {
            return self::argumentsFromEntries($resolved);
        }

        $envName = $manager === 'composer' ? self::ENV_COMPOSER : self::ENV_PM;
        $raw     = $env !== null
            ? ($env[$envName] ?? '')
            : (getenv($envName) === false ? '' : (string) getenv($envName));

        return self::parseEnvironmentValue((string) $raw, $envName);
    }

    /**
     * Return the active flags for every manager.
     *
     * @param array<int, string>|null $argv
     * @param array<string, mixed>|null $env
     *
     * @return array<string, array<int, string>>
     */
    public static function active(?array $argv = null, ?array $env = null): array
    {
        $active = [];

        foreach (self::MANAGERS as $manager) {
            $arguments = self::resolve($manager, null, $argv, $env);

            if ($arguments !== []) {
                $active[$manager] = $arguments;
            }
        }

        return $active;
    }

    /**
     * Detect the package manager from the first word of a shell command.
     */
    public static function managerFromCommand(string $command): ?string
    {
        $first = strtok(trim($command), ' ');

        return $first !== false && in_array($first, self::MANAGERS, true) ? $first : null;
    }

    /**
     * Append resolved flags to a raw shell command when it starts with a manager.
     */
    public static function applyToCommand(string $command): string
    {
        $manager = self::managerFromCommand($command);

        if ($manager === null) {
            return $command;
        }

        return self::appendToCommand($command, self::resolve($manager));
    }

    /**
     * Append escaped flags to a command string.
     *
     * @param array<int, string> $arguments
     */
    public static function appendToCommand(string $command, array $arguments): string
    {
        if ($arguments === []) {
            return $command;
        }

        $suffix = self::toCommandLine($arguments);

        if (str_ends_with(rtrim($command), $suffix)) {
            return $command;
        }

        return rtrim($command) . ' ' . $suffix;
    }

    /**
     * Join arguments into a safe shell string.
     *
     * @param array<int, string> $arguments
     */
    public static function toCommandLine(array $arguments): string
    {
        return implode(' ', array_map(static fn (string $arg): string => escapeshellarg($arg), $arguments));
    }

    /**
     * Join arguments into an environment variable value.
     *
     * @param array<int, string> $arguments
     */
    public static function toEnvironmentValue(array $arguments): string
    {
        return implode(' ', array_map(static function (string $arg): string {
            return preg_match('/\s|["\']/', $arg) ? '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $arg) . '"' : $arg;
        }, $arguments));
    }

    /**
     * Convert an argument string (for example --flag=value) into a --pkg token.
     */
    public static function toToken(string $manager, string $argument): string
    {
        return '--pkg:' . $manager . ':' . ltrim($argument, '-');
    }

    /**
     * Parse an environment variable value into arguments.
     *
     * @return array<int, string>
     */
    public static function parseEnvironmentValue(string $value, string $source = 'environment'): array
    {
        $value = trim($value);

        if ($value === '') {
            return [];
        }

        $tokens = str_getcsv($value, ' ', '"', '');
        $entries = [];

        for ($i = 0, $count = count($tokens); $i < $count; $i++) {
            $token = trim((string) $tokens[$i]);

            if ($token === '') {
                continue;
            }

            if (!str_starts_with($token, '-')) {
                throw new InvalidArgumentException("Invalid flag [{$token}] in {$source}. Flags must start with '-'.");
            }

            $flagPart = null;

            if (str_contains($token, '=')) {
                $flagPart = ltrim($token, '-');
            } elseif (isset($tokens[$i + 1]) && !str_starts_with((string) $tokens[$i + 1], '-')) {
                $flagPart = ltrim($token, '-') . '=' . $tokens[++$i];
            } else {
                $flagPart = ltrim($token, '-');
            }

            [$flag, $parsedValue] = self::parseFlagPart($flagPart, $token);
            $entries[] = ['step' => null, 'manager' => '', 'flag' => $flag, 'value' => $parsedValue];
        }

        return self::argumentsFromEntries($entries);
    }

    /**
     * @return array{0: string, 1: ?string}
     */
    private static function parseFlagPart(string $flagPart, string $token): array
    {
        $value    = null;
        $flagName = $flagPart;

        if (str_contains($flagPart, '=')) {
            [$flagName, $value] = explode('=', $flagPart, 2);

            if ($value === '') {
                throw new InvalidArgumentException("Empty value for flag in [{$token}]. Remove the '=' or give a value.");
            }
        }

        $flagName = ltrim(trim($flagName), '-');

        if ($flagName === '') {
            throw new InvalidArgumentException("Missing flag name in [{$token}].");
        }

        if (strlen($flagName) === 1 && ctype_alpha($flagName)) {
            return ['-' . $flagName, $value];
        }

        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]*$/', $flagName)) {
            throw new InvalidArgumentException("Invalid flag name [{$flagName}] in [{$token}].");
        }

        return ['--' . $flagName, $value];
    }

    /**
     * @param array<int, array{step: ?string, manager: string, flag: string, value: ?string}> $entries
     *
     * @return array<int, string>
     */
    private static function argumentsFromEntries(array $entries): array
    {
        $arguments = [];

        foreach ($entries as $entry) {
            $arguments[] = $entry['value'] === null ? $entry['flag'] : $entry['flag'] . '=' . $entry['value'];
        }

        return $arguments;
    }
}
