<?php

declare(strict_types=1);

namespace App\Integrity;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// A table's definition as MySQL prints it, for the exact comparisons in the migrations. MySQL
// repeats the table's own collation on each text column, and adds the character set once a column
// was created with either (as every restored table is). Both say nothing beyond the table's
// default, so they are left out. Any other character set or collation stays visible.
final class Definition
{
    /**
     * A column of valid JSON kept as the exact text written. MySQL's own JSON type reorders keys and
     * rewrites spacing and numbers, and seals, review proofs and reads compare these documents exactly.
     */
    public static function json(string $column): string
    {
        return "longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin CHECK (json_valid(`$column`))";
    }

    public static function of(string $table): ?string
    {
        if (! Schema::hasTable($table)) {
            return null;
        }
        $ddl = DB::selectOne("SHOW CREATE TABLE `$table`")->{'Create Table'};

        return self::plain($ddl);
    }

    public static function plain(string $ddl): string
    {
        $ddl = (string) preg_replace('/^(  `\w+` [a-z]+(?:\(\d+\))?)(?: CHARACTER SET utf8mb4)? COLLATE utf8mb4_unicode_ci/m', '$1', $ddl);

        return (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', $ddl);
    }
}
