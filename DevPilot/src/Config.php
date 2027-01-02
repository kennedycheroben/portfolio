<?php
declare(strict_types=1);

namespace DevPilot;

use OutOfBoundsException;

final class Config
{
    private static ?string $devpilotRoot = null;
    private static ?string $registryPath = null;
    private static array $cache = [];

    public static function getRoot(): string
    {
        if (self::$devpilotRoot === null) {
            self::$devpilotRoot = dirname(__DIR__);
        }
        return self::$devpilotRoot;
    }

    public static function getRegistryPath(): string
    {
        if (self::$registryPath === null) {
            self::$registryPath = self::getRoot() . DIRECTORY_SEPARATOR . 'registry' . DIRECTORY_SEPARATOR . 'projects.json';
        }
        return self::$registryPath;
    }

    public static function ensureDirectories(): void
    {
        $dirs = [
            dirname(self::getRegistryPath()),
            self::getRoot() . '/logs',
        ];

        foreach ($dirs as $dir) {
            if (!is_dir($dir)) {
                if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
                    throw new \RuntimeException('DevPilot runtime directory could not be created');
                }
            }
            if (!is_writable($dir)) {
                throw new \RuntimeException('DevPilot runtime directory is not writable');
            }
        }
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }

        $envValue = getenv(strtoupper($key));
        if ($envValue !== false) {
            self::$cache[$key] = $envValue;
            return $envValue;
        }

        $configFile = self::getRoot() . '/config.json';
        if (is_readable($configFile) && !isset(self::$cache['_config'])) {
            self::$cache['_config'] = json_decode(file_get_contents($configFile), true) ?: [];
        }

        $value = self::$cache['_config'][$key] ?? $default;
        self::$cache[$key] = $value;
        return $value;
    }

    public static function set(string $key, mixed $value): void
    {
        self::$cache[$key] = $value;
    }

    public static function validatePath(string $path): string
    {
        if (empty($path)) {
            throw new OutOfBoundsException('Path cannot be empty');
        }

        $portablePath = str_replace('\\', '/', $path);
        if (in_array('..', explode('/', $portablePath), true)) {
            throw new OutOfBoundsException('Path traversal detected');
        }
        $realPath = realpath($path);
        if ($realPath === false || !is_dir($realPath)) {
            throw new OutOfBoundsException('Path does not exist or is not a directory');
        }

        return $realPath;
    }
}
