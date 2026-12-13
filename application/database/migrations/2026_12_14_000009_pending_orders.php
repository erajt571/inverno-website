<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // No live terms are seeded. A trusted policy and zone classification are prerequisites.
        Schema::create('order_policy', function (Blueprint $t) {
            $t->unsignedTinyInteger('id')->primary();
            $t->unsignedInteger('version');
            $t->text('terms');
            $t->bigInteger('inside')->default(8000);
            $t->bigInteger('outside')->default(12000);
        });
        DB::statement('ALTER TABLE order_policy ADD CHECK (id = 1 AND version > 0 AND CHAR_LENGTH(TRIM(terms)) > 0
            AND inside >= 0 AND outside >= 0 AND MOD(inside,100) = 0 AND MOD(outside,100) = 0)');

        Schema::create('orders', function (Blueprint $t) {
            $t->id();
            $t->char('reference', 32)->unique();
            $t->string('source', 16);
            $t->string('status', 16);
            $t->unsignedInteger('revision');
            $t->char('duplicate_key', 64);
            $t->boolean('possible_duplicate');
            $t->timestamp('created_at', 6)->useCurrent();
            $t->index(['duplicate_key', 'status', 'created_at']);
            $t->index(['status', 'created_at']);
        });
        DB::statement("ALTER TABLE orders ADD CHECK (source IN ('website','instagram') AND revision > 0)");

        Schema::create('order_revisions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('order_id')->constrained()->restrictOnDelete();
            $t->unsignedInteger('revision');
            $t->unique(['order_id', 'revision']);
            $t->char('operation_id', 64)->unique();
            $t->foreign('operation_id')->references('id')->on('operations')->restrictOnDelete();
            $t->char('fingerprint', 64);
            $t->unsignedInteger('policy_version');
            $t->text('terms');
            $t->string('pricing_version', 32);
            $t->text('contact');
            $t->char('phone_index', 64)->index();
            $t->string('zone', 16);
            $t->boolean('delivery_agreed');
            foreach (['subtotal', 'fee_min', 'fee_max', 'total_min', 'total_max'] as $amount) {
                $t->bigInteger($amount);
            }
            $t->timestamp('agreed_at', 6)->useCurrent();
        });
        DB::statement("ALTER TABLE order_revisions ADD CHECK (revision > 0 AND policy_version > 0
            AND subtotal > 0 AND fee_min >= 0 AND fee_max >= fee_min
            AND MOD(subtotal,100) = 0 AND MOD(fee_min,100) = 0 AND MOD(fee_max,100) = 0
            AND total_min = subtotal + fee_min AND total_max = subtotal + fee_max
            AND ((zone = 'unknown' AND delivery_agreed = 0)
              OR (zone IN ('inside','outside') AND delivery_agreed = 1 AND fee_min = fee_max)))");

        Schema::create('order_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('revision_id')->constrained('order_revisions')->restrictOnDelete();
            $t->foreignId('sku_id')->constrained('skus')->restrictOnDelete();
            $t->foreignId('edition_id')->constrained('editions')->restrictOnDelete();
            $t->unique(['revision_id', 'sku_id']);
            $t->string('name', 100);
            $t->string('kind', 8);
            $t->string('colour', 40)->nullable();
            $t->string('size', 24)->nullable();
            $t->unsignedInteger('quantity');
            $t->bigInteger('unit_price');
            $t->bigInteger('line_total');
        });
        DB::statement('ALTER TABLE order_lines ADD CHECK (quantity > 0 AND unit_price > 0
            AND MOD(unit_price,100) = 0 AND line_total = unit_price * quantity)');

        Schema::create('guest_credentials', function (Blueprint $t) {
            $t->foreignId('order_id')->primary()->constrained()->restrictOnDelete();
            $t->unsignedInteger('epoch');
            $t->char('verifier', 64)->unique();
            $t->text('sealed');
        });

        foreach (['order_revisions', 'order_lines'] as $table) {
            foreach (['UPDATE', 'DELETE'] as $verb) {
                DB::unprepared("CREATE TRIGGER {$table}_no_{$verb} BEFORE {$verb} ON {$table}
                    FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Order snapshots are immutable'");
            }
        }
        DB::unprepared("CREATE TRIGGER orders_identity BEFORE UPDATE ON orders FOR EACH ROW
            BEGIN
                IF BINARY NEW.reference <> BINARY OLD.reference OR BINARY NEW.source <> BINARY OLD.source
                   OR NEW.created_at <> OLD.created_at THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Order identity is immutable';
                END IF;
            END");
    }

    public function down(): void
    {
        if (DB::table('orders')->exists() || DB::table('order_policy')->exists()) {
            throw new RuntimeException('Refusing to discard orders or pricing policy.');
        }
        foreach (['guest_credentials', 'order_lines', 'order_revisions', 'orders', 'order_policy'] as $table) {
            Schema::drop($table);
        }
    }
};
