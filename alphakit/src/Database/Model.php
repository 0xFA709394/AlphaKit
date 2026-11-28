<?php

declare(strict_types=1);

namespace AlphaKit\Database;

/**
 * Active Record 模型基类
 *
 * class User extends \AlphaKit\Database\Model {
 *     protected string $table = 'users';
 *     protected array $hidden = ['password'];
 *     protected array $casts = ['is_admin' => 'bool'];
 * }
 *
 * User::find(1); User::where('name', 'ak')->first();
 * $u = new User(['name' => 'ak']); $u->save(); $u->delete();
 * $u->tasks  // hasMany
 */
abstract class Model implements \JsonSerializable
{
    /** 表名,未指定时根据类名蛇形复数推断 */
    protected string $table = '';
    /** 主键字段 */
    protected string $primaryKey = 'id';
    /** 序列化时隐藏的字段 */
    protected array $hidden = [];
    /** 类型转换: ['age' => 'int', 'tags' => 'json', 'created_at' => 'datetime'] */
    protected array $casts = [];
    /** 是否维护 created_at / updated_at */
    protected bool $timestamps = true;

    /**
     * 是否软删除:声明 true 时要求表存在 nullable 的 deleted_at 列
     * 开启后所有默认查询自动排除已删除记录(withTrashed/onlyTrashed 可绕过)
     */
    protected bool $softDeletes = false;

    /**
     * 关联预载入定义(配合 with() 消除 N+1):
     *   ['comments' => ['hasMany', Comment::class], 'author' => ['belongsTo', User::class, 'user_id']]
     * hasMany 外键默认为 本模型蛇形名_id;belongsTo 外键默认为 关联模型蛇形名_id,可用第三元素覆盖
     */
    protected array $eager = [];

    /** @var array<string, mixed> 属性 */
    protected array $attributes = [];

    /** @var array<string, mixed> 原始属性(更新检测) */
    protected array $original = [];

    /** @var array 已加载的关联 */
    protected array $relations = [];

    /** @var bool 是否已存在于数据库 */
    protected bool $exists = false;

    public function __construct(array $attributes = [])
    {
        $this->fill($attributes);
    }

    // ------------------------------------------------------------- 查询 API

    public static function query(): QueryBuilder
    {
        return static::newQueryBuilder()->from((new static())->getTable());
    }

    /** 关联预载入查询(与 where/orderBy 链式组合,消除 N+1) */
    public static function with(string ...$relations): QueryBuilder
    {
        return static::query()->with(...$relations);
    }

    /** 按主键查询 */
    public static function find($id): ?static
    {
        $model = new static();
        $row = static::query()->where($model->primaryKey, '=', $id)->first();
        if ($row === null) {
            return null;
        }
        return $row instanceof static ? $row : static::hydrate($row);
    }

    /** 按主键查询或抛 404 */
    public static function findOrFail($id): static
    {
        $model = static::find($id);
        if ($model === null) {
            throw new \AlphaKit\Core\Exception\NotFoundException(static::class . " #$id 不存在");
        }
        return $model;
    }

    /** 全部记录 */
    public static function all(): array
    {
        return array_map([static::class, 'hydrate'], static::query()->get());
    }

    public static function where(string $column, $operatorOrValue, $value = null): QueryBuilder
    {
        return static::query()->where($column, $operatorOrValue, $value);
    }

    public static function orderBy(string $column, string $direction = 'asc'): QueryBuilder
    {
        return static::query()->orderBy($column, $direction);
    }

    public static function limit(int $limit): QueryBuilder
    {
        return static::query()->limit($limit);
    }

    /** 创建并保存 */
    public static function create(array $attributes): static
    {
        $model = new static($attributes);
        $model->save();
        return $model;
    }

    public static function count(): int
    {
        return static::query()->count();
    }

    // ------------------------------------------------------------- 实例 API

    /** 批量赋值 */
    public function fill(array $attributes): static
    {
        foreach ($attributes as $key => $value) {
            $this->setAttribute($key, $value);
        }
        return $this;
    }

    public function setAttribute(string $key, $value): void
    {
        $this->attributes[$key] = $value;
    }

    public function getAttribute(string $key)
    {
        return $this->attributes[$key] ?? null;
    }

    /** 保存(INSERT 或 UPDATE) */
    public function save(): bool
    {
        $now = date('Y-m-d H:i:s');
        if ($this->timestamps) {
            if (!$this->exists) {
                $this->attributes['created_at'] = $this->attributes['created_at'] ?? $now;
            }
            $this->attributes['updated_at'] = $now;
        }

        $connection = static::connection();

        if ($this->exists) {
            // 严格比较检测脏字段(array_diff_assoc 是松散比较,'1' 与 1 会误判为相同)
            $dirty = array_filter(
                $this->attributes,
                fn ($key) => !array_key_exists($key, $this->original) || $this->original[$key] !== $this->attributes[$key],
                ARRAY_FILTER_USE_KEY
            );
            if ($dirty === []) {
                return true; // 无变更
            }
            $pk = $this->primaryKey;
            $connection->update($this->getTable(), $dirty, $connection->wrap($pk) . ' = ?', [$this->attributes[$pk]]);
        } else {
            $data = $this->attributes;
            $id = $connection->insert($this->getTable(), $data);
            if (($this->attributes[$this->primaryKey] ?? null) === null) {
                $this->attributes[$this->primaryKey] = $id;
            }
            $this->exists = true;
        }

        $this->original = $this->attributes;
        return true;
    }

    /** 删除:软删除模型写入 deleted_at,否则物理删除 */
    public function delete(): bool
    {
        if (!$this->exists) {
            return false;
        }
        if ($this->softDeletes) {
            return $this->performSoftDelete();
        }
        return $this->performHardDelete();
    }

    /** 物理删除(软删除模型的强删) */
    public function forceDelete(): bool
    {
        return $this->performHardDelete();
    }

    /** 是否已软删除 */
    public function trashed(): bool
    {
        return $this->softDeletes && ($this->attributes['deleted_at'] ?? null) !== null;
    }

    /** 恢复软删除记录 */
    public function restore(): bool
    {
        if (!$this->softDeletes || !$this->trashed()) {
            return false;
        }
        $this->attributes['deleted_at'] = null;
        if ($this->timestamps) {
            $this->attributes['updated_at'] = date('Y-m-d H:i:s');
        }
        $connection = static::connection();
        $pk = $this->primaryKey;
        $connection->update(
            $this->getTable(),
            array_intersect_key($this->attributes, array_flip(['deleted_at', 'updated_at'])),
            $connection->wrap($pk) . ' = ?',
            [$this->attributes[$pk]]
        );
        $this->original['deleted_at'] = null;
        return true;
    }

    protected function performSoftDelete(): bool
    {
        $this->attributes['deleted_at'] = date('Y-m-d H:i:s');
        if ($this->timestamps) {
            $this->attributes['updated_at'] = $this->attributes['deleted_at'];
        }
        $connection = static::connection();
        $pk = $this->primaryKey;
        $connection->update(
            $this->getTable(),
            array_intersect_key($this->attributes, array_flip(['deleted_at', 'updated_at'])),
            $connection->wrap($pk) . ' = ?',
            [$this->attributes[$pk]]
        );
        $this->original = array_merge($this->original, array_intersect_key($this->attributes, array_flip(['deleted_at', 'updated_at'])));
        return true;
    }

    protected function performHardDelete(): bool
    {
        $connection = static::connection();
        $connection->delete($this->getTable(), $connection->wrap($this->primaryKey) . ' = ?', [$this->attributes[$this->primaryKey]]);
        $this->exists = false;
        return true;
    }

    /** 更新并保存 */
    public function update(array $attributes): static
    {
        $this->fill($attributes)->save();
        return $this;
    }

    // ------------------------------------------------------------- 关联

    /** 一对多:当前模型主键 -> 外键 */
    public function hasMany(string $relatedClass, string $foreignKey = '', string $localKey = ''): array
    {
        $foreignKey = $foreignKey ?: $this->snakyClassName() . '_id';
        $localKey = $localKey ?: $this->primaryKey;
        return $relatedClass::query()->where($foreignKey, '=', $this->attributes[$localKey])->get();
    }

    /**
     * 多对一:外键 -> 关联表主键
     * 返回关联模型实例(类型由子类方法签名约束)
     */
    public function belongsTo(string $relatedClass, string $foreignKey = '', string $ownerKey = '')
    {
        $ownerKey = $ownerKey ?: 'id';
        if ($foreignKey === '') {
            $short = (new \ReflectionClass($relatedClass))->getShortName();
            $foreignKey = strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $short)) . '_id';
        }
        $row = $relatedClass::query()->where($ownerKey, '=', $this->attributes[$foreignKey] ?? null)->first();
        if ($row === null) {
            return null;
        }
        return $row instanceof $relatedClass ? $row : $relatedClass::hydrate($row);
    }

    /** 缓存式关联访问 */
    public function relation(string $name): mixed
    {
        if (!array_key_exists($name, $this->relations)) {
            $this->relations[$name] = $this->$name();
        }
        return $this->relations[$name];
    }

    /** 直接注入已加载关联(toArray 输出) */
    public function setRelation(string $name, $value): static
    {
        $this->relations[$name] = $value;
        return $this;
    }

    /**
     * 为一批模型批量预载入关联(单条 IN 查询,消除 N+1)
     * 定义见 $eager;未定义的关联名抛出异常并提示
     */
    public static function eagerLoadRelations(array $models, array $relations): void
    {
        if ($models === [] || $relations === []) {
            return;
        }
        $self = new static();
        $pk = $self->primaryKey;

        foreach ($relations as $name) {
            $def = $self->eager[$name] ?? null;
            if ($def === null) {
                throw new \RuntimeException(sprintf(
                    '关联 [%s] 未在 %s::$eager 中声明,无法预载入(示例:["%s" => ["hasMany", 关联类::class]])',
                    $name,
                    static::class,
                    $name
                ));
            }
            [$type, $related] = $def;
            $fk = $def[2] ?? null;

            if ($type === 'hasMany') {
                $foreignKey = $fk ?: $self->snakyClassName() . '_id';
                $ids = array_values(array_unique(array_filter(array_map(
                    static fn ($m) => $m->getAttribute($pk),
                    $models
                ))));
                if ($ids === []) {
                    continue;
                }
                /** @var QueryBuilder $q */
                $q = $related::query()->whereIn($foreignKey, $ids);
                if ($self->softDeletes && (new $related())->softDeletes) {
                    $q->whereNull('deleted_at');
                }
                $grouped = [];
                foreach ($q->get() as $relatedModel) {
                    $grouped[(string)$relatedModel->getAttribute($foreignKey)][] = $relatedModel;
                }
                foreach ($models as $m) {
                    $m->setRelation($name, $grouped[(string)$m->getAttribute($pk)] ?? []);
                }
            } else {
                // belongsTo
                $relatedInstance = new $related();
                $ownerKey = $relatedInstance->primaryKey;
                $ownForeignKey = $fk ?: $relatedInstance->snakyClassName() . '_id';
                $keys = array_values(array_unique(array_filter(array_map(
                    static fn ($m) => $m->getAttribute($ownForeignKey),
                    $models
                ))));
                if ($keys === []) {
                    continue;
                }
                /** @var QueryBuilder $q */
                $q = $related::query()->whereIn($ownerKey, $keys);
                if ((new $related())->softDeletes) {
                    $q->whereNull('deleted_at');
                }
                $indexed = [];
                foreach ($q->get() as $relatedModel) {
                    $indexed[(string)$relatedModel->getAttribute($ownerKey)] = $relatedModel;
                }
                foreach ($models as $m) {
                    $m->setRelation($name, $indexed[(string)$m->getAttribute($ownForeignKey)] ?? null);
                }
            }
        }
    }

    // ------------------------------------------------------------- 输出

    /** 转数组(应用 casts / hidden,递归关联) */
    public function toArray(): array
    {
        $data = $this->attributes;
        foreach ($this->hidden as $hidden) {
            unset($data[$hidden]);
        }
        foreach ($data as $key => $value) {
            if ($value instanceof self) {
                $data[$key] = $value->toArray();
            } elseif (is_array($value)) {
                $data[$key] = array_map(fn ($v) => $v instanceof self ? $v->toArray() : $v, $value);
            } else {
                $data[$key] = $this->castAttribute($key, $value);
            }
        }
        foreach ($this->relations as $name => $relation) {
            $data[$name] = is_array($relation)
                ? array_map(fn ($r) => $r instanceof self ? $r->toArray() : $r, $relation)
                : ($relation instanceof self ? $relation->toArray() : $relation);
        }
        return $data;
    }

    #[\ReturnTypeWillChange]
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    protected function castAttribute(string $key, $value)
    {
        $cast = $this->casts[$key] ?? null;
        if ($cast === null || $value === null) {
            return $value;
        }
        switch ($cast) {
            case 'int':
            case 'integer':
                return (int)$value;
            case 'float':
                return (float)$value;
            case 'bool':
            case 'boolean':
                return (bool)$value;
            case 'string':
                return (string)$value;
            case 'json':
                return is_string($value) ? json_decode($value, true) : $value;
            case 'array':
                return is_string($value) ? explode(',', $value) : $value;
            default:
                return $value;
        }
    }

    // ------------------------------------------------------------- 基础设施

    public function getTable(): string
    {
        if ($this->table !== '') {
            return $this->table;
        }
        // 类名 -> 蛇形复数: App\Models\UserTask -> user_tasks
        $short = (new \ReflectionClass($this))->getShortName();
        $snake = strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $short));
        $this->table = $snake . (str_ends_with($snake, 's') ? '' : 's');
        return $this->table;
    }

    protected function snakyClassName(): string
    {
        $short = (new \ReflectionClass($this))->getShortName();
        return strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $short));
    }

    /** 从数据库行构造模型 */
    public static function hydrate(array $row): static
    {
        $model = new static();
        $model->attributes = $row;
        $model->original = $row;
        $model->exists = true;
        return $model;
    }

    protected static function connection(): Connection
    {
        return app(Connection::class);
    }

    protected static function newQueryBuilder(): QueryBuilder
    {
        $model = new static();
        $builder = app(QueryBuilder::class)->useModel($model);
        // 软删除默认作用域
        if ($model->softDeletes) {
            $builder->whereNull('deleted_at');
        }
        return $builder;
    }

    /** 包含已软删除记录(绕过默认作用域) */
    public static function withTrashed(): QueryBuilder
    {
        return app(QueryBuilder::class)->useModel(new static())->from((new static())->getTable());
    }

    /** 仅已软删除记录 */
    public static function onlyTrashed(): QueryBuilder
    {
        return static::withTrashed()->whereNotNull('deleted_at');
    }

    /** 魔术访问:属性(应用 casts,与 toArray 一致),其次关联方法 */
    public function __get(string $key)
    {
        if (array_key_exists($key, $this->attributes)) {
            return $this->castAttribute($key, $this->attributes[$key]);
        }
        if (method_exists($this, $key)) {
            return $this->relation($key);
        }
        return null;
    }

    public function __set(string $key, $value): void
    {
        $this->setAttribute($key, $value);
    }

    public function __isset(string $key): bool
    {
        return isset($this->attributes[$key]) || method_exists($this, $key);
    }
}
