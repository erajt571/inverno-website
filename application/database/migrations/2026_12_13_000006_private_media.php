<?php

use App\Catalogue\MediaStore;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Run offline. On failure the source column remains usable and re-running verifies existing files.
    public function up(): void
    {
        if (! Schema::hasColumn('media_files', 'body')) {
            return;
        }
        MediaStore::exclusive(function () {
            if (! Schema::hasColumn('media_files', 'digest')) {
                DB::statement('ALTER TABLE media_files ADD digest CHAR(64) NULL, ADD length INT UNSIGNED NULL, ADD INDEX media_digest(digest)');
            }
            foreach (DB::table('media_files')->orderBy('media_id')->orderBy('file')->lazy(1) as $row) {
                $digest = MediaStore::put($row->body);
                DB::table('media_files')->where(['media_id' => $row->media_id, 'file' => $row->file])->update(['digest' => $digest, 'length' => strlen($row->body)]);
            }
            if (! MediaStore::complete(DB::table('media')->pluck('id')->all())) {
                throw new RuntimeException('Media migration incomplete.');
            }
            DB::statement('ALTER TABLE media_files MODIFY digest CHAR(64) NOT NULL, MODIFY length INT UNSIGNED NOT NULL, DROP COLUMN body');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('media_files', 'digest')) {
            return;
        }
        MediaStore::exclusive(function () {
            if (! MediaStore::complete(DB::table('media')->pluck('id')->all())) {
                throw new RuntimeException('Restore media before rollback.');
            }
            if (! Schema::hasColumn('media_files', 'body')) {
                DB::statement('ALTER TABLE media_files ADD body MEDIUMBLOB NULL');
            }
            foreach (DB::table('media_files')->select(['media_id', 'file', 'digest'])->orderBy('media_id')->orderBy('file')->lazy() as $row) {
                $body = file_get_contents(MediaStore::path($row->digest));
                if ($body === false || hash('sha256', $body) !== $row->digest) {
                    throw new RuntimeException('Invalid rollback source.');
                }
                DB::table('media_files')->where(['media_id' => $row->media_id, 'file' => $row->file])->update(['body' => $body]);
            }
            DB::statement('ALTER TABLE media_files MODIFY body MEDIUMBLOB NOT NULL, DROP COLUMN digest, DROP COLUMN length');
        });
    }
};
