<?php
declare(strict_types=1);

/**
 * Zero-dependency PSR-4 autoloader for MeyiLNET\TurkeyCargo.
 * Use this if your project does not use Composer.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'MeyiLNET\\TurkeyCargo\\';
    $baseDir = __DIR__ . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;

    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relativeClass = substr($class, strlen($prefix));
    $file = $baseDir . str_replace('\\', DIRECTORY_SEPARATOR, $relativeClass) . '.php';

    if (is_file($file)) {
        require $file;
    }
});
