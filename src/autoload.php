<?php
declare(strict_types=1);

/**
 * Minimal PSR-4 style autoloader for the Bt namespace (no Composer required).
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'Bt\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = __DIR__ . '/' . $relative . '.php';
    if (is_file($file)) {
        require $file;
    }
});
