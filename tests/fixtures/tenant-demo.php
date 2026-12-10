<?php

declare(strict_types=1);

use Type\Testing\HttpClient;
use Type\Testing\Process;

/** 在同一已安装数据库上验证 Demo 的认证例外与写入拒绝。 */
function verifyTenantDemo(Process $server, HttpClient $client, Closure $request, PDO $database, array $tables, string $driver, array $command, array $environment, string $prefix, string $password): void
{
    $deadline = microtime(true) + 10;
    do {
        expect($server->running(), '演示服务提前退出');
        try {
            $ready = $client->request('GET', '/readyz')->status === 200;
        } catch (RuntimeException) {
            $ready = false;
        }
        if (!$ready) {
            usleep(20000);
        }
    } while (!$ready && microtime(true) < $deadline);
    expect($ready, '演示服务未就绪');
    $snapshot = static function () use ($database, $tables, $driver): array {
        $digests = [];
        $quote = $driver === 'mysql' ? '`' : '"';
        foreach ($tables as $table) {
            if (in_array($table, ['platform_session', 'system_session', 'platform_audit', 'system_audit', 'sqlite_sequence'], true)) {
                continue;
            }
            expect(preg_match('/^[a-z0-9_]+$/D', $table) === 1, '演示验收数据库含未知表名');
            $rows = $database->query('SELECT * FROM ' . $quote . $table . $quote)->fetchAll(PDO::FETCH_ASSOC);
            $encoded = array_map(static fn (array $row): string => serialize($row), $rows);
            sort($encoded, SORT_STRING);
            $digests[$table] = hash('sha256', serialize($encoded));
        }
        return $digests;
    };
    $before = $snapshot();
    foreach ([['app:install'], ['app:upgrade'], ['migrate', 'up'], ['app:schedule', 'once'], ['center:mqtt'], ['broker:run'], ['web:install', '--force']] as $arguments) {
        $result = (new Process([...$command, ...$arguments], $environment['APP_BASE_PATH'], $environment))->wait(15);
        expect(!$result->successful() && str_contains($result->stderr, 'demo_readonly'), '演示环境写命令未被拒绝：' . implode(' ', $arguments));
    }
    foreach ([
        ['/platform', 'platform-root', $environment['APP_PLATFORM_PASSWORD'], '/platform/tenants'],
        [$prefix . '/system', 'root-user', $password, $prefix . '/center/products'],
    ] as [$realm, $login, $secret, $target]) {
        $token = $request('POST', $realm . '/auth/login', ['login' => $login, 'password' => $secret])['data']['accessToken'];
        $request('GET', $realm . '/auth/me', [], $token);
        $request('GET', $target, [], $token);
        foreach ([[$target, ['name' => '只读验证']], [$realm . '/users', ['login' => 'demo-check', 'name' => '只读验证', 'password' => bin2hex(random_bytes(16))]]] as [$path, $body]) {
            $denied = $request('POST', $path, $body, $token, 403);
            expect(($denied['error'] ?? '') === 'demo_readonly', '业务写操作未按演示只读契约拒绝');
        }
        $request('POST', $realm . '/auth/logout', [], $token);
        $request('GET', $realm . '/auth/me', [], $token, 401);
    }
    expect($snapshot() === $before, '演示模式改变了认证及审计以外的持久数据');
}
