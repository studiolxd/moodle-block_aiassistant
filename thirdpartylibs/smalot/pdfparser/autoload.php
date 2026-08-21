<?php
// Minimal PSR-4-compatible autoloader for the vendored smalot/pdfparser
// library, registered lazily by the plugin's extractor instead of relying on
// a Composer-managed autoloader that Moodle installations may not run.

defined('MOODLE_INTERNAL') || die();

spl_autoload_register(static function (string $class): void {
    $prefix = 'Smalot\\PdfParser\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . '/src/Smalot/PdfParser/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
