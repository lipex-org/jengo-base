<?php

declare(strict_types=1);

namespace Jengo\Base\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Jengo\Base\Installers\Libraries\InstallerTracker;
use Jengo\Base\Installers\Repositories\InstallerRepository;
use Jengo\Base\Support\JengoDirectory;
use Jengo\Base\Vite\Repositories\ViteRepository;

class SyncCommand extends BaseCommand
{
    protected $group = 'Jengo';
    protected $name = 'jengo:sync';
    protected $description = 'Repair, sync, and reconstruct .jengo directory configuration and installed packages state.';
    protected $usage = 'jengo:sync [options]';

    protected $options = [
        '--force' => 'Force regeneration of entrypoints and rewrite tracking files',
    ];

    public function run(array $params)
    {
        CLI::write('Synchronizing and repairing .jengo directory structure...', 'cyan');
        CLI::newLine();

        // 1. Ensure new directory tiers and updated .gitignore exist
        JengoDirectory::ensureExists('config');
        JengoDirectory::ensureExists('cache');
        JengoDirectory::ensureExists('ai');
        JengoDirectory::ensureExists('generated');

        CLI::write('  ' . CLI::color('✓', 'green') . ' Ensured directory tiers (config/, cache/, ai/, generated/) and updated .gitignore');

        // 2. Discover and track installed packages
        $tracker = new InstallerTracker();
        $syncedCount = $this->syncInstalledPackages($tracker);

        CLI::write('  ' . CLI::color('✓', 'green') . " Synchronized {$syncedCount} package installer(s) in .jengo/config/installers.php");

        // 3. Scan and sync Vite configuration/entrypoints
        $viteRepo = new ViteRepository();
        $isForce = CLI::getOption('force') !== null;
        $viteConfig = $viteRepo->scan($isForce);
        $entrypointCount = count($viteConfig['entrypoints'] ?? []);

        CLI::write('  ' . CLI::color('✓', 'green') . " Synchronized {$entrypointCount} Vite entrypoint(s) in .jengo/config/vite.json");

        CLI::newLine();
        CLI::write('Jengo synchronization complete! Project is ready across environments.', 'green');
    }

    /**
     * Scan composer.json, vendor directory, and available installers to rebuild tracking.
     */
    protected function syncInstalledPackages(InstallerTracker $tracker): int
    {
        $root = defined('ROOTPATH') ? ROOTPATH : (getcwd() . DIRECTORY_SEPARATOR);
        $composerJsonPath = rtrim($root, '/\\') . DIRECTORY_SEPARATOR . 'composer.json';

        $installedPackages = [];

        if (file_exists($composerJsonPath)) {
            $composerData = json_decode((string) file_get_contents($composerJsonPath), true);
            $requires = array_merge(
                $composerData['require'] ?? [],
                $composerData['require-dev'] ?? []
            );
            $installedPackages = array_keys($requires);
        }

        $allInstallers = InstallerRepository::all();
        $count = 0;

        foreach ($allInstallers as $installer) {
            $name = $installer::name();

            // If already marked, ensure it's recorded
            if ($tracker->isInstalled($name)) {
                $count++;
                continue;
            }

            // Check if installer's package is installed in composer.json or vendor
            $packageName = 'jengo/' . $name;
            $isFound = in_array($packageName, $installedPackages, true)
                || in_array($name, $installedPackages, true);

            // Also check vendor directory
            if (! $isFound) {
                $vendorDir = rtrim($root, '/\\') . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'jengo' . DIRECTORY_SEPARATOR . $name;
                if (is_dir($vendorDir)) {
                    $isFound = true;
                }
            }

            if ($isFound) {
                $tracker->markInstalled($name);
                $count++;
                CLI::write("    → Detected & tracked installed package: [{$name}]", 'light_gray');
            }
        }

        return $count;
    }
}
