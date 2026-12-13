<?php

namespace Tests;

use PDO;
use PHPUnit\Framework\TestCase;

final class EngineTest extends TestCase
{
    public function test_pinned_innodb_rolls_back(): void
    {
        $db = new PDO('mysql:host=sql;dbname=inverno_testing', 'fixture', (string) getenv('DB_PASSWORD'));
        self::assertStringStartsWith('11.4.14-MariaDB', (string) $db->getAttribute(PDO::ATTR_SERVER_VERSION));
        $db->exec('CREATE TEMPORARY TABLE probe (id BIGINT PRIMARY KEY) ENGINE=InnoDB');
        $db->beginTransaction();
        $db->exec('INSERT INTO probe VALUES (1)');
        $db->rollBack();
        self::assertSame(0, (int) $db->query('SELECT COUNT(*) FROM probe')->fetchColumn());
    }

    public function test_independent_sql_connection_cannot_take_the_same_row_lock(): void
    {
        $db = new PDO('mysql:host=sql;dbname=inverno_testing', 'fixture', (string) getenv('DB_PASSWORD'));
        $peer = new PDO('mysql:host=sql;dbname=inverno_testing', 'fixture', (string) getenv('DB_PASSWORD'));
        $id = bin2hex(random_bytes(32));
        $db->prepare("INSERT INTO operations (id, request_digest, action) VALUES (?, ?, 'test.lock')")->execute([$id, $id]);
        $query = 'SELECT id FROM operations WHERE id = ? FOR UPDATE NOWAIT';
        $db->beginTransaction();
        $db->prepare($query)->execute([$id]);
        $peer->beginTransaction();
        $lock = $peer->prepare($query);
        try {
            $lock->execute([$id]);
            self::fail('Competing lock should have failed.');
        } catch (\PDOException $error) {
            self::assertSame(1205, $error->errorInfo[1]);
        } finally {
            $db->rollBack();
        }
        $lock->execute([$id]);
        self::assertSame($id, $lock->fetchColumn());
        $peer->rollBack();
        $db->prepare('DELETE FROM operations WHERE id = ?')->execute([$id]);
    }
}
