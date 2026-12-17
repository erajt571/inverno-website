<?php

// P5B B2 negative controls (checkpoints I and II). Run inside the isolated dev container only:
//   docker exec -w /app inverno-p5b-dev php /checks/b2-negative.php [control ...]
// Each control copies the application to a fresh temporary folder (never the mounted working
// tree), applies one deliberate regression with mutate.php, migrates the synthetic test
// database from scratch with isolated storage, runs the one test that guards it and requires
// that test to fail with its intended message. The unmutated copy must pass first.
// Synthetic keys only. Exit 0 only when every requested control behaved as expected.
if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'testing' || getenv('DB_HOST') !== 'sql' || getenv('DB_DATABASE') !== 'inverno_testing') {
    fwrite(STDERR, "Refused: isolated test container only.\n");
    exit(2);
}
$t = fn (string $name) => "BackupRestoreTest::$name";
$controls = [
    'minor1-issue-guard' => [$t('test_a_first_owner_grant_is_never_issued_on_an_unfinished_restore'), 'A grant was issued on an unfinished restore.', [
        ['app/Identity/FirstOwner.php', "if (Pause::unfinished()) {\n                throw new RuntimeException('This restore did not finish.", "if (false) {\n                throw new RuntimeException('This restore did not finish."]]],
    'minor2-single-read' => [$t('test_archive_reads_accumulate_short_reads_and_fail_closed_on_damage'), 'A short read was taken as damage: truncated', [
        ['app/Operations/Archive.php', 'while (($missing = $length - strlen($bytes)) > 0) {', 'if (($missing = $length - strlen($bytes)) > 0) {'],
        ['app/Operations/Archive.php', "            \$bytes .= \$part;\n        }\n\n        return \$bytes;", "            \$bytes .= \$part;\n        }\n\n        return strlen(\$bytes) === \$length ? \$bytes : throw new BackupFailure('truncated');"]]],
    'minor3-no-discard-in-backup' => [$t('test_archive_handles_are_released_once_and_the_original_failure_is_kept'), 'An archive handle is still open.', [
        ['app/Operations/Backup.php', "            \$archive->discard();\n            throw \$e;", '            throw $e;', 'all']]],
    'minor3-discard-noop' => [$t('test_archive_handles_are_released_once_and_the_original_failure_is_kept'), 'Released exactly once.', [
        ['app/Operations/Archive.php', "        try {\n            \$this->release();\n        } catch", "        try {\n        } catch"]]],
    'minor3-p5a-close' => [$t('test_archive_handles_are_released_once_and_the_original_failure_is_kept'), "fsync(): Can't fsync this stream!", [
        ['app/Operations/Archive.php', "        } finally {\n            // Released exactly once, whether the final write, the sync or the close fails.\n            \$closed = \$this->release();\n        }", "            \$closed = \$this->release();\n        } finally {\n        }"],
        ['app/Operations/Archive.php', '@fflush($this->handle) && @fsync($this->handle)', 'fflush($this->handle) && fsync($this->handle)']]],
    'minor4-glob-emptiness' => [$t('test_restore_targets_and_cleanup_enumerate_every_entry_and_never_follow_links'), 'Expected target', [
        ['app/Operations/Restore.php', 'Backup::entries($target) !== []', "(glob(\$target.'/{,.}[!.]*', GLOB_BRACE) ?: []) !== []"]]],
    'minor4-alias-link' => [$t('test_restore_targets_and_cleanup_enumerate_every_entry_and_never_follow_links'), 'Expected target', [
        ['app/Operations/Restore.php', '|| is_link($named) ||', "|| is_link(rtrim(\$media, '/')) ||"]]],
    'minor4-name-guard' => [$t('test_restore_targets_and_cleanup_enumerate_every_entry_and_never_follow_links'), 'Expected target', [
        ['app/Operations/Restore.php', "if (trim(\$media) === '' || \$parts === [] || in_array('..', \$parts, true)) {", 'if (false) {']]],
    'minor4-glob-cleanup' => [$t('test_restore_targets_and_cleanup_enumerate_every_entry_and_never_follow_links'), 'partial" does not exist', [
        ['app/Operations/Backup.php', "foreach (array_diff(@scandir(\$dir) ?: [], ['.', '..']) as \$name) {\n            self::remove(\$dir.'/'.\$name);", "foreach (glob(\$dir.'/{,.}[!.]*', GLOB_BRACE) ?: [] as \$name) {\n            self::remove(\$name);"]]],
    'note1-audit-exception' => [$t('test_malformed_film_metadata_is_an_explicit_media_failure'), 'HttpException', [
        ['app/Console/Commands/AuditMedia.php', '} catch (HttpExceptionInterface|\JsonException) {', '} catch (\LogicException|\JsonException) {']]],
    'note3-shared-film' => [$t('test_short_media_reads_are_accumulated_into_exact_chunks'), 'is greater than 1048576', [
        ['tests/BackupRestoreTest.php', "\$largest = \$this->film(self::container(2 * Backup::CHUNK + 4321));\n        self::assertSame(2 * Backup::CHUNK + 4321, (int) DB::table('studio_films')->where('id', \$largest)->value('bytes'));",
            "\$largest = (string) DB::table('studio_films')->orderByDesc('bytes')->value('id');\n        self::assertGreaterThan(Backup::CHUNK, (int) DB::table('studio_films')->where('id', \$largest)->value('bytes'));"]]],
    'note3-shared-object' => [$t('test_an_object_the_restore_refuses_is_closed_once_and_leaves_no_partial_file'), 'Undefined array key 0', [
        ['tests/BackupRestoreTest.php', "        \$this->film(self::container());\n        \$dir = \$this->backup();\n        \$first =", "        \$dir = \$this->backup();\n        \$first ="]]],
    // Checkpoint II.
    'media-film-limit' => [$t('test_a_film_one_byte_over_the_limit_is_refused_and_stores_nothing'), 'Expected response status code [413]', [
        ['app/Catalogue/Film.php', 'abort_if(strlen($raw) > self::MAX, 413);', '']]],
    'aud05-prune-releases' => ['InsightsTest::test_an_overdue_confirmed_order_is_flagged_and_keeps_its_reservation', 'Failed asserting that two arrays are identical', [
        ['app/Console/Commands/PruneTransient.php', "    public function handle(): int\n    {\n", "    public function handle(): int\n    {\n        \\Illuminate\\Support\\Facades\\DB::table('reservations')->delete();\n"]]],
    // P6 carry-forward (m-01, m-02). The Backup::database pre-try release has no control here: with the
    // release moved back outside the try, its test still passes, because PHP frees the unreferenced
    // archive while the failure unwinds (run and recorded in the P6 development entry).
    'p6-audit-json' => [$t('test_json_the_decoder_refuses_is_an_explicit_media_failure'), 'JsonException', [
        ['app/Console/Commands/AuditMedia.php', '} catch (HttpExceptionInterface|\JsonException) {', '} catch (HttpExceptionInterface) {']]],
    'p6-archive-header' => [$t('test_an_archive_whose_header_cannot_be_written_is_released_once'), 'Released exactly once.', [
        ['app/Operations/Archive.php', "        } catch (\\Throwable \$e) {\n            // The caller never receives this archive, so it cannot discard it: release it here.\n            \$archive->discard();\n            throw \$e;\n        }", "        } finally {\n        }"]]],
    'p6-fail-fast' => ['DatabaseOutageTest::test_an_unreachable_database_fails_each_request_within_ten_seconds_and_the_identical_retry_places_one_order', 'GET /health took', [
        ['app/Providers/AppServiceProvider.php', "\$this->app->bind('db.connector.mariadb', FailFastConnector::class);", '']]],
    'p6-connect-timeout' => ['DatabaseOutageTest::test_an_unreachable_database_fails_each_request_within_ten_seconds_and_the_identical_retry_places_one_order', 'The shipped connect timeout.', [
        ['config/database.php', "            'options' => [PDO::ATTR_TIMEOUT => \$timeout],\n        ],\n        // Isolated", "        ],\n        // Isolated"]]],
    'safelog-channel' =>['BoundaryTest::test_the_configured_channel_applies_the_filter_and_never_falls_back', 'The emergency logger was used.', [
        ['app/Logging/SafeLog.php', 'final class SafeLog implements ProcessorInterface', 'final class SafeLog']]],
];
$wanted = array_slice($argv, 1) ?: array_keys($controls);
$keys = 'export APP_KEY="base64:$(head -c 32 /dev/urandom | base64)"; export LOOKUP_KEYS="$(php -r \'echo require "tests/lookupKeys.php";\')"; ';
$run = function (string $copy, string $filter) use ($keys): array {
    $storage = $copy.'/.storage-'.bin2hex(random_bytes(4));
    foreach (['framework/views', 'logs', 'app/private'] as $sub) {
        mkdir("$storage/$sub", 0700, true);
    }
    $command = 'cd '.escapeshellarg($copy).' && '.$keys.'export LARAVEL_STORAGE_PATH='.escapeshellarg($storage).'; php artisan migrate:fresh -n >/dev/null 2>&1 && '
        .'vendor/bin/phpunit --fail-on-warning --fail-on-risky --fail-on-skipped --fail-on-empty-test-suite --filter '.escapeshellarg($filter.'$').' tests 2>&1';
    exec($command, $out, $status);

    return [$status, implode("\n", $out)];
};
$fresh = function (): string {
    $copy = sys_get_temp_dir().'/b2nc-'.bin2hex(random_bytes(6));
    mkdir($copy, 0700);
    exec('tar -C /app --exclude=./node_modules --exclude=./storage --exclude=./local-only -cf - . | tar -C '.escapeshellarg($copy).' -xf -', $o, $s);
    if ($s !== 0) {
        throw new RuntimeException('copy failed');
    }

    return $copy;
};
$failures = 0;
foreach ($wanted as $name) {
    [$filter, $expected, $mutations] = $controls[$name] ?? throw new InvalidArgumentException("Unknown control $name");
    $copy = $fresh();
    [$status, $out] = $run($copy, $filter);
    $control = $status === 0 && str_contains($out, 'OK (1 test');
    foreach ($mutations as $m) {
        exec('php /checks/mutate.php '.implode(' ', array_map('escapeshellarg', [$copy.'/'.$m[0], $m[1], $m[2], $m[3] ?? ''])), $o, $s);
        if ($s !== 0) {
            $control = false;
        }
    }
    [$status, $mutated] = $run($copy, $filter);
    $caught = $status !== 0 && str_contains($mutated, $expected);
    exec('rm -rf '.escapeshellarg($copy));
    $ok = $control && $caught;
    $failures += $ok ? 0 : 1;
    printf("%s %s: unmutated %s; mutated exit %d, %s\n", $ok ? 'PASS' : 'FAIL', $name, $control ? 'passed' : 'DID NOT PASS', $status,
        $caught ? 'failed as intended ('.$expected.')' : 'NOT CAUGHT');
    if (! $caught) {
        echo substr($mutated, -2500), "\n";
    } else {
        // The intended failure, for the record.
        preg_match('/\d+\) .*?(?=\n\n[A-Z]|\z)/s', $mutated, $first);
        echo '    ', str_replace("\n", "\n    ", substr($first[0] ?? '', 0, 900)), "\n";
    }
}
echo $failures === 0 ? 'All '.count($wanted)." negative controls behaved as intended.\n" : "$failures negative controls did not behave as intended.\n";
exit($failures === 0 ? 0 : 1);
