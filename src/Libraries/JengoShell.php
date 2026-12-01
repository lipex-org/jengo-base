<?php

declare(strict_types=1);

namespace Jengo\Base\Libraries;

use CodeIgniter\CLI\CLI;
use CodeIgniter\Events\Events;
use Psy\Shell;

class JengoShell extends Shell
{
    private array $fileMtimes = [];
    private array $watchPaths = [];
    private string $stateFile = '';
    private bool $isReload = false;
    private bool $sqlLogging = false;
    private ?\Closure $sqlListener = null;

    public function setWatchConfig(array $watchPaths, string $stateFile, bool $isReload = false): void
    {
        $this->watchPaths = array_filter($watchPaths, 'is_dir');
        $this->stateFile = $stateFile;
        $this->isReload = $isReload;
        $this->fileMtimes = $this->scanMtimes();
    }

    protected function getHeader(): string
    {
        return '';
    }

    protected function writeVersionInfo()
    {
        // Suppress version info check
    }

    protected function writeManualUpdateInfo()
    {
        // Suppress manual update notice
    }

    public function addCode(string $code, bool $silent = false)
    {
        $trimmed = rtrim(trim($code), ';');

        if ($this->handleBuiltinCommand($trimmed)) {
            return null;
        }

        if ($this->hasFilesChanged()) {
            $this->triggerReload('File changes detected.');
        }

        return parent::addCode($code, $silent);
    }

    private function handleBuiltinCommand(string $input): bool
    {
        if ($input === '') {
            return false;
        }

        $parts = preg_split('/\s+/', $input, 2);
        $cmd = strtolower($parts[0]);
        $arg = trim($parts[1] ?? '');

        return match ($cmd) {
            'reload'   => $this->cmdReload(),
            'fresh'    => $this->cmdFresh(),
            'preload'  => $this->cmdPreload($arg),
            'modules'  => $this->cmdModules(),
            'tables'   => $this->cmdTables(),
            'schema'   => $this->cmdSchema($arg),
            'sql'      => $this->cmdSql($arg),
            'routes'   => $this->cmdRoutes($arg),
            'config'   => $this->cmdConfig($arg),
            'env'      => $this->cmdEnv(),
            'vars'     => $this->cmdVars(),
            'clear'    => $this->cmdClear(),
            'commands' => $this->cmdCommands(),
            default    => false,
        };
    }

    private function cmdReload(): bool
    {
        $this->triggerReload('Manual reload requested.');
        return true;
    }

    private function cmdFresh(): bool
    {
        $this->triggerReload('Fresh session requested.', saveState: false);
        return true;
    }

    private function cmdPreload(string $filter): bool
    {
        $groups = [
            'models'      => 'Models',
            'entities'    => 'Entities',
            'services'    => 'Services',
            'controllers' => 'Controllers',
            'libraries'   => 'Libraries',
        ];

        $lowerFilter = strtolower($filter);
        $isGroupFilter = $filter !== '' && isset($groups[$lowerFilter]);
        $isModulesOnly = $lowerFilter === 'modules';
        $targetGroups = $isGroupFilter ? [$groups[$lowerFilter]] : array_values($groups);

        $roots = [];

        if (defined('APPPATH') && !$isModulesOnly && ($filter === '' || $isGroupFilter)) {
            $roots['App'] = rtrim(APPPATH, '/\\');
        }

        $modules = ModuleDiscovery::discover();
        foreach ($modules as $namespace => $path) {
            $ns = rtrim($namespace, '\\');
            if ($filter === '' || $isGroupFilter || $isModulesOnly || stripos($ns, $filter) !== false) {
                $roots[$ns] = rtrim($path, '/\\');
            }
        }

        $imported = 0;

        foreach ($roots as $baseNs => $basePath) {
            foreach ($targetGroups as $subDir) {
                $dir = $basePath . DIRECTORY_SEPARATOR . $subDir;
                if (!is_dir($dir)) {
                    continue;
                }

                $iterator = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
                );

                foreach ($iterator as $file) {
                    if (!$file->isFile() || $file->getExtension() !== 'php') {
                        continue;
                    }

                    $relative = substr($file->getPathname(), strlen($dir) + 1, -4);
                    $fqcn = $baseNs . '\\' . $subDir . '\\' . str_replace('/', '\\', $relative);

                    if (class_exists($fqcn)) {
                        parent::addCode("use {$fqcn};", true);
                        $imported++;
                    }
                }
            }
        }

        CLI::write("  ✓ Preloaded {$imported} class(es).", 'green');
        return true;
    }

    private function cmdModules(): bool
    {
        $modules = ModuleDiscovery::discover();

        if (empty($modules)) {
            CLI::write('  No modules discovered.', 'dark_gray');
            return true;
        }

        $rows = [];
        foreach ($modules as $namespace => $path) {
            $rows[] = [$namespace, $path];
        }

        CLI::table($rows, ['Namespace', 'Path']);
        return true;
    }

    private function cmdTables(): bool
    {
        $db = \Config\Database::connect();
        $tables = $db->listTables();

        if (empty($tables)) {
            CLI::write('  No tables found.', 'dark_gray');
            return true;
        }

        CLI::newLine();
        foreach ($tables as $table) {
            CLI::write("  • {$table}", 'cyan');
        }
        CLI::newLine();

        return true;
    }

    private function cmdSchema(string $table): bool
    {
        if ($table === '') {
            CLI::write('  Usage: schema <table_name>', 'yellow');
            return true;
        }

        $db = \Config\Database::connect();

        if (!$db->tableExists($table)) {
            CLI::write("  ✗ Table '{$table}' does not exist.", 'red');
            return true;
        }

        $fields = $db->getFieldData($table);
        $rows = [];

        foreach ($fields as $field) {
            $rows[] = [
                $field->name,
                $field->type . ($field->max_length ? "({$field->max_length})" : ''),
                $field->nullable ? 'YES' : 'NO',
                $field->primary_key ? 'PRI' : '',
                $field->default ?? 'NULL',
            ];
        }

        CLI::table($rows, ['Column', 'Type', 'Nullable', 'Key', 'Default']);
        return true;
    }

    private function cmdSql(string $arg): bool
    {
        $mode = strtolower($arg);

        if ($mode === 'on') {
            if (!$this->sqlLogging) {
                $this->sqlListener = static function ($query): void {
                    CLI::write('  [SQL] ' . $query->getQuery(), 'dark_gray');
                };
                Events::on('DBQuery', $this->sqlListener);
                $this->sqlLogging = true;
            }
            CLI::write('  ✓ SQL query logging enabled.', 'green');
            return true;
        }

        if ($mode === 'off') {
            if ($this->sqlLogging && $this->sqlListener !== null) {
                Events::removeListener('DBQuery', $this->sqlListener);
                $this->sqlListener = null;
                $this->sqlLogging = false;
            }
            CLI::write('  ✓ SQL query logging disabled.', 'yellow');
            return true;
        }

        $status = $this->sqlLogging ? 'on' : 'off';
        CLI::write("  SQL logging is currently {$status}. Usage: sql on | sql off", 'cyan');
        return true;
    }

    private function cmdRoutes(string $filter): bool
    {
        $routes = service('routes')->getRoutes();
        $rows = [];

        foreach ($routes as $from => $to) {
            $handler = is_string($to) ? $to : (is_array($to) ? implode('::', $to) : 'Closure');

            if ($filter !== '' && stripos($from, $filter) === false && stripos($handler, $filter) === false) {
                continue;
            }

            $rows[] = [$from, $handler];
        }

        if (empty($rows)) {
            CLI::write('  No matching routes found.', 'dark_gray');
            return true;
        }

        CLI::table($rows, ['Route', 'Handler']);
        return true;
    }

    private function cmdConfig(string $name): bool
    {
        if ($name === '') {
            CLI::write('  Usage: config <ConfigName> (e.g., config App)', 'yellow');
            return true;
        }

        $cfg = config($name);
        if ($cfg === null) {
            CLI::write("  ✗ Config '{$name}' not found.", 'red');
            return true;
        }

        dump($cfg);
        return true;
    }

    private function cmdEnv(): bool
    {
        $app = config('App');
        $db = \Config\Database::connect();

        $rows = [
            ['ENVIRONMENT', defined('ENVIRONMENT') ? ENVIRONMENT : 'unknown'],
            ['PHP Version', PHP_VERSION],
            ['CI Version', \CodeIgniter\CodeIgniter::CI_VERSION],
            ['Base URL', $app->baseURL ?? 'n/a'],
            ['DB Driver', $db->DBDriver],
            ['Database', $db->getDatabase()],
        ];

        CLI::table($rows, ['Key', 'Value']);
        return true;
    }

    private function cmdVars(): bool
    {
        $excluded = ['_', '_e', '__out', '__file', '__line', '__dir', '__class', '__method', '__function', '__namespace'];
        $scope = $this->getScopeVariables();
        $rows = [];

        foreach ($scope as $key => $value) {
            if (in_array($key, $excluded, true)) {
                continue;
            }

            $type = is_object($value) ? get_class($value) : gettype($value);
            $rows[] = ['$' . $key, $type];
        }

        CLI::table($rows, ['Variable', 'Type']);
        return true;
    }

    private function cmdClear(): bool
    {
        CLI::clearScreen();
        return true;
    }

    private function cmdCommands(): bool
    {
        $rows = [
            ['preload [target]', 'Auto-import App & Module classes (or filter: models, modules, Blog)'],
            ['modules',          'List all discovered Jengo modules'],
            ['reload',           'Hot-reload modified files while keeping session variables'],
            ['fresh',           'Reset session variables and restart a clean shell'],
            ['tables',          'List all database tables'],
            ['schema <table>',  'Show columns, types, and keys for a table'],
            ['sql on | off',    'Toggle live SQL query logging'],
            ['routes [filter]', 'List registered routes (optionally filtered)'],
            ['config <Name>',   'Dump a CodeIgniter config class'],
            ['env',             'Show environment, PHP/CI versions, and DB info'],
            ['vars',            'List all variables currently in scope'],
            ['clear',           'Clear the terminal screen'],
            ['commands',        'Show this command reference'],
        ];

        CLI::table($rows, ['Command', 'Description']);
        return true;
    }

    private function scanMtimes(): array
    {
        $mtimes = [];

        foreach ($this->watchPaths as $dir) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $mtimes[$file->getPathname()] = $file->getMTime();
                }
            }
        }

        return $mtimes;
    }

    private function hasFilesChanged(): bool
    {
        if (empty($this->watchPaths)) {
            return false;
        }

        $current = $this->scanMtimes();

        return $current !== $this->fileMtimes;
    }

    private function triggerReload(string $reason, bool $saveState = true): void
    {
        if (!function_exists('pcntl_exec')) {
            CLI::write("  ⚠ {$reason} (pcntl_exec unavailable; please restart tinker manually)", 'yellow');
            return;
        }

        if ($saveState) {
            $this->saveState();
            putenv("JENGO_TINKER_STATE={$this->stateFile}");
        } else {
            @unlink($this->stateFile);
            putenv('JENGO_TINKER_STATE');
        }

        CLI::newLine();
        CLI::write("  ↻ {$reason} Reloading tinker...", 'cyan');

        $argv = $_SERVER['argv'];
        if (defined('ROOTPATH') && is_file(ROOTPATH . 'spark')) {
            $argv[0] = ROOTPATH . 'spark';
        } elseif (!is_file($argv[0]) && ($resolved = realpath($argv[0]))) {
            $argv[0] = $resolved;
        }

        pcntl_exec(PHP_BINARY, $argv);
    }

    private function saveState(): void
    {
        $excluded = ['app', 'db', '_', '_e', '__out', '__file', '__line', '__dir', '__class', '__method', '__function', '__namespace'];
        $scope = $this->getScopeVariables();
        $serializable = [];
        $dropped = [];

        foreach ($scope as $key => $value) {
            if (in_array($key, $excluded, true)) {
                continue;
            }

            if ($value instanceof \Closure || is_resource($value)) {
                $dropped[] = '$' . $key;
                continue;
            }

            try {
                $serialized = serialize($value);
                $serializable[$key] = $serialized;
            } catch (\Throwable) {
                $dropped[] = '$' . $key;
            }
        }

        $payload = json_encode([
            'variables' => $serializable,
            'dropped' => $dropped,
        ]);

        file_put_contents($this->stateFile, $payload);
    }
}
