<?php

declare(strict_types=1);

namespace Jengo\Base\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Jengo\Base\Libraries\JengoShell;
use Psy\Configuration;
use Psy\VersionUpdater\Checker;

class TinkerCommand extends BaseCommand
{
    protected $group = 'Jengo';
    protected $name = 'jengo:tinker';
    protected $description = 'Interactive PHP REPL preloaded with Jengo CodeIgniter context.';
    protected $usage = 'jengo:tinker';

    public function run(array $params)
    {
        $stateFile = getenv('JENGO_TINKER_STATE') ?: sys_get_temp_dir() . '/jengo_tinker_' . getmypid() . '.state';
        $isReload = getenv('JENGO_TINKER_STATE') !== false && is_file($stateFile);

        if ($isReload) {
            putenv('JENGO_TINKER_STATE');
        } else {
            CLI::newLine();
            CLI::write("  " . str_repeat('━', 60), 'dark_gray');
            CLI::write("    " . CLI::color('JENGO TINKER SHELL', 'light_cyan'));
            CLI::write("    " . CLI::color('Interactive REPL - Type "reload" to refresh, "exit" to leave.', 'dark_gray'));
            CLI::write("  " . str_repeat('━', 60), 'dark_gray');
            CLI::newLine();
        }

        // 1. Configure PsySH shell
        $config = new Configuration();
        $config->setUpdateCheck(Checker::NEVER);
        $config->setStartupMessage('');

        $shell = new JengoShell($config);

        $watchPaths = array_filter([
            defined('APPPATH') ? APPPATH : null,
            defined('ROOTPATH') ? ROOTPATH . 'src' : null,
            defined('ROOTPATH') ? ROOTPATH . 'modules' : null,
        ]);
        $shell->setWatchConfig($watchPaths, $stateFile, $isReload);

        // 2. Preload Jengo helpers & variables into the REPL scope
        $scope = [
            'app' => service('request'),
            'db' => \Config\Database::connect(),
        ];

        if ($isReload) {
            $restored = $this->restoreState($stateFile);
            $scope = array_merge($scope, $restored['variables']);

            $count = count($restored['variables']);
            CLI::write("  ✓ Reloaded ({$count} variable(s) restored).", 'green');

            if (!empty($restored['dropped'])) {
                CLI::write('  ⚠ Dropped non-serializable: ' . implode(', ', $restored['dropped']), 'yellow');
            }

            CLI::newLine();
        }

        $shell->setScopeVariables($scope);

        // 3. Start REPL execution loop
        $shell->run();
    }

    private function restoreState(string $stateFile): array
    {
        $raw = file_get_contents($stateFile);
        @unlink($stateFile);

        $data = json_decode($raw ?: '', true);
        if (!is_array($data)) {
            return ['variables' => [], 'dropped' => []];
        }

        $variables = [];
        $dropped = $data['dropped'] ?? [];

        foreach ($data['variables'] ?? [] as $key => $serialized) {
            try {
                $variables[$key] = unserialize($serialized);
            } catch (\Throwable) {
                $dropped[] = '$' . $key;
            }
        }

        return [
            'variables' => $variables,
            'dropped' => $dropped,
        ];
    }
}
