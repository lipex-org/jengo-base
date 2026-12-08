<?php

declare(strict_types=1);

namespace Jengo\Base\Libraries;

use CodeIgniter\CLI\CLI;
use CodeIgniter\Events\Events;
use Jengo\Base\Support\JengoDirectory;
use Psy\Exception\BreakException;
use Psy\Shell;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class JengoShell extends Shell
{
    private array $fileMtimes = [];
    private array $watchPaths = [];
    private string $stateFile = '';
    private bool $isReload = false;
    private bool $sqlLogging = false;
    private ?\Closure $sqlListener = null;
    private array $preloadedShortNames = [];
    private bool $interruptRequested = false;
    private mixed $originalInterruptHandler = null;
    private bool $originalInterruptHandlerSaved = false;

    private function info(string $message): void
    {
        CLI::write('  ' . CLI::color(' INFO ', 'white', 'blue') . ' ' . $message);
    }

    private function success(string $message): void
    {
        CLI::write('  ' . CLI::color(' DONE ', 'black', 'green') . ' ' . $message);
    }

    private function warn(string $message): void
    {
        CLI::write('  ' . CLI::color(' WARN ', 'black', 'yellow') . ' ' . $message);
    }

    private function error(string $message): void
    {
        CLI::write('  ' . CLI::color(' ERROR ', 'white', 'red') . ' ' . $message);
    }

    public function setWatchConfig(array $watchPaths, string $stateFile, bool $isReload = false): void
    {
        $this->watchPaths = array_filter($watchPaths, 'is_dir');
        $this->stateFile = $stateFile;
        $this->isReload = $isReload;
        $this->fileMtimes = $this->scanMtimes();
    }

    public function run(?InputInterface $input = null, ?OutputInterface $output = null): int
    {
        // Keep Symfony Console from installing its own SIGINT exit handler.
        if (method_exists($this, 'setSignalsToDispatchEvent')) {
            $this->setSignalsToDispatchEvent();
        }

        $this->installInterruptGuard();

        try {
            return parent::run($input, $output);
        } finally {
            $this->restoreInterruptGuard();
        }
    }

    public function afterLoop()
    {
        parent::afterLoop();
        $this->installInterruptGuard();
    }

    protected function readline(bool $interactive = true)
    {
        try {
            $line = parent::readline($interactive);
        } catch (BreakException $e) {
            if ($this->interruptRequested) {
                $this->interruptRequested = false;
                CLI::write('  ⚠ Ctrl+C is disabled in Jengo Tinker. Type "exit" to leave the REPL.', 'yellow');

                return '';
            }

            if ($interactive && $this->isInteractiveTty()) {
                CLI::write('  ⚠ Ctrl+D is disabled in Jengo Tinker. Type "exit" to leave the REPL.', 'yellow');

                return '';
            }

            throw $e;
        }

        if ($this->interruptRequested) {
            $this->interruptRequested = false;
            CLI::write('  ⚠ Ctrl+C is disabled in Jengo Tinker. Type "exit" to leave the REPL.', 'yellow');

            return '';
        }

        if ($line === false && $interactive && $this->isInteractiveTty()) {
            CLI::write('  ⚠ Ctrl+D is disabled in Jengo Tinker. Type "exit" to leave the REPL.', 'yellow');

            return '';
        }

        return $line;
    }

    protected function runCommand(string $input)
    {
        $normalized = strtolower(rtrim(trim($input), ';'));

        if (in_array($normalized, ['exit', 'quit', 'q'], true)) {
            $this->cmdExit();
        }

        return parent::runCommand($input);
    }

    private function cmdExit(): bool
    {
        try {
            $this->saveSession('last');
        } catch (\Throwable $e) {
            CLI::write('  ⚠ Could not cache the session: ' . $e->getMessage(), 'yellow');
        }

        // PsySH prints the single "INFO  Goodbye." line for this BreakException.
        throw new BreakException('Goodbye');
    }

    private function installInterruptGuard(): void
    {
        if (!function_exists('pcntl_signal') || !defined('SIGINT')) {
            return;
        }

        if (!$this->originalInterruptHandlerSaved) {
            $this->originalInterruptHandler = pcntl_signal_get_handler(SIGINT);
            $this->originalInterruptHandlerSaved = true;
        }

        pcntl_async_signals(true);
        pcntl_signal(SIGINT, function (): void {
            $this->interruptRequested = true;
        });
    }

    private function restoreInterruptGuard(): void
    {
        if (!function_exists('pcntl_signal') || !defined('SIGINT')) {
            return;
        }

        pcntl_signal(SIGINT, $this->originalInterruptHandler ?? SIG_DFL);
    }

    private function isInteractiveTty(): bool
    {
        return defined('STDIN') && is_resource(STDIN) && @stream_isatty(STDIN);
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

        $changed = $this->getChangedFiles();
        if (!empty($changed)) {
            $syntaxError = $this->checkSyntax($changed);
            if ($syntaxError !== null) {
                $this->error('Syntax error detected — reload aborted:');
                CLI::write('    ' . $syntaxError, 'yellow');
                return null;
            }

            $this->triggerReload('File changes detected.', saveState: true, pendingCode: $code);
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
            'exit'     => $this->cmdExit(),
            'exit()'   => $this->cmdExit(),
            'quit'     => $this->cmdExit(),
            'quit()'   => $this->cmdExit(),
            'q'        => $this->cmdExit(),
            'q()'      => $this->cmdExit(),
            'reload'   => $this->cmdReload(),
            'fresh'    => $this->cmdFresh(),
            'save'     => $this->cmdSave($arg),
            'resume'   => $this->cmdResume($arg),
            'sessions' => $this->cmdSessions(),
            'preload'  => $this->cmdPreload($arg),
            'modules'  => $this->cmdModules(),
            'tables'   => $this->cmdTables(),
            'schema'   => $this->cmdSchema($arg),
            'sql'      => $this->cmdSql($arg),
            'routes'   => $this->cmdRoutes($arg),
            'cfg'      => $this->cmdConfig($arg),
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
        $this->cmdClear();
        $this->triggerReload('Fresh session requested.', saveState: false);
        return true;
    }

    private function cmdSave(string $name): bool
    {
        $sessionName = $name !== '' ? preg_replace('/[^a-zA-Z0-9_-]/', '_', $name) : 'last';
        $count = $this->saveSession($sessionName);
        $this->success("Saved session '{$sessionName}' ({$count} variable(s)).");
        return true;
    }

    private function cmdResume(string $name): bool
    {
        $this->restoreSession($name);

        return true;
    }

    public function restoreSession(string $name = 'last'): bool
    {
        $sessionName = $name !== '' ? preg_replace('/[^a-zA-Z0-9_-]/', '_', $name) : 'last';
        $file = $this->getSessionPath($sessionName);

        if (!is_file($file)) {
            CLI::write("  ✗ No cached session found for '{$sessionName}'.", 'red');
            return false;
        }

        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data)) {
            CLI::write("  ✗ Failed to read session '{$sessionName}'.", 'red');
            return false;
        }

        $scope = $this->getScopeVariables();
        $restored = 0;
        $dropped = $data['dropped'] ?? [];

        foreach ($data['variables'] ?? [] as $key => $serialized) {
            try {
                $scope[$key] = unserialize($serialized);
                $restored++;
            } catch (\Throwable) {
                $dropped[] = '$' . $key;
            }
        }

        $this->setScopeVariables($scope);
        $this->success("Resumed session '{$sessionName}' ({$restored} variable(s) restored).");

        if (!empty($dropped)) {
            $this->warn('Dropped non-serializable: ' . implode(', ', array_unique($dropped)));
        }

        return true;
    }

    private function cmdSessions(): bool
    {
        $dir = JengoDirectory::cache('tinker_sessions');
        if (!is_dir($dir)) {
            CLI::write('  No cached sessions found.', 'dark_gray');
            return true;
        }

        $files = glob($dir . '/*.json') ?: [];
        if (empty($files)) {
            CLI::write('  No cached sessions found.', 'dark_gray');
            return true;
        }

        $rows = [];
        foreach ($files as $file) {
            $name = basename($file, '.json');
            $data = json_decode((string) file_get_contents($file), true);
            $count = count($data['variables'] ?? []);
            $savedAt = $data['saved_at'] ?? date('Y-m-d H:i:s', filemtime($file));
            $rows[] = [$name, (string) $count, $savedAt];
        }

        CLI::table($rows, ['Session', 'Variables', 'Saved At']);
        return true;
    }

    public function saveSession(string $name = 'last'): int
    {
        $payload = $this->buildStatePayload();
        $payload['saved_at'] = date('Y-m-d H:i:s');

        $file = $this->getSessionPath($name);
        $dir = dirname($file);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        file_put_contents($file, json_encode($payload));
        return count($payload['variables']);
    }

    private function getSessionPath(string $name): string
    {
        return JengoDirectory::cache('tinker_sessions/' . $name . '.json');
    }

    private function cmdPreload(string $filter): bool
    {
        $imported = $this->preloadClasses($filter);
        $count = count($imported);

        $this->success("Preloaded {$count} class(es).");
        foreach ($imported as $fqcn) {
            CLI::write("    • {$fqcn}", 'dark_gray');
        }

        return true;
    }

    public function preloadClasses(string $filter = ''): array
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

        $imported = [];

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
                    $shortName = basename(str_replace('\\', '/', $fqcn));

                    if (isset($this->preloadedShortNames[$shortName])) {
                        continue;
                    }

                    if (class_exists($fqcn)) {
                        $this->preloadedShortNames[$shortName] = $fqcn;
                        $imported[] = $fqcn;
                    }
                }
            }
        }

        if (!empty($imported)) {
            $useStatements = implode("\n", array_map(static fn(string $fqcn): string => "use {$fqcn};", $imported));
            try {
                parent::addCode($useStatements, true);
            } catch (\Throwable) {
                // Fallback: try individually if a single alias collided
                foreach ($imported as $fqcn) {
                    try {
                        parent::addCode("use {$fqcn};", true);
                    } catch (\Throwable) {
                        // Skip colliding alias
                    }
                }
            }
        }

        return $imported;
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
            $this->error("Table '{$table}' does not exist.");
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
            $this->success('SQL query logging enabled.');
            return true;
        }

        if ($mode === 'off') {
            if ($this->sqlLogging && $this->sqlListener !== null) {
                Events::removeListener('DBQuery', $this->sqlListener);
                $this->sqlListener = null;
                $this->sqlLogging = false;
            }
            $this->warn('SQL query logging disabled.');
            return true;
        }

        $status = $this->sqlLogging ? 'on' : 'off';
        $this->info("SQL logging is currently {$status}. Usage: sql on | sql off");
        return true;
    }

    private function cmdRoutes(string $filter): bool
    {
        $collection = service('routes')->loadRoutes();
        $collector = new \CodeIgniter\Router\DefinedRouteCollector($collection);
        $rows = [];

        foreach ($collector->collect() as $route) {
            $method = strtoupper($route['method']);
            $uri = $route['route'];
            $handler = $route['handler'];

            if ($filter !== '' && stripos($uri, $filter) === false && stripos($handler, $filter) === false && stripos($method, $filter) === false) {
                continue;
            }

            $rows[] = [$method, $uri, $handler];
        }

        if (empty($rows)) {
            CLI::write('  No matching routes found.', 'dark_gray');
            return true;
        }

        CLI::table($rows, ['Method', 'Route', 'Handler']);
        return true;
    }

    private function cmdConfig(string $name): bool
    {
        if ($name === '') {
            CLI::write('  Usage: cfg <ConfigName> (e.g., cfg App, cfg Filters)', 'yellow');
            return true;
        }

        $cfg = config($name);
        if ($cfg === null) {
            $this->error("Config '{$name}' not found.");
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
            ['fresh',            'Reset session variables and restart a clean shell'],
            ['save [name]',      'Cache current session variables (default: last)'],
            ['resume [name]',    'Restore a previously cached session (default: last)'],
            ['sessions',         'List all cached Tinker sessions'],
            ['tables',          'List all database tables'],
            ['schema <table>',  'Show columns, types, and keys for a table'],
            ['sql on | off',    'Toggle live SQL query logging'],
            ['routes [filter]', 'List registered routes (optionally filtered)'],
            ['cfg <Name>',      'Dump a CodeIgniter config class (e.g., cfg Filters)'],
            ['env',             'Show environment, PHP/CI versions, and DB info'],
            ['vars',            'List all variables currently in scope'],
            ['clear',           'Clear the terminal screen'],
            ['exit (or quit, q)', 'Save the session and leave the REPL'],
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

    private function getChangedFiles(): array
    {
        if (empty($this->watchPaths)) {
            return [];
        }

        $current = $this->scanMtimes();
        $changed = [];

        foreach ($current as $path => $mtime) {
            if (!isset($this->fileMtimes[$path]) || $this->fileMtimes[$path] !== $mtime) {
                $changed[] = $path;
            }
        }

        return $changed;
    }

    private function checkSyntax(array $files): ?string
    {
        foreach ($files as $file) {
            $output = [];
            $exitCode = 0;
            exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1', $output, $exitCode);

            if ($exitCode !== 0) {
                return trim(implode("\n", $output));
            }
        }

        return null;
    }

    private function triggerReload(string $reason, bool $saveState = true, string $pendingCode = ''): void
    {
        if (!function_exists('pcntl_exec')) {
            $this->warn("{$reason} (pcntl_exec unavailable; please restart tinker manually)");
            return;
        }

        if ($saveState) {
            $this->saveState($pendingCode);
            putenv("JENGO_TINKER_STATE={$this->stateFile}");
        } else {
            @unlink($this->stateFile);
            putenv('JENGO_TINKER_STATE');
        }

        CLI::newLine();
        $this->info("{$reason} Reloading tinker...");

        $argv = $_SERVER['argv'];
        if (defined('ROOTPATH') && is_file(ROOTPATH . 'spark')) {
            $argv[0] = ROOTPATH . 'spark';
        } elseif (!is_file($argv[0]) && ($resolved = realpath($argv[0]))) {
            $argv[0] = $resolved;
        }

        pcntl_exec(PHP_BINARY, $argv);
    }

    private function saveState(string $pendingCode = ''): void
    {
        file_put_contents($this->stateFile, json_encode($this->buildStatePayload($pendingCode)));
    }

    private function buildStatePayload(string $pendingCode = ''): array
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
                $serializable[$key] = serialize($value);
            } catch (\Throwable) {
                $dropped[] = '$' . $key;
            }
        }

        return [
            'variables'   => $serializable,
            'dropped'     => $dropped,
            'pendingCode' => $pendingCode,
        ];
    }
}
