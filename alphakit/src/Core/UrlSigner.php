<?php

declare(strict_types=1);

namespace AlphaKit\Core;

/**
 * 签名 URL:为限时/防篡改链接(导出、验证邮件等)生成并校验签名
 *
 *   $signed = UrlSigner::sign('/posts/1/export', 300);
 *   // -> /posts/1/export?expires=17xxx&signature=abcdef...
 *   UrlSigner::validate('/posts/1/export', $expires, $signature); // 过期/篡改均 false
 */
final class UrlSigner
{
    public static function sign(string $path, ?int $expiresIn = null): string
    {
        $expires = $expiresIn === null ? 0 : time() + $expiresIn;
        $signature = self::signature($path, $expires);
        $separator = str_contains($path, '?') ? '&' : '?';
        return $path . $separator . 'expires=' . $expires . '&signature=' . $signature;
    }

    /** 校验:路径必须一致、未过期、签名匹配 */
    public static function validate(string $path, ?string $expires, ?string $signature): bool
    {
        if ($expires === null || $signature === null || $expires === '') {
            return false;
        }
        if ((int)$expires !== 0 && (int)$expires < time()) {
            return false;
        }
        return hash_equals(self::signature($path, (int)$expires), $signature);
    }

    /** 从当前请求查询串提取并校验(query 数组) */
    public static function validateQuery(string $path, array $query): bool
    {
        return self::validate($path, isset($query['expires']) ? (string)$query['expires'] : null, $query['signature'] ?? null);
    }

    protected static function signature(string $path, int $expires): string
    {
        $secret = (string)config('auth.jwt.secret', env('JWT_SECRET', 'alphakit'));
        return hash_hmac('sha256', $path . '|' . $expires, $secret);
    }
}
