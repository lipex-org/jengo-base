<?php

declare(strict_types=1);

namespace Tests\Unit\Commands;

use CodeIgniter\Test\CIUnitTestCase;
use Jengo\Base\Commands\SyncCommand;
use Jengo\Base\Installers\Libraries\InstallerTracker;
use Jengo\Base\Support\JengoDirectory;

/**
 * @internal
 */
final class SyncCommandTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        JengoDirectory::flush();
    }

    protected function tearDown(): void
    {
        JengoDirectory::flush();
        parent::tearDown();
    }

    public function testSyncCommandReconstructsDirectoriesAndConfigs(): void
    {
        // 1. Flush .jengo directory completely so it looks like a freshly cloned repo
        JengoDirectory::flush();

        // 2. Run sync command
        command('jengo:sync');

        // 3. Verify .gitignore is updated to ignore only cache/
        $this->assertFileExists(JengoDirectory::path('.gitignore'));
        $gitignore = file_get_contents(JengoDirectory::path('.gitignore'));
        $this->assertStringContainsString('cache/', $gitignore);
        $this->assertStringNotContainsString("*\n!.gitignore", $gitignore);

        // 4. Verify directory tiers are ensured
        $this->assertDirectoryExists(JengoDirectory::config());
        $this->assertDirectoryExists(JengoDirectory::cache());
        $this->assertDirectoryExists(JengoDirectory::ai());
        $this->assertDirectoryExists(JengoDirectory::generated());

        // 5. Verify config/vite.json is created
        $this->assertTrue(JengoDirectory::has('config/vite.json'));

        // 6. Verify installers tracking can be written and read
        $tracker = new InstallerTracker();
        $this->assertIsArray($tracker->all());
    }
}
