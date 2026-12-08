<?php

declare(strict_types=1);

namespace Jengo\Base\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Jengo\Base\Libraries\JengoShell;
use Jengo\Base\Support\JengoDirectory;
use Psy\Configuration;
use Psy\VersionUpdater\Checker;

class TinkerCommand extends BaseCommand
{
    protected $group = 'Jengo';
    protected $name = 'jengo:tinker';
    protected $description = 'Interactive PHP REPL preloaded with Jengo CodeIgniter context.';
    protected $usage = 'jengo:tinker [--watch=dir1,dir2] [--preload] [--resume[=session]]';
    protected $options = [
        '--watch'   => 'Comma-separated list of additional directories to watch for changes.',
        '--preload' => 'Automatically preload App and Module classes on startup.',
        '--resume'  => 'Resume a cached session on startup (default: last). Append =name to resume a named session.',
    ];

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
            CLI::write("    " . CLI::color('Interactive REPL - Type "commands" for helpers, "exit" to leave.', 'dark_gray'));
            CLI::write("  " . str_repeat('━', 60), 'dark_gray');
            CLI::newLine();
        }

        // 1. Configure PsySH shell
        JengoDirectory::ensureExists();
        $config = new Configuration();
        $config->setUpdateCheck(Checker::NEVER);
        $config->setStartupMessage('');
        $config->setHistoryFile(JengoDirectory::cache('tinker_history'));

        $shell = new JengoShell($config);

        $watchPaths = $this->resolveWatchPaths($params);
        $shell->setWatchConfig($watchPaths, $stateFile, $isReload);

        // 2. Preload Jengo helpers & variables into the REPL scope
        $scope = [
            'app' => service('request'),
            'db' => \Config\Database::connect(),
        ];

        $pendingCode = '';

        if ($isReload) {
            $restored = $this->restoreState($stateFile);
            $scope = array_merge($scope, $restored['variables']);
            $pendingCode = $restored['pendingCode'];

            $count = count($restored['variables']);
            CLI::write("  " . CLI::color(' INFO ', 'white', 'blue') . " Reloaded ({$count} variable(s) restored).");

            if (!empty($restored['dropped'])) {
                CLI::write("  " . CLI::color(' WARN ', 'black', 'yellow') . ' Dropped non-serializable: ' . implode(', ', $restored['dropped']));
            }

            CLI::newLine();
        }

        $shell->setScopeVariables($scope);

        $resumeName = $this->resolveResumeName($params);
        if ($resumeName !== null && ! $isReload) {
            $shell->restoreSession($resumeName);
        }

        if ($this->shouldAutoPreload($params)) {
            $shell->preloadClasses();
        }

        if ($pendingCode !== '') {
            $shell->addInput($pendingCode);
        }

        if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGINT, static function (): void {
                CLI::newLine();
                CLI::write('  ' . CLI::color(' WARN ', 'black', 'yellow') . ' Ctrl+C is disabled. Type "exit" to leave and save your session.');
            });
        }

        // 3. Start REPL execution loop
        $shell->run();

        // 4. Cache session variables on exit for `resume`
        try {
            $saved = $shell->saveSession('last');
            CLI::newLine();
            CLI::write('  ' . CLI::color(' INFO ', 'white', 'blue') . " Session saved ({$saved} variable(s)). Goodbye!");
            CLI::newLine();
        } catch (\Throwable $e) {
            CLI::write('  ' . CLI::color(' WARN ', 'black', 'yellow') . ' Could not cache the session: ' . $e->getMessage());
        }
    }

    private function resolveResumeName(array $params): ?string
    {
        $resume = $params['resume'] ?? CLI::getOption('resume');

        if ($resume === null) {
            foreach (array_merge($params, CLI::getOptions()) as $key => $value) {
                if (str_starts_with((string) $key, 'resume=')) {
                    $resume = substr((string) $key, strlen('resume='));
                    break;
                }
            }
        }

        if ($resume === null || $resume === false) {
            return null;
        }

        return is_string($resume) && $resume !== '' ? $resume : 'last';
    }

    private function shouldAutoPreload(array $params): bool
    {
        if (isset($params['preload']) || CLI::getOption('preload') !== null) {
            return true;
        }

        if (JengoDirectory::has('config/tinker.php')) {
            $config = JengoDirectory::readPhpArray('config/tinker.php');
            return (bool) ($config['preload'] ?? false);
        }

        return false;
    }

    private function resolveWatchPaths(array $params): array
    {
        $paths = array_filter([
            defined('APPPATH') ? APPPATH : null,
            defined('ROOTPATH') ? ROOTPATH . 'src' : null,
            defined('ROOTPATH') ? ROOTPATH . 'modules' : null,
        ]);

        if (JengoDirectory::has('config/tinker.php')) {
            $config = JengoDirectory::readPhpArray('config/tinker.php');
            foreach ($config['watch'] ?? [] as $dir) {
                if (is_string($dir) && $dir !== '') {
                    $paths[] = $this->normalizeWatchPath($dir);
                }
            }
        }

        $cliWatch = $params['watch'] ?? CLI::getOption('watch');
        if (is_string($cliWatch) && $cliWatch !== '') {
            foreach (explode(',', $cliWatch) as $dir) {
                $dir = trim($dir);
                if ($dir !== '') {
                    $paths[] = $this->normalizeWatchPath($dir);
                }
            }
        }

        return array_values(array_unique($paths));
    }

    private function normalizeWatchPath(string $path): string
    {
        if (str_starts_with($path, '/') || !defined('ROOTPATH')) {
            return $path;
        }

        return rtrim(ROOTPATH, '/\\') . DIRECTORY_SEPARATOR . ltrim($path, '/\\');
    }

    private function restoreState(string $stateFile): array
    {
        $raw = file_get_contents($stateFile);
        @unlink($stateFile);

        $data = json_decode($raw ?: '', true);
        if (!is_array($data)) {
            return ['variables' => [], 'dropped' => [], 'pendingCode' => ''];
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
            'variables'   => $variables,
            'dropped'     => $dropped,
            'pendingCode' => (string) ($data['pendingCode'] ?? ''),
        ];
    }
}
