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
}
