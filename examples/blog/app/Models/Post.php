<?php

declare(strict_types=1);

namespace App\Models;

use AlphaKit\Database\Model;

final class Post extends Model
{
    protected string $table = 'posts';
    protected array $casts = ['published' => 'bool', 'views' => 'int'];

    /** ★ 软删除:开启后 delete() 写 deleted_at,默认查询排除已删行 */
    protected bool $softDeletes = true;

    /** ★ 关联预载入定义(配合 Post::with('comments','author') 消除 N+1) */
    protected array $eager = [
        'comments' => ['hasMany', Comment::class],
        'author' => ['belongsTo', User::class, 'user_id'],
    ];

    public function comments(): array
    {
        return $this->hasMany(Comment::class);
    }

    public function author(): ?User
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** 评论数聚合(QueryBuilder::count 演示) */
    public function commentCount(): int
    {
        return \AlphaKit\Database\QueryBuilder::table('comments')->where('post_id', '=', $this->id)->count();
    }
}
