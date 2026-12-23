<?php

declare(strict_types=1);

namespace Tests\Unit;

use InvalidArgumentException;
use Jengo\Base\Libraries\PackageManager;
use Jengo\Base\Support\ToolFlags;
use PHPUnit\Framework\TestCase;

final class ToolFlagsTest extends TestCase
{
    public function testParsesBooleanFlag(): void
    {
        $flag = ToolFlags::parseToken('--pkg:composer:ignore-platform-reqs');

        $this->assertSame('composer', $flag['manager']);
        $this->assertNull($flag['step']);
        $this->assertSame('--ignore-platform-reqs', $flag['flag']);
        $this->assertNull($flag['value']);
    }

    public function testParsesFlagWithValue(): void
    {
        $flag = ToolFlags::parseToken('--pkg:composer:ignore-platform-req=php');

        $this->assertSame('--ignore-platform-req', $flag['flag']);
        $this->assertSame('php', $flag['value']);
    }

    public function testParsesStepFlag(): void
    {
        $flag = ToolFlags::parseToken('--@base:pkg:pnpm:shamefully-hoist');

        $this->assertSame('base', $flag['step']);
        $this->assertSame('pnpm', $flag['manager']);
        $this->assertSame('--shamefully-hoist', $flag['flag']);
    }

    public function testParsesShortFlag(): void
    {
        $flag = ToolFlags::parseToken('--pkg:composer:v');

        $this->assertSame('-v', $flag['flag']);
    }

    public function testIgnoresUnrelatedToken(): void
    {
        $this->assertNull(ToolFlags::parseToken('--kit=react'));
    }

    public function testRejectsUnknownManager(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ToolFlags::parseToken('--pkg:pip:no-cache');
    }

    public function testRejectsBadStepToken(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ToolFlags::parseToken('--@base:composer:flag');
    }

    public function testRemovesOnlyToolTokensFromArgv(): void
    {
        $kept = ToolFlags::stripFromArgv([
            'bin/jengo',
            'new',
            'my-app',
            '--kit=react',
            '--pkg:composer:ignore-platform-req=php',
            '--@base:pkg:pnpm:shamefully-hoist',
        ]);

        $this->assertSame(['bin/jengo', 'new', 'my-app', '--kit=react'], $kept);
    }

    public function testResolvesGeneralFlagForManager(): void
    {
        $argv = ['bin', '--pkg:composer:ignore-platform-req=php'];

        $this->assertSame(['--ignore-platform-req=php'], ToolFlags::resolve('composer', null, $argv, []));
        $this->assertSame([], ToolFlags::resolve('pnpm', null, $argv, []));
    }

    public function testKeepsRepeatedValuesForSameFlag(): void
    {
        $argv = [
            'bin',
            '--pkg:composer:ignore-platform-req=php',
            '--pkg:composer:ignore-platform-req=ext-gd',
        ];

        $this->assertSame(
            ['--ignore-platform-req=php', '--ignore-platform-req=ext-gd'],
            ToolFlags::resolve('composer', null, $argv, [])
        );
    }

    public function testStepFlagReplacesGeneralFlag(): void
    {
        $argv = [
            'bin',
            '--pkg:composer:ignore-platform-req=php',
            '--@base:pkg:composer:ignore-platform-req=ext-gd',
        ];

        $this->assertSame(['--ignore-platform-req=php'], ToolFlags::resolve('composer', 'skeleton', $argv, []));
        $this->assertSame(['--ignore-platform-req=ext-gd'], ToolFlags::resolve('composer', 'base', $argv, []));
    }

    public function testEnvFallbackWhenNoDirectFlag(): void
    {
        $env = [
            ToolFlags::ENV_COMPOSER => '--ignore-platform-req=php',
            ToolFlags::ENV_PM     => '--legacy-peer-deps',
        ];

        $this->assertSame(['--ignore-platform-req=php'], ToolFlags::resolve('composer', null, ['bin'], $env));
        $this->assertSame(['--legacy-peer-deps'], ToolFlags::resolve('npm', null, ['bin'], $env));
    }

    public function testDirectFlagWinsOverEnv(): void
    {
        $argv = ['bin', '--pkg:composer:no-scripts'];
        $env  = [ToolFlags::ENV_COMPOSER => '--ignore-platform-req=php'];

        $this->assertSame(['--no-scripts'], ToolFlags::resolve('composer', null, $argv, $env));
    }

    public function testParsesEnvironmentValueWithValueAndSpaces(): void
    {
        $this->assertSame(
            ['--ignore-platform-req=php'],
            ToolFlags::parseEnvironmentValue('--ignore-platform-req php')
        );
    }

    public function testApplyToCommandAppendsOnlyForManager(): void
    {
        $argv = ['bin', '--pkg:pnpm:shamefully-hoist'];

        $previous = $_SERVER['argv'] ?? null;
        $_SERVER['argv'] = $argv;

        try {
            $this->assertSame(
                "pnpm add vite '--shamefully-hoist'",
                ToolFlags::applyToCommand('pnpm add vite')
            );
            $this->assertSame('php spark migrate', ToolFlags::applyToCommand('php spark migrate'));
        } finally {
            if ($previous === null) {
                unset($_SERVER['argv']);
            } else {
                $_SERVER['argv'] = $previous;
            }
        }
    }

    public function testPackageManagerKeepsExplicitFlags(): void
    {
        $pm = PackageManager::init('npm')->withFlags(['--legacy-peer-deps']);

        $this->assertSame(['--legacy-peer-deps'], $pm->getFlags());
    }

    public function testApplyToCommandUsesEnvironmentFallback(): void
    {
        $previousArgv = $_SERVER['argv'] ?? null;
        $previousEnv  = getenv('JENGO_PM_FLAGS');

        $_SERVER['argv'] = ['bin'];
        putenv('JENGO_PM_FLAGS=--legacy-peer-deps');

        try {
            $this->assertSame(
                "npm install '--legacy-peer-deps'",
                ToolFlags::applyToCommand('npm install')
            );
        } finally {
            if ($previousArgv === null) {
                unset($_SERVER['argv']);
            } else {
                $_SERVER['argv'] = $previousArgv;
            }

            if ($previousEnv === false) {
                putenv('JENGO_PM_FLAGS');
            } else {
                putenv('JENGO_PM_FLAGS=' . $previousEnv);
            }
        }
    }
}
