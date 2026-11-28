<?php

declare(strict_types=1);

use AlphaKit\Database\Connection;
use AlphaKit\Database\Migration;

/**
 * posts 表启用软删除(ALTER ADD COLUMN 在 sqlite/mysql 语法一致)
 */
final class PostsSoftDeletes extends Migration
{
    public function up(): void
    {
        $conn = app(Connection::class);
        $conn->execute('ALTER TABLE ' . $conn->wrap('posts') . ' ADD COLUMN ' . $conn->wrap('deleted_at') . ' TEXT NULL');
    }

    public function down(): void
    {
        $conn = app(Connection::class);
        $driver = $conn->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            // sqlite 3.35 起支持 DROP COLUMN
            if (version_compare((string)$conn->scalar('SELECT sqlite_version()'), '3.35', '>=')) {
                $conn->execute('ALTER TABLE ' . $conn->wrap('posts') . ' DROP COLUMN ' . $conn->wrap('deleted_at'));
            }
            return;
        }
        $conn->execute('ALTER TABLE ' . $conn->wrap('posts') . ' DROP COLUMN ' . $conn->wrap('deleted_at'));
    }
}
