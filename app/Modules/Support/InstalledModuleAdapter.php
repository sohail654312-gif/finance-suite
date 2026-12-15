<?php

declare(strict_types=1);

namespace App\Modules\Support;

use App\Models\Module;
use App\Modules\Contracts\ModuleInterface;

final class InstalledModuleAdapter implements ModuleInterface
{
    private bool $enabled = false;

    private string $name;

    private string $version;

    private string $description;

    /** @param class-string $moduleClass */
    public function __construct(string $moduleClass)
    {
        // Cache the metadata and state, not a package object that may carry
        // non-serializable services wired into its constructor.
        $module = new $moduleClass();
        $this->name = is_callable([$module, 'getName']) ? (string) $module->getName() : class_basename($moduleClass);
        $this->version = is_callable([$module, 'getVersion']) ? (string) $module->getVersion() : '1.0.0';
        $this->description = is_callable([$module, 'getDescription']) ? (string) $module->getDescription() : '';

        try {
            $this->enabled = (bool) Module::where('name', $this->name)->value('enabled');
        } catch (\Throwable) {
            // The registry can be inspected before the module table exists.
        }
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getVersion(): string
    {
        return $this->version;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    public function getDependencies(): array
    {
        return [];
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function enable(): void
    {
        $this->enabled = true;
    }

    public function disable(): void
    {
        $this->enabled = false;
    }

    public function install(): void
    {
        $this->enable();
    }

    public function uninstall(): void
    {
        $this->disable();
    }

    public function getConfig(): array
    {
        $config = config(strtolower($this->name), []);

        return is_array($config) ? $config : [];
    }
}
