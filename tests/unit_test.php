<?php

declare(strict_types=1);

/**
 * AlphaKit 单元回归测试
 * 覆盖代码审查发现的全部边界情况,防止回归。
 *
 * 运行: php tests/unit_test.php   (断言失败以非零码退出)
 */

require dirname(__DIR__) . '/alphakit/bootstrap.php';

use AlphaKit\Auth\JWT;
use AlphaKit\Core\Request;
use AlphaKit\Core\Response;
use AlphaKit\Core\Route;
use AlphaKit\Core\Router;
use AlphaKit\Core\Session;
use AlphaKit\Database\Connection;
use AlphaKit\Database\QueryBuilder;
use AlphaKit\Database\Schema\Blueprint;
use AlphaKit\Schedule\CronExpression;
use AlphaKit\Validation\Validator;

error_reporting(E_ALL & ~E_DEPRECATED);

$passed = 0;
$failed = 0;

function t(string $name, bool $condition): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "  ✓ {$name}\n";
    } else {
        $failed++;
        echo "  ✗ {$name}\n";
    }
}

function throws(callable $fn, string $needle = ''): bool
{
    try {
        $fn();
        return false;
    } catch (Throwable $e) {
        return $needle === '' || str_contains($e->getMessage(), $needle);
    }
}

echo "── 1. 路由 ──\n";
// 可选参数:裸路径 / 带值 / 约束+可选混合 / 不匹配
$r = new Route('GET', '/news/{page?}', fn () => null, []);
t('可选参数匹配裸路径', $r->matches('/news') === []);
t('可选参数匹配带值', ($r->matches('/news/3') ?? [])['page'] === '3');
$r2 = new Route('GET', '/docs/{id:\d+}/{page?}', fn () => null, []);
t('约束+可选混合(裸)', ($r2->matches('/docs/7') ?? [])['id'] === '7');
t('约束+可选混合(全参)', ($r2->matches('/docs/7/2') ?? [])['page'] === '2');
t('约束不匹配返回 null', $r->matches('/docs/abc') === null && $r2->matches('/docs/abc') === null);
t('必填参数正常', ((new Route('GET', '/u/{id:\d+}', fn () => null, []))->matches('/u/42') ?? [])['id'] === '42');

// 命名路由与 url 生成(独立 Router 实例,验证不依赖容器)
$router = new Router();
$router->get('/news/{page?}', fn () => null)->name('u-news');
t('url() 可选参数缺省时整段移除', $router->url('u-news') === '/news');
t('url() 可选参数提供时替换', $router->url('u-news', ['page' => 9]) === '/news/9');
t('url() 未定义路由抛异常', throws(fn () => $router->url('nope'), '未定义'));

// 405 检测
$router->post('/only-post', fn () => null);
t('方法不允许抛 405', throws(fn () => $router->match('GET', '/only-post'), 'not allowed'));

echo "── 2. 查询构造器 ──\n";
t('whereIn 空集恒假', QueryBuilder::table('tasks')->whereIn('id', [])->count() === 0);
t('whereNotIn 空集恒真', QueryBuilder::table('tasks')->whereNotIn('id', [])->count() > 0);
t('count 剥离 orderBy/offset 不再报错', QueryBuilder::table('tasks')->orderBy('id', 'desc')->offset(5)->count() >= 0);
t('分页 last_page 下限为 1', QueryBuilder::table('tasks')->where('id', '=', -1)->paginate(15)['last_page'] === 1);
t('无 WHERE 的全表 UPDATE 被拒绝', throws(fn () => QueryBuilder::table('tasks')->update(['done' => 1]), '全表'));
t('无 WHERE 的全表 DELETE 被拒绝', throws(fn () => QueryBuilder::table('tasks')->delete(), '全表'));
t('嵌套 OR 条件组 SQL 正确', QueryBuilder::table('tasks')->where('a', 1)->whereGroup(fn ($q) => $q->where('b', 2)->orWhere('c', 3))->toSql()[0]
    === 'SELECT * FROM "tasks" WHERE "a" = ? AND ("b" = ? OR "c" = ?)');
t('whereIn 正常集合', QueryBuilder::table('tasks')->whereIn('id', [1, 2, 3])->toSql()[0] === 'SELECT * FROM "tasks" WHERE "id" IN (?, ?, ?)');

echo "── 3. upsert / 事务 / Model ──\n";
QueryBuilder::table('tasks')->upsert(
    ['id' => 987001, 'user_id' => 1, 'title' => 'upsert-a', 'done' => 0, 'created_at' => now(), 'updated_at' => now()],
    ['id']
);
QueryBuilder::table('tasks')->upsert(
    ['id' => 987001, 'user_id' => 1, 'title' => 'upsert-b', 'done' => 0, 'created_at' => now(), 'updated_at' => now()],
    ['id']
);
t('upsert 插入后更新', QueryBuilder::table('tasks')->where('id', 987001)->value('title') === 'upsert-b');
QueryBuilder::table('tasks')->where('id', 987001)->delete();

// 嵌套事务:内层回滚到保存点,外层照常提交
$conn = app(Connection::class);
$conn->transaction(function () use ($conn) {
    $conn->execute('UPDATE tasks SET done = 0 WHERE id = 1');
    try {
        $conn->transaction(function () use ($conn) {
            $conn->execute('UPDATE tasks SET done = 1 WHERE id = 1');
            throw new RuntimeException('inner');
        });
    } catch (RuntimeException) {
    }
});
t('嵌套事务回滚到保存点', (int)QueryBuilder::table('tasks')->where('id', 1)->value('done') === 0);

// Model 脏检测(严格比较:类型变化也算脏)
$task = App\Models\Task::find(1);
$task->done = 1; // int,数据库读出为 string "0"
$task->save();
t('Model 脏检测严格比较生效', (int)App\Models\Task::find(1)->done === 1);
t('findOrFail 不存在抛 404', throws(fn () => App\Models\Task::findOrFail(999999), '不存在'));
t('hasMany 关联', count(App\Models\User::find(1)->tasks()) >= 1);
t('belongsTo 关联', (App\Models\Task::find(1)->user()->email ?? '') === 'demo@alphakit.dev');
t('hidden 字段不外泄', !array_key_exists('password', App\Models\User::find(1)->toArray()));

echo "── 4. 容器 / 中间件 ──\n";
t('循环依赖被检测', throws(function () {
    $c = new AlphaKit\Core\Container();
    $c->bind('X1', fn () => new class { });
    // 构造真实循环
    eval('class CycP { public function __construct(CycQ $q) {} } class CycQ { public function __construct(CycP $p) {} }');
    (new AlphaKit\Core\Container())->make('CycP');
}, '循环依赖'));

$cast = new ReflectionMethod(AlphaKit\Core\Middleware\Pipeline::class, 'castParameters');
$pipe = app(AlphaKit\Core\Middleware\Pipeline::class);
$throttle = new App\Middleware\ThrottleRequests();
t("中间件参数 '060' 转 int", $cast->invoke($pipe, [$throttle, 'handle'], ['060'])[0] === 60);
t("中间件参数 '-5' 转 int", $cast->invoke($pipe, [$throttle, 'handle'], ['-5'])[0] === -5);
t("中间件参数 '60x' 保持 string", $cast->invoke($pipe, [$throttle, 'handle'], ['60x'])[0] === '60x');

echo "── 5. Schema / Migrator ──\n";
$b = new Blueprint();
$b->unique(); // 空列安全
$b->id();
$b->string('email')->unique();
$b->boolean('active')->default(1);
$b->timestamps();
$sql = $b->toSql('t_demo');
t('Blueprint 编译含唯一约束', str_contains($sql, 'UNIQUE'));
t('Blueprint 编译含默认值', str_contains($sql, 'DEFAULT 1'));
t('Blueprint 索引独立生成', $b->index('email') && str_contains($b->toIndexSql('t_demo')[0], 'CREATE INDEX'));

// 迁移类名冲突检测:两个文件声明同名迁移类 → 拦截为清晰错误(而非 PHP fatal redeclare)
$tmpDir = database_path('migrations');
file_put_contents($tmpDir . '/9999_01_01_000001_unit_dup_table.php', '<?php use AlphaKit\Database\Migration; final class UnitDupTable extends Migration { public function up(): void {} public function down(): void {} }');
file_put_contents($tmpDir . '/9999_01_01_000002_unit_dup_table.php', '<?php use AlphaKit\Database\Migration; final class UnitDupTable extends Migration { public function up(): void {} public function down(): void {} }');
try {
    t('迁移类名冲突被拦截', throws(fn () => app(AlphaKit\Database\Migrator::class)->migrate(), '迁移类名冲突'));
} finally {
    @unlink($tmpDir . '/9999_01_01_000001_unit_dup_table.php');
    @unlink($tmpDir . '/9999_01_01_000002_unit_dup_table.php');
    QueryBuilder::table('migrations')->where('migration', 'like', '9999_%')->delete();
}

echo "── 6. Cron / JWT / 缓存 ──\n";
$cron = new CronExpression('*/5 * * * *');
t('cron */5 命中', $cron->isDue(strtotime('2026-11-22 13:05:00')));
t('cron */5 未命中', !$cron->isDue(strtotime('2026-11-22 13:06:00')));
t('cron 周范围 1-5 命中周一', (new CronExpression('0 9 * * 1-5'))->isDue(strtotime('2026-11-23 09:00:00')));
t('cron 周范围 1-5 不含周日', !(new CronExpression('0 9 * * 1-5'))->isDue(strtotime('2026-11-22 09:00:00')));
t('cron 起点步长 5/15', (new CronExpression('5/15 * * * *'))->isDue(strtotime('2026-11-22 13:35:00'))
    && !(new CronExpression('5/15 * * * *'))->isDue(strtotime('2026-11-22 13:15:00')));
t('cron 非法表达式抛异常', throws(fn () => (new CronExpression('bad expr'))->isDue(time()), '非法'));

$token = JWT::encode(['sub' => 42], 'secret-x', 'HS256', 60);
t('JWT 正常解码', JWT::decode($token, 'secret-x')['sub'] === 42);
t('JWT 错误密钥被拒', throws(fn () => JWT::decode($token, 'wrong'), '签名'));
$expired = JWT::encode(['sub' => 1], 'secret-x', 'HS256', -1);
t('JWT 过期被拒', throws(fn () => JWT::decode($expired, 'secret-x'), '过期'));
t('JWT 格式错误被拒', throws(fn () => JWT::decode('a.b', 'secret-x'), '格式'));

$cache = new AlphaKit\Cache\FileStore(['path' => storage_path('cache/unit-test')]);
$cache->clear();
$cache->set('k', ['v' => 1], 60);
t('缓存读写', $cache->get('k') === ['v' => 1]);
t('缓存过期失效', ($cache->set('e', 1, -1) && $cache->get('e') === null));
t('缓存 getOrSet', $cache->getOrSet('c', 60, fn () => 'computed') === 'computed');
t('缓存 increment', $cache->increment('n') === 1 && $cache->increment('n') === 2);
t('缓存 pull 读取即删', $cache->pull('k') === ['v' => 1] && $cache->get('k') === null);

echo "── 7. 验证器 / Session / env ──\n";
$v = new Validator(['email' => 'demo@alphakit.dev'], ['email' => 'unique:users,email,1']); // 排除 id=1(自身)
t('unique 排除自身', $v->passes());
$v2 = new Validator(['email' => 'demo@alphakit.dev'], ['email' => 'unique:users,email']);
t('unique 不排除则冲突', $v2->fails());
$v3 = new Validator(['a' => ['b' => 'ok@x.dev']], ['a.b' => 'email']);
t('点号嵌套校验', $v3->passes());
$v4 = new Validator(['phone' => '13800138000'], ['phone' => 'mobile']);
t('手机号规则', $v4->passes());

$dir = storage_path('cache/sessions-unit');
$s1 = new Session($dir);
$s1->start(new Request('GET', '/', [], [], []));
$sid = $s1->id();
$s1->flash('msg', 'hello');
$s1->put('cnt', 1);
$s1->save(new Response(''));
$_COOKIE['alphakit_session'] = $sid;
$s2 = new Session($dir);
$s2->start(new Request('GET', '/', [], [], []));
t('flash 下一请求可见', $s2->getFlash('msg') === 'hello');
t('session 数据跨请求', $s2->get('cnt') === 1);
$s2->put('cnt', 2);
$s2->save(new Response(''));
$s3 = new Session($dir);
$s3->start(new Request('GET', '/', [], [], []));
t('flash 第三请求消失', $s3->getFlash('msg') === null);
t('session 更新已持久化', $s3->get('cnt') === 2);
unset($_COOKIE['alphakit_session']);

t('env 布尔语义', env('APP_DEBUG', false) === true);
t('config 点号默认值', config('not.exists.key', 'dft') === 'dft');

echo "── 8. Request / Response ──\n";
$req = new Request('POST', '/x?from=cli', ['from' => 'cli'], ['title' => 't'], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/x?from=cli', 'HTTP_AUTHORIZATION' => 'Bearer abc', 'HTTP_ACCEPT' => 'application/json']);
t('query 解析', $req->input('from') === 'cli');
t('body 优先于 query', $req->input('title') === 't');
t('bearerToken 解析', $req->bearerToken() === 'abc');
t('expectsJson 检测', $req->expectsJson());
t('json 响应统一结构', str_contains(Response::ok(['a' => 1])->body(), '"code":0'));
t('404 abort 抛 HttpException', throws(fn () => abort(404, 'x'), 'x'));

echo "── 9. 第二轮审查回归 ──\n";
// Dotenv:引号内的 # 不是注释
$envFile = tempnam(sys_get_temp_dir(), 'env');
file_put_contents($envFile, "QV=\"x #1\"\nPV=y #2\n");
$_ENV = [];
putenv('QV');
putenv('PV');
AlphaKit\Core\Dotenv::load($envFile);
t('Dotenv 引号值保留 #', env('QV') === 'x #1');
t('Dotenv 裸值剥离行内注释', env('PV') === 'y');
@unlink($envFile);

// 空条件组安全跳过
t('空 whereGroup 被跳过', QueryBuilder::table('tasks')->where('user_id', 1)->whereGroup(fn ($q) => $q)->toSql()[0]
    === 'SELECT * FROM "tasks" WHERE "user_id" = ?');

// 非法 UTF-8 不再静默产生空 JSON 体
$badJson = Response::json(['bad' => "\xB1\x31"]);
t('非法 UTF-8 JSON 仍有响应体', $badJson->body() !== '' && str_contains($badJson->body(), 'bad'));
t('非法 UTF-8 JSON 含替换符', str_contains($badJson->body(), "\u{FFFD}"));

echo "── 10. 第三轮审查回归 ──\n";
// E_DEPRECATED 不再升级为异常(PHP 8.5 下第三方代码大量触发)
t('deprecation 不抛异常', (function () {
    try {
        @trigger_error('dep probe', E_USER_DEPRECATED);
        return true;
    } catch (Throwable) {
        return false;
    }
})());

// Worker 遇到类缺失的历史任务:删除+计数,进程不崩
$conn = app(Connection::class);
$conn->execute('DELETE FROM jobs WHERE queue = ?', ['unit3']);
$conn->insert('jobs', ['queue' => 'unit3', 'payload' => 'O:9:"GhostCls":1:{s:1:"x";s:1:"y";}', 'attempts' => 0, 'reserved_at' => null, 'available_at' => date('Y-m-d H:i:s'), 'created_at' => date('Y-m-d H:i:s')]);
$unitWorker = new AlphaKit\Queue\Worker(app(AlphaKit\Queue\QueueManager::class), logger('unit3'));
$unitWorker->run('unit3', daemon: false);
$ghostStats = $unitWorker->stats();
t('类缺失任务不崩 worker 且计入失败', $ghostStats['failed'] === 1 && $ghostStats['processed'] === 0);
t('类缺失任务已从队列删除', (int)$conn->scalar('SELECT COUNT(*) FROM jobs WHERE queue = ?', ['unit3']) === 0);

// Migrator 类名推导兼容两种日期前缀格式(生成器 Ymd_His 与内置 Y_m_d_NNNNNN)
$resolve = new ReflectionMethod(AlphaKit\Database\Migrator::class, 'resolve');
$mig = app(AlphaKit\Database\Migrator::class);
$migFile = database_path('migrations/9999_01_01_000001_unit_prefix_a.php');
file_put_contents($migFile, '<?php use AlphaKit\Database\Migration; final class UnitPrefixA extends Migration { public function up(): void {} }');
$t1 = $resolve->invoke($mig, $migFile, '9999_01_01_000001_unit_prefix_a') instanceof AlphaKit\Database\Migration;
@unlink($migFile);
$migFile2 = database_path('migrations/20261122_140102_unit_prefix_b.php');
file_put_contents($migFile2, '<?php use AlphaKit\Database\Migration; final class UnitPrefixB extends Migration { public function up(): void {} }');
$t2 = $resolve->invoke($mig, $migFile2, '20261122_140102_unit_prefix_b') instanceof AlphaKit\Database\Migration;
@unlink($migFile2);
t('迁移前缀推导:六段数字格式', $t1);
t('迁移前缀推导:Ymd_His 格式(生成器)', $t2);

// Session GC:过期会话文件被清理,新鲜文件保留
$gcDir = storage_path('cache/sessions-gc');
@mkdir($gcDir, 0755, true);
$oldFile = $gcDir . '/sess_' . sha1('old');
$newFile = $gcDir . '/sess_' . sha1('new');
file_put_contents($oldFile, 'a:0:{}');
touch($oldFile, time() - 7200 - 600);
file_put_contents($newFile, 'a:0:{}');
$gc = new ReflectionMethod(Session::class, 'gc');
$gc->invoke(new Session($gcDir));
t('Session GC 清理过期文件', !file_exists($oldFile));
t('Session GC 保留新鲜文件', file_exists($newFile));
@unlink($newFile);

// make:* 生成器 --force 已声明(签名可解析)
$sig = new ReflectionProperty(AlphaKit\Console\Commands\MakeJob::class, 'signature');
t('make:job 签名含 --force 声明', str_contains((string)$sig->getValue(new AlphaKit\Console\Commands\MakeJob()), '{--force'));

echo "── 11. 第五轮审查回归 ──\n";
// 事件系统四种监听器形态
$events = new AlphaKit\Core\Event\EventDispatcher();
$ev = new stdClass();
$ev->n = 9;
$events->on(stdClass::class, fn ($e) => 'closure:' . $e->n);
$listenerObj = new class {
    public function go($e)
    {
        return 'obj:' . $e->n;
    }
};
$events->on(stdClass::class, [$listenerObj, 'go']);
t('事件:闭包+对象方法监听', $events->dispatch($ev) === ['closure:9', 'obj:9']);

// join / increment / chunk 真跑
$joined = QueryBuilder::table('tasks')->join('users', 'users.id', '=', 'tasks.user_id')->select('tasks.title', 'users.email')->limit(2)->get();
t('join 真跑并返回两表列', isset($joined[0]['title'], $joined[0]['email']));

QueryBuilder::table('tasks')->where('id', 1)->increment('done', 4);
$incVal = (int)QueryBuilder::table('tasks')->where('id', 1)->value('done');
QueryBuilder::table('tasks')->where('id', 1)->decrement('done', 4);
$decVal = (int)QueryBuilder::table('tasks')->where('id', 1)->value('done');
t('increment/decrement 原子更新', $incVal === $decVal + 4);

QueryBuilder::table('tasks')->where('user_id', 556)->delete();
for ($i = 1; $i <= 7; $i++) {
    QueryBuilder::table('tasks')->insert(['user_id' => 556, 'title' => "u5-$i", 'done' => 0, 'created_at' => now(), 'updated_at' => now()]);
}
$seen = [];
QueryBuilder::table('tasks')->where('user_id', 556)->orderBy('id')->chunk(3, function ($rows) use (&$seen) {
    foreach ($rows as $r) {
        $seen[] = $r['id'];
    }
    return true;
});
QueryBuilder::table('tasks')->where('user_id', 556)->delete();
t('chunk 分批全覆盖无重复', count($seen) === 7 && count($seen) === count(array_unique($seen)));

// download 缺失文件抛 404
t('download 缺失文件抛 NotFoundException', throws(fn () => Response::download('/nonexistent/x.bin'), '文件不存在'));

// Session regenerate:换 ID 保数据
$regDir = storage_path('cache/sessions-unit');
$sReg = new Session($regDir);
$sReg->start(new Request('GET', '/', [], [], []));
$sReg->put('rk', 'rv');
$oldSid = $sReg->id();
$sReg->save(new Response(''));
$sReg->regenerate();
t('regenerate 换新 ID', $sReg->id() !== $oldSid);
t('regenerate 保留数据', $sReg->get('rk') === 'rv');

// Config 运行时写入
app(AlphaKit\Core\Config::class)->set('runtime.unit.probe', 'v5');
t('Config set 运行时生效', config('runtime.unit.probe') === 'v5');

echo "── 12. 第六轮审查回归(HTTP 协议/头注入/Cookie 安全) ──\n";
// 头注入剥离
$r6 = AlphaKit\Core\Response::redirect("/x\r\nSet-Cookie: evil=1");
t('redirect 头值剥离 CRLF', !str_contains($r6->headers()['Location'], "\r") && !str_contains($r6->headers()['Location'], "\n"));
$h6 = new AlphaKit\Core\Response('', 200, ['X-Test' => "a\r\nb"]);
t('构造器头值剥离 CRLF', !str_contains($h6->headers()['X-Test'], "\r") && !str_contains($h6->headers()['X-Test'], "\n"));

// Cookie 安全标志(Session::save 注入 HttpOnly/SameSite)
$s6 = new Session(storage_path('cache/sessions-unit'));
$s6->start(new Request('GET', '/', [], [], []));
$resp6 = $s6->save(new Response(''));
// 反射读取 cookie 队列验证选项
$queue = (new ReflectionProperty(Response::class, 'cookieQueue'))->getValue($resp6);
$sent = $queue[0] ?? null;
t('Session cookie 携带 HttpOnly', is_array($sent) && ($sent[3]['httponly'] ?? false) === true);
t('Session cookie 携带 SameSite', is_array($sent) && ($sent[3]['samesite'] ?? '') === 'Lax');

// 畸形 JSON body → 优雅 422 而非 500
$badReq = new Request('POST', '/api/x', [], [], ['CONTENT_TYPE' => 'application/json']);
t('畸形 JSON 解析为空数组不致命', is_array($badReq->all()));

echo "── 13. 第七轮审查回归(规则矩阵/JWT 多算法/隔离迁移) ──\n";
// 验证器规则矩阵:应通过
$okMatrix = new Validator([
    'url' => 'https://x.dev/a?b=1', 'ip' => '10.0.0.1', 'date' => '2026-11-22 14:00:00',
    'flag' => '1', 'arr' => [1, 2], 'slug' => 'abc-123_x', 'num' => '3.14',
    'code' => '123456', 'role' => 'admin', 'age' => 30,
], [
    'url' => 'url', 'ip' => 'ip', 'date' => 'date', 'flag' => 'boolean',
    'arr' => 'array', 'slug' => 'alpha_dash', 'num' => 'numeric',
    'code' => 'regex:/^\d{6}$/', 'role' => 'in:admin,editor', 'age' => 'integer|between:18,65',
]);
t('验证器矩阵:合法数据全通过', $okMatrix->passes());

// 验证器规则矩阵:应失败(url/ip/date/flag/arr/slug/code/role/confirmed/same)
$badMatrix = new Validator([
    'url' => 'not-url', 'ip' => '999.1.1.1', 'date' => 'tomorrow??', 'flag' => 'maybe',
    'arr' => 'str', 'slug' => '空 格', 'code' => '12ab', 'role' => 'guest',
    'pwd' => 'x', 'pwd_c' => 'y', 'a' => '1', 'b' => '2',
], [
    'url' => 'url', 'ip' => 'ip', 'date' => 'date', 'flag' => 'boolean',
    'arr' => 'array', 'slug' => 'alpha_dash', 'code' => 'regex:/^\d{6}$/',
    'role' => 'in:admin,editor', 'pwd' => 'confirmed', 'a' => 'same:b',
]);
t('验证器矩阵:10 类非法数据全拦截', $badMatrix->fails() && count($badMatrix->errors()) === 10);

// JWT 多算法 + alg=none 攻击
$j384 = JWT::encode(['sub' => 3], 'k3', 'HS384', 60);
$j512 = JWT::encode(['sub' => 5], 'k5', 'HS512', 60);
t('JWT HS384/HS512 编解码', JWT::decode($j384, 'k3')['sub'] === 3 && JWT::decode($j512, 'k5')['sub'] === 5);
$noneToken = 'eyJhbGciOiJub25lIiwidHlwIjoiSldUIn0.eyJzdWIiOjF9.';
t('alg=none 攻击被拦截', throws(fn () => JWT::decode($noneToken, 'any'), '不支持的 JWT 算法'));

// Model timestamps=false 不写时间戳
class UnitNoTs extends AlphaKit\Database\Model
{
    protected string $table = 'tasks';
    protected bool $timestamps = false;
}
$noTs = new UnitNoTs(['user_id' => 778, 'title' => 'no-ts', 'done' => 0]);
$noTs->save();
$noTsRow = QueryBuilder::table('tasks')->where('user_id', 778)->first();
QueryBuilder::table('tasks')->where('user_id', 778)->delete();
t('timestamps=false 不写 created_at', is_array($noTsRow) && empty($noTsRow['created_at']));

// Migrator 隔离连接路由 + reset 全链路(主库零污染)
$tmpDb = storage_path('unit-reset.sqlite');
@unlink($tmpDb);
$isoConn = new Connection(['driver' => 'sqlite', 'database' => $tmpDb]);
$isoConn->pdo()->exec('CREATE TABLE migrations ("id" INTEGER PRIMARY KEY AUTOINCREMENT, "migration" TEXT NOT NULL, "batch" INT NOT NULL)');
$isoMig = new AlphaKit\Database\Migrator($isoConn);
$mkIso = fn (string $cls, string $tbl) => "<?php use AlphaKit\\Database\\Migration; use AlphaKit\\Database\\Schema\\{Blueprint, Schema}; final class {$cls} extends Migration { public function up(): void { Schema::create(\"{$tbl}\", fn (Blueprint \$t) => \$t->id()->string(\"name\")); } public function down(): void { Schema::dropIfExists(\"{$tbl}\"); } }";
$fA = database_path('migrations/9999_01_01_000001_unit_iso_a.php');
$fB = database_path('migrations/9999_01_01_000002_unit_iso_b.php');
file_put_contents($fA, $mkIso('UnitIsoA', 'unit_iso_a'));
file_put_contents($fB, $mkIso('UnitIsoB', 'unit_iso_b'));
try {
    $isoMig->migrate();
    t('隔离 Migrator 建表进隔离库', $isoConn->tableExists('unit_iso_a') && $isoConn->tableExists('unit_iso_b'));
    t('主库零污染', !QueryBuilder::table('migrations')->where('migration', 'like', '%unit_iso%')->exists()
        && !app(Connection::class)->tableExists('unit_iso_a'));
    // 隔离库扫描全局迁移目录:2 个真实迁移 + 2 个隔离迁移 = 4
    $resetCount = count($isoMig->reset());
    t('reset 全链路回滚清账', $resetCount === 4 && !$isoConn->tableExists('unit_iso_a')
        && !$isoConn->tableExists('users') && (int)$isoConn->scalar('SELECT COUNT(*) FROM migrations') === 0);
} finally {
    @unlink($fA);
    @unlink($fB);
    @unlink($tmpDb);
}

// 控制台纠错建议(建议走 STDERR,用子进程合并流捕获端到端验证)
$merged = shell_exec(sprintf('cd %s && %s bin/alphakit migrte 2>&1', escapeshellarg(dirname(__DIR__)), escapeshellarg(PHP_BINARY)));
t('误拼命令给出建议', is_string($merged) && str_contains($merged, 'migrate') && str_contains($merged, '是否想用'));

// Request 语义
$rq = new Request('POST', '/x?a=1', ['a' => 'q', 'b' => 'q2'], ['a' => 'body'], ['REQUEST_METHOD' => 'POST']);
t('body 覆盖同名 query', $rq->input('a') === 'body');
t('query 独有键保留', $rq->input('b') === 'q2');
t('only 按键提取', $rq->only(['a']) === ['a' => 'body']);

echo "── 15. 新框架功能:软删除/预载入/Str/签名URL/互斥锁/extend/retry ──\n";
// 软删除:独立表 + 临时模型类
AlphaKit\Database\Schema\Schema::dropIfExists('unit_soft');
AlphaKit\Database\Schema\Schema::create('unit_soft', function (AlphaKit\Database\Schema\Blueprint $t) {
    $t->id();
    $t->string('name');
    $t->softDeletes();
    $t->timestamps();
});
eval('namespace UnitR10; class SoftPost extends \AlphaKit\Database\Model {
    protected string $table = "unit_soft";
    protected bool $softDeletes = true;
}');
$r10 = fn ($id) => \UnitR10\SoftPost::find($id);
$sp = \UnitR10\SoftPost::create(['name' => 'soft-a']);
t('软删除:创建后默认可查', $r10($sp->id) !== null);
$sp->delete();
t('软删除:delete 后默认查询排除', $r10($sp->id) === null);
t('软删除:withTrashed 可查', \UnitR10\SoftPost::withTrashed()->where('id', '=', $sp->id)->first() !== null);
t('软删除:onlyTrashed 含该行', \UnitR10\SoftPost::onlyTrashed()->where('id', '=', $sp->id)->count() === 1);
$found = \UnitR10\SoftPost::withTrashed()->where('id', '=', $sp->id)->first();
t('软删除:trashed() 标记', $found !== null && $found->trashed());
$found->restore();
t('软删除:restore 后默认可查', $r10($sp->id) !== null && !$r10($sp->id)->trashed());
$found->forceDelete();
t('软删除:forceDelete 物理删除', \UnitR10\SoftPost::withTrashed()->where('id', '=', $sp->id)->count() === 0);
AlphaKit\Database\Schema\Schema::drop('unit_soft');

// 关联预载入
$withTasks = App\Models\User::with('tasks')->where('id', '=', 1)->first();
t('预载入 hasMany(tasks)', $withTasks !== null && $withTasks->tasks !== null && count($withTasks->tasks) >= 1);
$withUser = App\Models\Task::with('user')->where('id', '=', 1)->first();
t('预载入 belongsTo(user)', $withUser !== null && $withUser->user instanceof App\Models\User);
t('预载入未知关联抛异常', throws(fn () => App\Models\User::with('nope')->get(), '未在'));
t('预载入未破坏未绑定查询', App\Models\Task::query()->with('user')->count() >= 1);

// Str 工具类
use AlphaKit\Support\Str;
t('Str::random 长度与字符集', strlen(Str::random(24)) === 24 && preg_match('/^[A-Za-z0-9]{24}$/', Str::random(24)) === 1);
t('Str::uuid 格式', preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', Str::uuid()) === 1);
t('Str::slug', Str::slug('Hello World PHP-8!') === 'hello-world-php-8');
t('Str::slug 兜底', str_starts_with(Str::slug('纯中文标题'), 'slug-'));
t('Str::snake/camel/studly', Str::snake('CamelCaseWord') === 'camel_case_word'
    && Str::camel('snake_case_str') === 'snakeCaseStr'
    && Str::studly('make-test') === 'MakeTest');
t('Str::limit/startsWith/endsWith', Str::limit('一二三四五六', 3) === '一二三…'
    && Str::startsWith('/api/x', '/api') && Str::endsWith('a.txt', '.txt'));

// 签名 URL
$signed = AlphaKit\Core\UrlSigner::sign('/exports/report.md', 300);
t('签名 URL 含 expires+signature', str_contains($signed, 'expires=') && str_contains($signed, 'signature='));
$qp = [];
parse_str((string)parse_url($signed, PHP_URL_QUERY), $qp);
t('签名 URL 校验通过', AlphaKit\Core\UrlSigner::validateQuery('/exports/report.md', $qp));
t('签名 URL 篡改拒绝', !AlphaKit\Core\UrlSigner::validateQuery('/exports/other.md', $qp));
t('签名 URL 过期拒绝', !AlphaKit\Core\UrlSigner::validate('/x', (string)(time() - 10), $qp['signature'] ?? ''));

// 调度互斥锁
$ranFlag = false;
$lockTask = new AlphaKit\Schedule\Task('closure', function () use (&$ranFlag) {
    $ranFlag = true;
});
$lockTask->withoutOverlapping(5)->name('unit-overlap');
$acquire = new ReflectionMethod(AlphaKit\Schedule\Task::class, 'acquireLock');
t('互斥锁:手动抢占成功', $acquire->invoke($lockTask) === true);
$lockTask->execute();
t('互斥锁:未释放时跳过执行', $ranFlag === false);
$release = new ReflectionMethod(AlphaKit\Schedule\Task::class, 'releaseLock');
$release->invoke($lockTask);
$lockTask->execute();
t('互斥锁:释放后正常执行', $ranFlag === true);

// 验证器自定义规则
AlphaKit\Validation\Validator::extend('even', static fn ($v) => ((int)$v) % 2 === 0, ':attribute 必须是偶数');
$evenOk = new Validator(['n' => 8], ['n' => 'even']);
$evenBad = new Validator(['n' => 7], ['n' => 'even']);
t('自定义规则通过', $evenOk->passes());
t('自定义规则拦截+消息', $evenBad->fails() && $evenBad->errors()['n'][0] === 'n 必须是偶数');

// queue:retry 循环
$conn10 = app(Connection::class);
$conn10->execute('DELETE FROM jobs WHERE queue = ?', ['retry-u']);
$conn10->execute('DELETE FROM failed_jobs');
eval('namespace UnitR10; final class AlwaysFail10 { public int $tries = 1; public function handle(): void { throw new RuntimeException("retry-me"); } }');
$w10 = new AlphaKit\Queue\Worker(app(AlphaKit\Queue\QueueManager::class), logger('retry-u'));
app(AlphaKit\Queue\QueueManager::class)->push(new \UnitR10\AlwaysFail10(), 'retry-u');
$w10->run('retry-u', daemon: false);
$failedBefore = (int)$conn10->scalar('SELECT COUNT(*) FROM failed_jobs');
$defaultBefore = (int)$conn10->scalar("SELECT COUNT(*) FROM jobs WHERE queue = 'default'");
ob_start();
$retryCode = (new AlphaKit\Console\ConsoleApplication())->run(['ak', 'queue:retry', '--all']);
ob_end_clean();
$failedAfter = (int)$conn10->scalar('SELECT COUNT(*) FROM failed_jobs');
$defaultAfter = (int)$conn10->scalar("SELECT COUNT(*) FROM jobs WHERE queue = 'default'");
t('queue:retry 全部重试(失败表清空、任务回队)', $retryCode === 0 && $failedBefore === 1 && $failedAfter === 0 && $defaultAfter === $defaultBefore + 1);
$conn10->execute("DELETE FROM jobs WHERE queue = 'default' AND payload LIKE '%AlwaysFail10%'");
(new AlphaKit\Queue\Worker(app(AlphaKit\Queue\QueueManager::class), logger('retry-u')))->run('retry-u', daemon: false);
$conn10->execute('DELETE FROM failed_jobs');

// Testing\TestCase 进程内请求
$feature = new class extends AlphaKit\Testing\TestCase {
    public function probe(): array
    {
        $health = $this->get('/api/health');
        $bad = $this->post('/api/auth/login', ['email' => 'bad']);
        return [$health->status(), str_contains($health->body(), '"status":"up"'), $bad->status()];
    }
};
[$code10, $frag10, $code422] = $feature->probe();
t('TestCase get 200+JSON片段', $code10 === 200 && $frag10 === true);
t('TestCase post 422', $code422 === 422);

// 认证无状态回归:同进程内已登录身份不得泄漏给无令牌请求(长驻进程安全)
$authLeak = new class extends AlphaKit\Testing\TestCase {
    public function probe(): array
    {
        $login = $this->post('/api/auth/login', ['email' => 'demo@alphakit.dev', 'password' => 'demo1234']);
        $token = (string)(json_decode($login->body(), true)['data']['token'] ?? '');
        $me = $this->get('/api/me', ['Authorization' => 'Bearer ' . $token]);
        $anon = $this->get('/api/me');
        return [$login->status(), $me->status(), $anon->status()];
    }
};
[$l10, $me10, $anon10] = $authLeak->probe();
t('登录后 me 200', $l10 === 200 && $me10 === 200);
t('认证无状态:无令牌 me 401(不泄漏)', $anon10 === 401);

echo "── 14. 第九轮审查回归(剩余分支全覆盖) ──\n";
// Router::any 7 谓词全注册
$r9 = new Router();
$r9->any('/unit-any', fn () => Response::ok('hit'));
$anyOk = true;
foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'] as $m) {
    if ($r9->match($m, '/unit-any') === null) {
        $anyOk = false;
    }
}
t('any() 7 谓词全部命中', $anyOk);

// resource only:仅生成指定方法,其余 405
$r9b = new Router();
$r9b->resource('/unit-only', 'App\\Controllers\\Api\\TaskController', ['index', 'show']);
t('resource only 仅生成指定路由', count($r9b->all()) === 2
    && $r9b->match('GET', '/unit-only') !== null
    && $r9b->match('GET', '/unit-only/3') !== null);
t('resource only 排除的方法 405', throws(fn () => $r9b->match('POST', '/unit-only')));

// download 正常路径
$dl = storage_path('unit-download.txt');
file_put_contents($dl, 'unit-dl');
$dResp = Response::download($dl, 'unit.txt');
t('download 正常返回体与附件头', $dResp->body() === 'unit-dl'
    && ($dResp->headers()['Content-Type'] ?? '') === 'application/octet-stream');
unlink($dl);

// JWT nbf 未生效拦截
$h9 = rtrim(strtr(base64_encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT'])), '+/', '-_'), '=');
$b9 = rtrim(strtr(base64_encode(json_encode(['sub' => 1, 'nbf' => time() + 3600])), '+/', '-_'), '=');
$s9 = rtrim(strtr(base64_encode(hash_hmac('sha256', "$h9.$b9", 'k9', true)), '+/', '-_'), '=');
t('JWT nbf 未生效被拦截', throws(fn () => JWT::decode("$h9.$b9.$s9", 'k9'), '尚未生效'));

// ArrayStore 经 CacheManager 解析,与 file 驱动隔离
$arrStore = app(AlphaKit\Cache\CacheManager::class)->store('array');
$arrStore->set('unit9', 'arr-val', 60);
t('ArrayStore 经管理器读写', $arrStore->get('unit9') === 'arr-val');
t('ArrayStore 与 file 驱动隔离', cache_store()->get('unit9') === null);
$arrStore->delete('unit9');

// 缺失 layout 报错清晰
@mkdir($v9dir = storage_path('unit-views-r9'), 0755, true);
file_put_contents($v9dir . '/x.php', '<?php $this->extend("no-such-layout"); ?>body');
$v9 = new AlphaKit\View\ViewEngine($v9dir);
t('缺失 layout 报错清晰', throws(fn () => $v9->renderString('x'), '不存在'));
@unlink($v9dir . '/x.php');
@rmdir($v9dir);

echo "\n════════════════════════════\n";
echo "  通过: {$passed}   失败: {$failed}\n";
exit($failed === 0 ? 0 : 1);
