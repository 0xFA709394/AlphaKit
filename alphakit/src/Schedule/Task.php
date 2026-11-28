<?php

declare(strict_types=1);

namespace AlphaKit\Schedule;

/**
 * 调度任务:闭包或 CLI 命令 + 时间表达式
 */
class Task
{
    protected CronExpression $cron;

    protected string $taskName = '';

    /** 是否启用互斥锁(上一实例未完成时跳过本次) */
    protected bool $withoutOverlapping = false;

    /** 互斥锁过期分钟数(实例崩溃后自动释放) */
    protected int $overlapLockMinutes = 15;

    public function __construct(protected string $type, protected mixed $payload)
    {
        $this->cron = new CronExpression('* * * * *');
    }

    /** 互斥锁:上一实例未完成时跳过本次执行(cron 频率高于任务耗时时必备) */
    public function withoutOverlapping(int $lockMinutes = 15): self
    {
        $this->withoutOverlapping = true;
        $this->overlapLockMinutes = max(1, $lockMinutes);
        return $this;
    }

    public function cron(string $expression): self
    {
        $this->cron = new CronExpression($expression);
        return $this;
    }

    public function everyMinute(): self
    {
        return $this->cron('* * * * *');
    }

    public function everyTwoMinutes(): self
    {
        return $this->cron('*/2 * * * *');
    }

    public function everyFiveMinutes(): self
    {
        return $this->cron('*/5 * * * *');
    }

    public function everyTenMinutes(): self
    {
        return $this->cron('*/10 * * * *');
    }

    public function everyFifteenMinutes(): self
    {
        return $this->cron('*/15 * * * *');
    }

    public function everyThirtyMinutes(): self
    {
        return $this->cron('*/30 * * * *');
    }

    public function hourly(): self
    {
        return $this->cron('0 * * * *');
    }

    public function hourlyAt(int $minute): self
    {
        return $this->cron($minute . ' * * * *');
    }

    public function daily(): self
    {
        return $this->cron('0 0 * * *');
    }

    /** 每天 hh:mm */
    public function dailyAt(string $time): self
    {
        [$h, $m] = array_pad(explode(':', $time), 2, '0');
        return $this->cron(trim($m) . ' ' . trim($h) . ' * * *');
    }

    public function weekly(): self
    {
        return $this->cron('0 0 * * 0');
    }

    public function monthly(): self
    {
        return $this->cron('0 0 1 * *');
    }

    /** 每周几 hh:mm(0=周日) */
    public function weeklyOn(int $weekday, string $time = '00:00'): self
    {
        [$h, $m] = array_pad(explode(':', $time), 2, '0');
        return $this->cron(trim($m) . ' ' . trim($h) . ' * * ' . $weekday);
    }

    public function name(string $name): self
    {
        $this->taskName = $name;
        return $this;
    }

    public function isDue(int $timestamp): bool
    {
        return $this->cron->isDue($timestamp);
    }

    /** 执行任务 */
    public function execute(): bool
    {
        if ($this->withoutOverlapping && !$this->acquireLock()) {
            logger('schedule')->info('上一实例未完成,跳过: ' . $this->label());
            return true; // 跳过不算失败
        }

        try {
            $ok = $this->runPayload();
            return $ok;
        } catch (\Throwable $e) {
            logger('schedule')->error('调度任务失败: ' . $this->label(), ['error' => $e->getMessage()]);
            return false;
        } finally {
            if ($this->withoutOverlapping) {
                $this->releaseLock();
            }
        }
    }

    protected function runPayload(): bool
    {
        if ($this->type === 'closure') {
            ($this->payload)();
            return true;
        }
        // 兼容主框架 bin/alphakit 与示例项目 bin/console 两种入口
        $console = is_file(base_path('bin/alphakit')) ? base_path('bin/alphakit') : base_path('bin/console');
        $php = PHP_BINARY;
        $exit = null;
        passthru(
            sprintf('%s %s %s 2>&1', escapeshellarg($php), escapeshellarg($console), escapeshellcmd($this->payload)),
            $exit
        );
        return $exit === 0;
    }

    protected function lockKey(): string
    {
        return 'schedule:overlap:' . sha1($this->label());
    }

    /** 基于缓存计数的锁:increment==1 抢到;存在但超时(崩溃残留)强制接管 */
    protected function acquireLock(): bool
    {
        $cache = cache_store();
        if ($cache->has($this->lockKey())) {
            $ts = (int)($cache->get($this->lockKey() . ':ts') ?? 0);
            if (time() - $ts < $this->overlapLockMinutes * 60) {
                return false;
            }
            $cache->delete($this->lockKey()); // 过期锁强制释放
        }
        $cache->set($this->lockKey(), 1, $this->overlapLockMinutes * 60 + 60);
        $cache->set($this->lockKey() . ':ts', time(), $this->overlapLockMinutes * 60 + 60);
        return true;
    }

    protected function releaseLock(): void
    {
        $cache = cache_store();
        $cache->delete($this->lockKey());
        $cache->delete($this->lockKey() . ':ts');
    }

    public function label(): string
    {
        return $this->taskName !== ''
            ? $this->taskName
            : ($this->type === 'command' ? 'command: ' . $this->payload : 'closure #' . spl_object_id($this));
    }

    public function expression(): string
    {
        return $this->cron->expression();
    }

    public function type(): string
    {
        return $this->type;
    }

    public function payload(): mixed
    {
        return $this->payload;
    }
}
