<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Offline only. Check the P3B shape before MariaDB commits any DDL.
        if (DB::selectOne("SELECT o.id FROM orders o LEFT JOIN order_revisions r ON r.order_id=o.id
            WHERE o.status <> 'pending' OR o.revision <> 1 OR r.id IS NULL OR r.revision <> 1
              OR r.subtotal <> COALESCE((SELECT SUM(line_total) FROM order_lines WHERE revision_id=r.id),0) LIMIT 1")
            || DB::selectOne('SELECT l.id FROM order_lines l JOIN skus s ON s.id=l.sku_id
                JOIN editions e ON e.id=l.edition_id WHERE e.product_id <> s.product_id OR e.price <> l.unit_price LIMIT 1')) {
            throw new RuntimeException('Reconcile existing pending orders before migration.');
        }

        Schema::create('order_seals', function (Blueprint $t) {
            $t->unsignedBigInteger('order_id');
            $t->unsignedInteger('revision');
            $t->unsignedInteger('line_count');
            $t->primary(['order_id', 'revision']);
            $t->foreign(['order_id', 'revision'])->references(['order_id', 'revision'])->on('order_revisions')->restrictOnDelete();
        });
        // Backfill the preflighted rows before installing the lock-taking triggers.
        DB::statement('INSERT INTO order_seals SELECT r.order_id,r.revision,COUNT(*) FROM order_revisions r
            JOIN order_lines l ON l.revision_id=r.id GROUP BY r.order_id,r.revision');
        // Both insert paths serialize on the revision, including a previously empty line set.
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER seal_check BEFORE INSERT ON order_seals FOR EACH ROW
            BEGIN
                DECLARE rid BIGINT UNSIGNED;
                DECLARE amount BIGINT;
                DECLARE n, bad INT;
                DECLARE total DECIMAL(32,0);
                SELECT id,subtotal INTO rid,amount FROM order_revisions
                  WHERE order_id=NEW.order_id AND revision=NEW.revision FOR UPDATE;
                SELECT COUNT(*), SUM(l.line_total), SUM(s.product_id<>e.product_id OR l.unit_price<>e.price)
                  INTO n,total,bad FROM order_lines l JOIN skus s ON s.id=l.sku_id JOIN editions e ON e.id=l.edition_id
                  WHERE l.revision_id=rid FOR UPDATE;
                IF n=0 OR n<>NEW.line_count OR total<>amount OR bad<>0 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid order snapshot';
                END IF;
            END
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER lines_open BEFORE INSERT ON order_lines FOR EACH ROW
            BEGIN
                DECLARE oid BIGINT UNSIGNED;
                DECLARE rev INT UNSIGNED;
                DECLARE sealed INT;
                SELECT order_id,revision INTO oid,rev FROM order_revisions WHERE id=NEW.revision_id FOR UPDATE;
                SELECT COUNT(*) INTO sealed FROM order_seals WHERE order_id=oid AND revision=rev FOR UPDATE;
                IF sealed<>0 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Order revision already sealed';
                END IF;
            END
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE orders
                MODIFY revision INT UNSIGNED NULL,
                ADD version INT UNSIGNED NOT NULL DEFAULT 1,
                ADD payment_state VARCHAR(24) NOT NULL DEFAULT 'none',
                ADD CONSTRAINT current_snapshot FOREIGN KEY (id,revision) REFERENCES order_seals(order_id,revision),
                ADD CONSTRAINT valid_order CHECK (version > 0 AND
                    ((status='building' AND revision IS NULL) OR
                    (status IN ('pending','confirmed','packed','cancelled','dispatched') AND revision IS NOT NULL)))
            SQL);
        DB::unprepared("CREATE TRIGGER new_order BEFORE INSERT ON orders FOR EACH ROW
            BEGIN IF NEW.status <> 'building' OR NEW.version <> 1 OR NEW.revision IS NOT NULL THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Order must start without a pointer';
            END IF; END");
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER order_step BEFORE UPDATE ON orders FOR EACH ROW
            BEGIN
                IF NOT (
                    (OLD.status='building' AND NEW.status='pending' AND NEW.revision=1 AND NEW.version=1)
                    OR (NEW.version=OLD.version+1 AND (
                        (NEW.revision=OLD.revision+1 AND
                            ((OLD.status='pending' AND NEW.status='pending') OR
                             (OLD.status IN ('confirmed','packed') AND NEW.status='confirmed')))
                        OR (NEW.revision=OLD.revision AND (
                            (OLD.status='pending' AND NEW.status IN ('confirmed','cancelled')) OR
                            (OLD.status='confirmed' AND NEW.status IN ('packed','cancelled')) OR
                            (OLD.status='packed' AND NEW.status IN ('dispatched','cancelled')) OR
                            (OLD.status='dispatched' AND NEW.status='dispatched')))
                    ))
                ) OR NEW.revision IS NULL THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid order transition';
                END IF;
            END
            SQL);

        // Additional units of a SKU may be agreed at a different edition's price.
        DB::statement('ALTER TABLE order_lines ADD UNIQUE KEY line_edition (revision_id,sku_id,edition_id),
            DROP INDEX order_lines_revision_id_sku_id_unique');
        Schema::create('reservations', function (Blueprint $t) {
            $t->foreignId('sku_id')->constrained('skus')->restrictOnDelete();
            $t->unsignedBigInteger('order_id');
            $t->unsignedInteger('revision');
            $t->unsignedInteger('quantity');
            $t->primary(['sku_id', 'order_id']);
            $t->foreign(['order_id', 'revision'])->references(['order_id', 'revision'])->on('order_seals')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE reservations ADD CHECK (quantity>0)');
        Schema::create('order_events', function (Blueprint $t) {
            $t->unsignedBigInteger('order_id');
            $t->unsignedInteger('revision');
            $t->unsignedInteger('version');
            $t->primary(['order_id', 'version']);
            $t->foreign(['order_id', 'revision'])->references(['order_id', 'revision'])->on('order_seals')->restrictOnDelete();
            $t->char('operation_id', 64)->unique();
            $t->foreign('operation_id')->references('id')->on('operations')->restrictOnDelete();
            $t->string('actor', 32);
            $t->unsignedBigInteger('epoch');
            $t->string('action', 24);
            $t->string('previous', 16);
            $t->string('status', 16);
            $t->text('tracking')->nullable();
            $t->timestamp('created_at', 6)->useCurrent();
        });
        // Each parcel is one full handover. Its immutable lines are the sealed revision's
        // exact lines, never a join through the mutable current order pointer.
        Schema::create('parcels', function (Blueprint $t) {
            $t->unsignedBigInteger('order_id')->primary();
            $t->unsignedInteger('revision');
            $t->foreign(['order_id', 'revision'])->references(['order_id', 'revision'])->on('order_seals')->restrictOnDelete();
            $t->char('operation_id', 64)->unique();
            $t->foreign('operation_id')->references('operation_id')->on('order_events')->restrictOnDelete();
            $t->bigInteger('cod');
            $t->text('exception')->nullable();
            $t->timestamp('handed_over_at', 6)->useCurrent();
        });
        DB::statement('ALTER TABLE parcels ADD CHECK (cod>=0)');
        foreach (['order_seals', 'order_events', 'parcels'] as $table) {
            foreach (['UPDATE', 'DELETE'] as $verb) {
                DB::unprepared("CREATE TRIGGER {$table}_no_{$verb} BEFORE {$verb} ON {$table}
                    FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Immutable order history'");
            }
        }

        DB::statement("ALTER TABLE stock_events ADD UNIQUE KEY operation_sku (operation_id,sku_id),
            DROP INDEX stock_events_operation_id_unique, DROP CONSTRAINT stock_transition,
            ADD CONSTRAINT stock_movement CHECK (
                (revision=1 AND action='initialize' AND previous IS NULL) OR
                (revision>1 AND previous IS NOT NULL AND (action='correct' OR
                 (action='restock' AND physical>previous) OR (action='dispatch' AND physical<previous))))");
    }

    public function down(): void
    {
        if (DB::table('orders')->exists() || DB::table('stock_events')->where('action', 'dispatch')->exists()) {
            throw new RuntimeException('Refusing to discard order history.');
        }
        DB::statement("ALTER TABLE stock_events ADD UNIQUE KEY stock_events_operation_id_unique (operation_id),
            DROP INDEX operation_sku, DROP CONSTRAINT stock_movement,
            ADD CONSTRAINT stock_transition CHECK (
                (revision=1 AND action='initialize' AND previous IS NULL) OR
                (revision>1 AND previous IS NOT NULL AND (action='correct' OR (action='restock' AND physical>previous))))");
        Schema::drop('parcels');
        Schema::drop('order_events');
        Schema::drop('reservations');
        foreach (['order_step', 'new_order', 'lines_open'] as $trigger) {
            DB::unprepared("DROP TRIGGER {$trigger}");
        }
        DB::statement('ALTER TABLE order_lines ADD UNIQUE KEY order_lines_revision_id_sku_id_unique (revision_id,sku_id),
            DROP INDEX line_edition');
        DB::statement('ALTER TABLE orders DROP FOREIGN KEY current_snapshot, DROP CONSTRAINT valid_order,
            DROP COLUMN version, DROP COLUMN payment_state, MODIFY revision INT UNSIGNED NOT NULL');
        Schema::drop('order_seals');
    }
};
