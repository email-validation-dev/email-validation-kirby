<?php

declare(strict_types=1);

// The plugin's classes (namespace EmailValidationOrg\Kirby, folder classes/), loaded on first use. No Composer:
// the plugin folder is copied into site/plugins/ and runs on PHP's own extensions (curl, json).
spl_autoload_register(static function (string $class): void {
    $prefix = 'EmailValidationOrg\\Kirby\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
