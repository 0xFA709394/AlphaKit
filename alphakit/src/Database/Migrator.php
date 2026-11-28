<?php

declare(strict_types=1);

namespace AlphaKit\Database;

/**
 * 迁移执行器
 * - 扫描 database/migrations 下文件(按文件名排序执行)
 * - migrations 表记录已执行批次
 * - migrate / rollback / status
 */
class Migrator
{
    public function __construct(protected Connection $connection)
    {
        $this->ensureMigrationsTable();
    }

    protected function ensureMigrationsTable(): void
    {
        if (!$this->connection->tableExists('migrations')) {
            // 列名必须按方言转义:MySQL 默认模式下双引号是字符串字面量,建表会语法错误
            $driver = $this->connection->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME);
            $id = $driver === 'mysql' ? '`id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY' : '"id" INTEGER PRIMARY KEY AUTOINCREMENT';
            $migration = $this->connection->wrap('migration');
            $batch = $this->connection->wrap('batch');
            $this->connection->execute("CREATE TABLE {$this->connection->wrap('migrations')} ({$id}, {$migration} TEXT NOT NULL, {$batch} INT NOT NULL)");
        }
    }

    /** @return array<string> 迁移文件绝对路径 */
    public function migrationFiles(): array
    {
        $dir = config('database.migrations_path', database_path('migrations'));
        if (!is_dir($dir)) {
            return [];
        }
        $files = glob(rtrim($dir, '/') . '/*.php') ?: [];
        sort($files);
        return $files;
    }

    /** 已执行的迁移名 */
    public function ran(): array
    {
        $t = $this->connection->wrap('migrations');
        $migration = $this->connection->wrap('migration');
        $batch = $this->connection->wrap('batch');
        return array_column($this->connection->select("SELECT {$migration} FROM {$t} ORDER BY {$batch}, {$migration}"), 'migration');
    }

    /** 执行未运行的迁移,返回执行列表 */
    public function migrate(): array
    {
        $ran = $this->ran();
        $t = $this->connection->wrap('migrations');
        $batch = $this->connection->wrap('batch');
        $nextBatch = (int)$this->connection->scalar("SELECT COALESCE(MAX({$batch}), 0) FROM {$t}") + 1;

        $executed = [];
        foreach ($this->migrationFiles() as $file) {
            $name = basename($file, '.php');
            if (in_array($name, $ran, true)) {
                continue;
            }

            $migration = $this->resolve($file, $name);
            $this->runOnOwnedConnection(fn () => $migration->up());
            $this->connection->insert('migrations', ['migration' => $name, 'batch' => $nextBatch]);
            $executed[] = $name;
        }
        return $executed;
    }

    /** 回滚最后一批,返回回滚列表 */
    public function rollback(): array
    {
        $t = $this->connection->wrap('migrations');
        $batch = $this->connection->wrap('batch');
        $migration = $this->connection->wrap('migration');
        $lastBatch = (int)$this->connection->scalar("SELECT MAX({$batch}) FROM {$t}");
        if ($lastBatch < 1) {
            return [];
        }

        $names = array_column(
            $this->connection->select("SELECT {$migration} FROM {$t} WHERE {$batch} = ? ORDER BY {$migration} DESC", [$lastBatch]),
            'migration'
        );

        $rolled = [];
        foreach (array_reverse($names) as $name) {
            $file = $this->findFile($name);
            if ($file === null) {
                continue;
            }
            // down() 失败不阻断整批展开:仍删除记账行,保证状态可收敛
            try {
                $migration = $this->resolve($file, $name);
                $this->runOnOwnedConnection(function () use ($migration) {
                    $migration->down();
                });
                $rolled[] = $name;
            } catch (\Throwable $e) {
                logger('migrate')->error('迁移回滚失败(继续): ' . $name, ['error' => $e->getMessage()]);
            }
            $this->connection->delete('migrations', $this->connection->wrap('migration') . ' = ?', [$name]);
        }
        return $rolled;
    }

    /** 重置全部 */
    public function reset(): array
    {
        $all = [];
        while (true) {
            $batch = $this->rollback();
            if ($batch === []) {
                break;
            }
            $all = array_merge($all, $batch);
        }
        return $all;
    }

    /** 状态表 [name => ran?] */
    public function status(): array
    {
        $ran = $this->ran();
        $status = [];
        foreach ($this->migrationFiles() as $file) {
            $name = basename($file, '.php');
            $status[$name] = in_array($name, $ran, true);
        }
        return $status;
    }

    /**
     * 从迁移文件解析 Migration 实例:
     * 1. 推导类名并预检冲突(类重复声明 fatal 不可捕获,必须 require 前拦截)
     * 2. require 文件:return 实例则直接使用,否则实例化推导类
     * 3. 归属校验:推导类必须由当前文件定义,防止执行错误迁移
     */
    protected function resolve(string $file, string $name): Migration
    {
        // 剥离日期前缀:兼容 20261122_140102_ / 2024_01_01_000001_ 等任意"纯数字段_"序列
        $base = $name;
        while (preg_match('/^\d+_/', $base)) {
            $base = substr($base, (int)strpos($base, '_') + 1);
        }
        $class = str_replace('_', '', ucwords($base, '_'));

        // 类已加载:必须由同一文件定义。
        // 同进程先 migrate 后 rollback 的正常复用 → 直接实例化;
        // 定义于其他文件 = 两个迁移文件同名类冲突(require 会触发不可捕获的 fatal,必须提前拦截)
        if (class_exists($class, false)) {
            $definedIn = (string)(new \ReflectionClass($class))->getFileName();
            if (realpath($definedIn) !== realpath($file)) {
                throw new \RuntimeException(
                    "迁移类名冲突: [$class] 已由 [" . basename($definedIn) . "] 定义,请重命名 [$name] 中的迁移类"
                );
            }
            return new $class();
        }

        $result = require $file;

        // 风格一:文件直接 return Migration 实例
        if ($result instanceof Migration) {
            return $result;
        }

        // 风格二:由文件名推导类名实例化
        if (!class_exists($class, false)) {
            throw new \RuntimeException("迁移文件 [$name] 未找到可实例化的迁移类 [$class]");
        }

        // 类必须由当前文件定义,防止执行到其他文件的同名迁移
        $definedIn = (string)(new \ReflectionClass($class))->getFileName();
        if (realpath($definedIn) !== realpath($file)) {
            throw new \RuntimeException("迁移类名冲突: [$class] 已由 [" . basename($definedIn) . "] 定义,请重命名 [$name] 中的类");
        }

        return new $class();
    }

    /**
     * 在 Migrator 所属连接上执行迁移体:
     * Schema/Blueprint/Model 均走全局容器连接 —— 临时重绑保证迁移内的
     * DDL/数据操作与 migrations 记账表落在同一连接,注入自定义连接时
     * 不再出现"记账在 A、建表在 B"的静默分离
     */
    protected function runOnOwnedConnection(callable $fn): void
    {
        if (app(Connection::class) === $this->connection) {
            $fn();
            return;
        }
        $global = app(Connection::class);
        app()->instance(Connection::class, $this->connection);
        try {
            $fn();
        } finally {
            app()->instance(Connection::class, $global);
        }
    }

    protected function findFile(string $name): ?string
    {
        foreach ($this->migrationFiles() as $file) {
            if (basename($file, '.php') === $name) {
                return $file;
            }
        }
        return null;
    }
}
