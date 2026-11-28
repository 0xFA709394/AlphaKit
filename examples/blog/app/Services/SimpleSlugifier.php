<?php

declare(strict_types=1);

namespace App\Services;

use AlphaKit\Support\Str;
use App\Contracts\SlugifierInterface;

final class SimpleSlugifier implements SlugifierInterface
{
    public function make(string $title): string
    {
        // ASCII 标题用框架 Str::slug;纯中文等无可用字符时回退保留 CJK 的蛇形串
        $slug = Str::slug($title);
        if (!str_starts_with($slug, 'slug-')) {
            return $slug;
        }
        $cjk = trim((string)preg_replace('/[^a-z0-9\x{4e00}-\x{9fa5}]+/u', '-', strtolower($title)), '-');
        return $cjk !== '' ? $cjk : $slug;
    }
}
