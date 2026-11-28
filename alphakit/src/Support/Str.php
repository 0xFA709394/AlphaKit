<?php

declare(strict_types=1);

namespace AlphaKit\Support;

/**
 * 字符串工具类
 */
final class Str
{
    /** 随机字母数字串 */
    public static function random(int $length = 16): string
    {
        $pool = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $max = strlen($pool) - 1;
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $pool[random_int(0, $max)];
        }
        return $out;
    }

    /** UUID v4 */
    public static function uuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        $hex = bin2hex($data);
        return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20, 12));
    }

    /** URL 友好 slug:非字母数字转连字符;无可用字符时回退短随机串 */
    public static function slug(string $title): string
    {
        $slug = strtolower(trim($title));
        $slug = (string)preg_replace('/[^a-z0-9]+/', '-', $slug);
        $slug = trim($slug, '-');
        return $slug !== '' ? $slug : 'slug-' . substr(bin2hex(random_bytes(4)), 0, 6);
    }

    /** 蛇形命名 */
    public static function snake(string $value): string
    {
        return strtolower((string)preg_replace('/(?<!^)[A-Z]/', '_$0', $value));
    }

    /** 小驼峰命名 */
    public static function camel(string $value): string
    {
        $words = explode('_', strtolower(str_replace(['-', ' '], '_', trim($value))));
        $first = array_shift($words);
        return $first . implode('', array_map('ucfirst', $words));
    }

    /** 大驼峰命名 */
    public static function studly(string $value): string
    {
        return ucfirst(str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $value))));
    }

    /** 截断(超长追加省略号) */
    public static function limit(string $value, int $limit = 100, string $end = '…'): string
    {
        return mb_strlen($value) <= $limit ? $value : mb_substr($value, 0, $limit) . $end;
    }

    public static function startsWith(string $haystack, string $needle): bool
    {
        return $needle !== '' && str_starts_with($haystack, $needle);
    }

    public static function endsWith(string $haystack, string $needle): bool
    {
        return $needle !== '' && str_ends_with($haystack, $needle);
    }
}
