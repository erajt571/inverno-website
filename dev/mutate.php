<?php

// Negative-control helper: php mutate.php <file> <search> <replace> [all]. Replaces exactly one
// occurrence (every occurrence with "all", at least one), or exits 3 so a control whose target
// moved is reported instead of passing vacuously. Used only on an isolated copy of the app.
[$_, $file, $search, $replace] = $argv + [null, null, null, null];
$all = ($argv[4] ?? '') === 'all';
$text = (string) file_get_contents($file);
$count = substr_count($text, $search);
if ($count === 0 || (! $all && $count !== 1)) {
    fwrite(STDERR, "mutation target found $count times in $file\n");
    exit(3);
}
file_put_contents($file, str_replace($search, $replace, $text));
