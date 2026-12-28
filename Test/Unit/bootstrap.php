<?php
declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $prefix = 'KramKit\\ProductLabels\\';
    if (str_starts_with($class, $prefix)) {
        $file = dirname(__DIR__, 2) . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
}, prepend: true);

if (!function_exists('__')) {
    require_once dirname((new ReflectionClass(Magento\Framework\Phrase::class))->getFileName()) . '/Phrase/__.php';
}
