<?php 

declare(strict_types=1);

namespace Jengo\Base\Installers\Libraries;

use Jengo\Base\Support\JengoDirectory;

class InstallerTracker
{
    protected string $file;
    protected bool $isCustomPath = false;

    public function __construct(?string $file = null)
    {
        if ($file !== null && (str_starts_with($file, '/') || str_starts_with($file, '\\') || str_contains($file, DIRECTORY_SEPARATOR))) {
            $this->file = $file;
            $this->isCustomPath = true;
        } else {
            // Default to config/installers.php in the new directory structure, or specified subpath
            $this->file = $file ?? 'config/installers.php';
        }
    }

    public function all(): array
    {
        if ($this->isCustomPath) {
            if (! file_exists($this->file)) {
                return [];
            }
            return require $this->file;
        }

        // Check if config/installers.php exists
        if (JengoDirectory::has($this->file)) {
            return JengoDirectory::readPhpArray($this->file, []);
        }

        // Backward compatibility: check if legacy root installers.php exists
        if (JengoDirectory::has('installers.php')) {
            $legacyData = JengoDirectory::readPhpArray('installers.php', []);
            // Auto-migrate to config/installers.php if writing to default file
            if ($this->file === 'config/installers.php' && !empty($legacyData)) {
                JengoDirectory::writePhpArray('config/installers.php', $legacyData);
                JengoDirectory::delete('installers.php');
            }
            return $legacyData;
        }

        return [];
    }

    public function isInstalled(string $name): bool
    {
        return ($this->all()[$name]['installed'] ?? false) === true;
    }

    public function markInstalled(string $name): void
    {
        $data = $this->all();

        $data[$name] = [
            'installed'    => true,
            'installed_at' => gmdate('c'),
        ];

        if ($this->isCustomPath) {
            $dir = dirname($this->file);
            if (! is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            $export = var_export($data, true);
            file_put_contents($this->file, "<?php\n\nreturn {$export};\n");
            return;
        }

        JengoDirectory::writePhpArray($this->file, $data);
    }
}
