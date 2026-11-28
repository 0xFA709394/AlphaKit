<?php

declare(strict_types=1);

/**
 * 进程内功能测试(基于框架 Testing\TestCase,无需启动 HTTP 服务器)
 * 运行: php tests/feature.php   断言失败非零退出
 */

define('BASE_PATH', dirname(__DIR__));

require dirname(__DIR__, 3) . '/alphakit/bootstrap.php';

use AlphaKit\Testing\TestCase;

final class BlogFeatureTest extends TestCase
{
    public function run(): void
    {
        $start = microtime(true);
        $token = '';

        // 1. 健康检查
        $health = $this->get('/api/health');
        $this->assertStatus($health, 200);
        $this->assertJsonFragment($health, '"status":"up"');

        // 2. Web 首页(视图 + Session 中间件)
        $home = $this->get('/');
        $this->assertStatus($home, 200);
        $this->assertSee($home, 'AlphaBlog');

        // 3. 校验失败 422(畸形数据)
        $bad = $this->post('/api/auth/login', ['email' => 'not-an-email']);
        $this->assertStatus($bad, 422);
        $this->assertJsonFragment($bad, '必须');

        // 4. 登录 → JWT → 受保护接口(全链路,无服务器)
        $login = $this->post('/api/auth/login', [
            'email' => 'author@blog.dev', 'password' => 'blog1234',
        ]);
        $this->assertStatus($login, 200);
        $token = (string)(json_decode($login->body(), true)['data']['token'] ?? '');
        $this->assertTrue($token !== '', '登录应返回 token');

        $me = $this->get('/api/me', ['Authorization' => 'Bearer ' . $token]);
        $this->assertStatus($me, 200);
        $this->assertSee($me, 'author@blog.dev');
        echo "step4 me=200 · ";

        // 5. 未认证 401
        $this->assertStatus($this->get('/api/me'), 401);
        echo "step5 401 · ";

        // 6. 404
        $this->assertStatus($this->get('/posts/99999'), 404);
        echo "step6 404 · ";

        // 7. 文章列表(预载入 author)
        $list = $this->get('/api/posts', ['Authorization' => 'Bearer ' . $token]);
        $this->assertStatus($list, 200);
        $this->assertJsonFragment($list, '"author"');
        echo "step7 list · ";

        // 8. 签名导出:签名 → 下载;篡改 → 403
        $signed = $this->get('/api/posts/1/signed-export', ['Authorization' => 'Bearer ' . $token]);
        $this->assertStatus($signed, 200);
        $url = (string)(json_decode($signed->body(), true)['data']['url'] ?? '');
        $this->assertTrue($url !== '', '应返回签名链接');
        $this->assertStatus($this->get($url), 200);
        $tampered = preg_replace('/signature=[a-f0-9]/', 'signature=0', $url) ?? $url;
        $this->assertStatus($this->get($tampered), 403);
        echo "step8 signed\n";

        $elapsed = round((microtime(true) - $start) * 1000);
        echo "FEATURE OK ({$elapsed}ms, 14 断言)\n";
    }
}

try {
    (new BlogFeatureTest)->run();
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'FEATURE FAIL: ' . $e->getMessage() . "\n");
    exit(1);
}
