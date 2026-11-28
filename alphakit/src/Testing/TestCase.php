<?php

declare(strict_types=1);

namespace AlphaKit\Testing;

use AlphaKit\Core\Application;
use AlphaKit\Core\Request;
use AlphaKit\Core\Response;

/**
 * 轻量测试基类:无需启动 HTTP 服务器即可对应用做请求级断言
 *
 * 使用(项目内新建测试文件):
 *   final class FeatureTest extends \AlphaKit\Testing\TestCase {
 *       public function runTests(): void {
 *           $resp = $this->get('/api/health');
 *           $this->assertStatus($resp, 200);
 *           $this->assertJsonFragment($resp, '"status":"up"');
 *       }
 *   }
 *   (new FeatureTest)->runTests();
 *
 * 内置断言:assertTrue/assertSame/assertStatus/assertJsonFragment/assertSee
 */
abstract class TestCase
{
    protected Application $app;

    public function __construct()
    {
        $this->app = Application::getInstance();
    }

    protected function get(string $uri, array $headers = []): Response
    {
        return $this->handle('GET', $uri, [], $headers);
    }

    protected function post(string $uri, array $data = [], array $headers = []): Response
    {
        return $this->handle('POST', $uri, $data, $headers + ['CONTENT_TYPE' => 'application/json']);
    }

    protected function put(string $uri, array $data = [], array $headers = []): Response
    {
        return $this->handle('PUT', $uri, $data, $headers + ['CONTENT_TYPE' => 'application/json']);
    }

    protected function delete(string $uri, array $headers = []): Response
    {
        return $this->handle('DELETE', $uri, [], $headers);
    }

    /** 构造请求并经由完整中间件/路由管道处理 */
    protected function handle(string $method, string $uri, array $data = [], array $headers = []): Response
    {
        $server = ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $uri];
        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', (string)$name))] = (string)$value;
        }

        $query = [];
        if (str_contains($uri, '?')) {
            [, $queryString] = explode('?', $uri, 2);
            parse_str($queryString, $query);
        }

        // body 数组直接注入(测试进程中 php://input 不可写)
        $request = new Request($method, $uri, $query, $data, $server);
        return $this->app->handle($request);
    }

    // ------------------------------------------------------------- 断言

    protected function assertTrue(bool $condition, string $message = ''): void
    {
        if (!$condition) {
            throw new \RuntimeException($message !== '' ? $message : 'assertTrue 失败');
        }
    }

    protected function assertSame($expected, $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            throw new \RuntimeException(($message !== '' ? $message . ' — ' : '') . '期望 ' . var_export($expected, true) . ',实际 ' . var_export($actual, true));
        }
    }

    protected function assertStatus(Response $response, int $status): void
    {
        $this->assertSame($status, $response->status(), "响应状态码应为 {$status},响应体: " . mb_substr($response->body(), 0, 200));
    }

    protected function assertJsonFragment(Response $response, string $fragment): void
    {
        $this->assertTrue(str_contains($response->body(), $fragment), "JSON 响应应包含 {$fragment},实际: " . mb_substr($response->body(), 0, 200));
    }

    protected function assertSee(Response $response, string $text): void
    {
        $this->assertTrue(str_contains($response->body(), $text), "响应应包含 {$text}");
    }
}
