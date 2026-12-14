<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['editions', 'edition_media'] as $table) {
            foreach (['UPDATE', 'DELETE'] as $verb) {
                DB::unprepared("CREATE TRIGGER {$table}_no_{$verb} BEFORE {$verb} ON {$table}
                    FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Immutable edition'");
            }
        }
        // Media rows are assembled before publication advances the product revision.
        DB::unprepared("CREATE TRIGGER edition_media_open BEFORE INSERT ON edition_media FOR EACH ROW
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM editions e JOIN products p ON p.id=e.product_id
                    WHERE e.id=NEW.edition_id AND p.revision=e.revision AND NOT (p.published <=> e.id)) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Published media is sealed';
                END IF;
            END");
        DB::unprepared("CREATE TRIGGER skus_identity BEFORE UPDATE ON skus FOR EACH ROW
            BEGIN
                IF NEW.id <> OLD.id OR NEW.product_id <> OLD.product_id OR BINARY NEW.combination <> BINARY OLD.combination THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Stable SKU identity';
                END IF;
            END");
        DB::unprepared("CREATE TRIGGER skus_no_delete BEFORE DELETE ON skus
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Retire the option instead'");
    }

    public function down(): void
    {
        foreach (['skus_no_delete', 'skus_identity', 'edition_media_open', 'edition_media_no_DELETE',
            'edition_media_no_UPDATE', 'editions_no_DELETE', 'editions_no_UPDATE'] as $trigger) {
            DB::unprepared("DROP TRIGGER {$trigger}");
        }
    }
};
