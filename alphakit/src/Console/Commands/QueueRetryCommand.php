<?php

declare(strict_types=1);

namespace AlphaKit\Console\Commands;

use AlphaKit\Console\Command;
use AlphaKit\Database\Connection;

/**
 * 重试失败任务: php bin/alphakit queue:retry [--all] [id]
 * 把 failed_jobs 中的任务重新放回默认队列
 */
class QueueRetryCommand extends Command
{
    protected string $signature = 'queue:retry {id? : 失败任务 ID} {--all : 重试全部失败任务}';
    protected string $description = '重试失败任务(重新入队)';

    protected function handle(): ?int
    {
        $conn = app(Connection::class);
        if (!$conn->tableExists('failed_jobs')) {
            $this->info('没有失败任务');
            return self::SUCCESS;
        }

        $t = $conn->wrap('failed_jobs');
        [$idCol, $queueCol, $payloadCol] = array_map([$conn, 'wrap'], ['id', 'queue', 'payload']);

        if ($this->option('all')) {
            $rows = $conn->select("SELECT {$idCol}, {$queueCol}, {$payloadCol} FROM {$t}");
        } elseif (($id = $this->argument('id')) !== null) {
            $rows = $conn->select("SELECT {$idCol}, {$queueCol}, {$payloadCol} FROM {$t} WHERE {$idCol} = ?", [(int)$id]);
        } else {
            $this->warn('请指定任务 ID 或使用 --all');
            return self::FAILURE;
        }

        if ($rows === []) {
            $this->info('没有匹配的失败任务');
            return self::SUCCESS;
        }

        foreach ($rows as $row) {
            // 回到默认队列立即执行,并从失败表移除
            $conn->insert('jobs', [
                'queue' => 'default',
                'payload' => (string)$row['payload'],
                'attempts' => 0,
                'reserved_at' => null,
                'available_at' => date('Y-m-d H:i:s'),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            $conn->delete('failed_jobs', $conn->wrap('id') . ' = ?', [$row['id']]);
            $this->info("已重新入队: #{$row['id']}");
        }

        $this->info('共重试 ' . count($rows) . ' 个任务');
        return self::SUCCESS;
    }
}
