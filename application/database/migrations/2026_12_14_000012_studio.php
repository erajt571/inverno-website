<?php

use App\Orders\Snapshot;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_revisions', function (Blueprint $t) {
            $t->uuid('bag_revision')->nullable();
        });
        Schema::create('order_names', function (Blueprint $t) {
            $t->foreignId('revision_id')->constrained('order_revisions')->restrictOnDelete();
            $t->char('digest', 64);
            $t->primary(['digest', 'revision_id']);
        });
        // Offline upgrade. Only the current revision is searchable. Never rewrite sealed snapshots.
        DB::table('order_revisions as r')->join('orders as o', fn ($join) => $join->on('o.id', 'r.order_id')->on('o.revision', 'r.revision'))
            ->select('r.id', 'r.contact')->chunkById(100, function ($rows) {
                foreach ($rows as $row) {
                    Snapshot::indexName($row->id, json_decode(Crypt::decryptString($row->contact), true, flags: JSON_THROW_ON_ERROR)['name']);
                }
            }, 'r.id', 'id');
        Schema::create('link_events', function (Blueprint $t) {
            $t->id();
            $t->char('operation_id', 64)->unique();
            $t->foreign('operation_id')->references('id')->on('operations')->restrictOnDelete();
            $t->foreignId('order_id')->constrained()->restrictOnDelete();
            $t->unsignedInteger('revision');
            $t->string('actor', 32);
            $t->unsignedInteger('owner_epoch');
            $t->unsignedInteger('credential_epoch');
            $t->string('action', 12);
            $t->boolean('contact_verified');
            $t->timestamp('created_at', 6)->useCurrent();
        });
        DB::statement("ALTER TABLE link_events ADD CHECK (action = 'revoke' OR (action IN ('copy','replace') AND contact_verified = 1))");
        foreach (['UPDATE', 'DELETE'] as $verb) {
            DB::unprepared("CREATE TRIGGER link_events_no_$verb BEFORE $verb ON link_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Immutable link history'");
        }
    }

    public function down(): void
    {
        if (DB::table('link_events')->exists() || DB::table('order_revisions')->whereNotNull('bag_revision')->exists()) {
            throw new RuntimeException('Preserve link history and receipt identity.');
        }
        Schema::drop('link_events');
        Schema::drop('order_names');
        Schema::table('order_revisions', fn (Blueprint $t) => $t->dropColumn('bag_revision'));
    }
};
