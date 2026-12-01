<?php

declare(strict_types=1);

namespace Jengo\Base\Libraries;

use CodeIgniter\CLI\CLI;
use Psy\Shell;

class JengoShell extends Shell
{
    private array $fileMtimes = [];
    private array $watchPaths = [];
    private string $stateFile = '';
    private bool $isReload = false;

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
        $trimmed = trim($code);

        if ($trimmed === 'reload' || $trimmed === 'reload;') {
            $this->triggerReload('Manual reload requested.');
        }

        if ($this->hasFilesChanged()) {
            $this->triggerReload('File changes detected.');
        }

        return parent::addCode($code, $silent);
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

    private function triggerReload(string $reason): void
    {
        if (!function_exists('pcntl_exec')) {
            CLI::write("  ⚠ {$reason} (pcntl_exec unavailable; please restart tinker manually)", 'yellow');
            return;
        }

        $this->saveState();

        CLI::newLine();
        CLI::write("  ↻ {$reason} Reloading tinker...", 'cyan');

        putenv("JENGO_TINKER_STATE={$this->stateFile}");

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
