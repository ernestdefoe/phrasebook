<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

// Translation keys are case-sensitive ("placeholder_help.Attendee" and
// "placeholder_help.attendee" are two strings), but MySQL and MariaDB compare
// text case-insensitively by default, so the second key of such a pair broke
// the unique index and the run failed to start. PostgreSQL and SQLite already
// compare exactly.
$collate = function (Builder $schema, string $collation): void {
    if (! in_array($schema->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
        return;
    }

    foreach (['phrasebook_items', 'phrasebook_ledger'] as $table) {
        $schema->table($table, function (Blueprint $table) use ($collation) {
            $table->string('key', 255)->charset('utf8mb4')->collation($collation)->change();
        });
    }
};

return [
    'up' => fn (Builder $schema) => $collate($schema, 'utf8mb4_bin'),
    'down' => fn (Builder $schema) => $collate($schema, 'utf8mb4_unicode_ci'),
];
