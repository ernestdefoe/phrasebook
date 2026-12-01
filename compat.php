<?php

// standards-ok: the namespace was Ernestdefoe\Phrasebook\ until this release. Code, other extensions and stored strings
// (queued jobs) that still use that spelling keep loading: PHP's class names are case-insensitive, but
// Composer's psr-4 lookup is not, and a nested autoload of the same name in another case is refused,
// so the file is required directly.
spl_autoload_register(static function (string $class): void {
    if (strncasecmp($class, 'ErnestDefoe\\Phrasebook\\', 23) === 0 && strncmp($class, 'ErnestDefoe\\Phrasebook\\', 23) !== 0
        && is_file($file = __DIR__.'/src/'.str_replace('\\', '/', substr($class, 23)).'.php')) {
        require_once $file;
    }
});
