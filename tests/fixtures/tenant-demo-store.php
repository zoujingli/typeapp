<?php

declare(strict_types=1);

use Type\Testing\Process;

/** 使用 Center 自身的 worker 管道，核对 Demo 对真实主备库的读写边界。 */
function verifyTenantDemoStore(array $command, string $work, array $environment, PostgresSync $sync): void
{
    $call = static function (array $request, string $mode = 'demo') use ($command, $work, $environment): array {
        $request += ['operation_id' => bin2hex(random_bytes(16))];
        $token = bin2hex(random_bytes(32));
        $file = $work . '/request.json';
        try {
            expect(file_put_contents($file, json_encode($request, JSON_THROW_ON_ERROR) . "\n") !== false && chmod($file, 0600), '无法准备私有 worker 请求');
            $process = new Process([...$command, 'center:mqtt-store', '--store-worker-pipe'], $work,
                array_replace($environment, ['APP_ENV' => $mode, 'MQTT_WORKER_TOKEN' => $token]), stdinFile: $file);
            $result = $process->wait(15);
            expect($result->successful(), 'Center 存储 worker 异常退出：' . $result->stderr);
            $lines = explode("\n", trim($result->stdout));
            expect(count($lines) === 2 && hash_equals($token, $lines[0]), '存储管道身份不符');
            $response = json_decode($lines[1], true, 32, JSON_THROW_ON_ERROR);
            expect($response['operation_id'] === $request['operation_id'] && $response['released'] === true, 'worker 回执身份或资源释放状态错误');
            return $response;
        } finally {
            if (isset($process)) {
                $process->stop();
            }
            if (is_file($file)) {
                unlink($file);
            }
        }
    };
    expect($call(['action' => 'install'], 'prod')['state'] === 'committed', '协议表安装失败');
    $session = ['session_id' => bin2hex(random_bytes(16)), 'owner_id' => bin2hex(random_bytes(16)), 'client_id' => 'demo-device',
        'node_id' => 'demo-store', 'principal' => 'demo-store', 'protocol' => 5, 'expiry' => 86400, 'clean_start' => false];
    foreach (['session_open', 'session_close'] as $action) {
        expect($call(['action' => $action, 'cause' => 'normal'] + $session, 'prod')['state'] === 'committed', '无法建立已关闭的协议会话：' . $action);
    }
    $primary = $sync->connection();
    $standby = $sync->standby();
    $expire = $primary->prepare("UPDATE type_mqtt_sessions SET expires_at = clock_timestamp() - interval '1 day' WHERE id = ?");
    $expire->execute([$session['session_id']]);
    expect($expire->rowCount() === 1, '缺少目标协议会话');
    $snapshot = static function (PDO $connection): array {
        $tables = $connection->query("SELECT tablename FROM pg_tables WHERE schemaname = 'public' AND starts_with(tablename, 'type_mqtt_') ORDER BY tablename")->fetchAll(PDO::FETCH_COLUMN);
        $hashes = [];
        foreach ($tables as $table) {
            $rows = $connection->query('SELECT row_to_json(t)::text FROM "' . str_replace('"', '""', $table) . '" t')->fetchAll(PDO::FETCH_COLUMN);
            sort($rows, SORT_STRING);
            $hashes[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }
        return $hashes;
    };
    $before = $snapshot($primary);
    expect(isset($before['type_mqtt_sessions']) && $snapshot($standby) === $before, '会话原件尚未同步到备库');
    foreach (['install', 'session_open', 'session_save', 'session_close', 'session_terminate', 'session_recover',
        'node_open', 'node_fence', 'quota_apply', 'retain_clear', 'accept', 'complete', 'shared_drop', 'will_accept'] as $action) {
        $response = $call(['action' => $action] + $session);
        expect($response['state'] === 'rejected' && $response['reason'] === 0x87 && ($response['value']['error'] ?? '') === 'demo_readonly',
            'Demo 存储写入未按约定拒绝：' . $action);
    }
    foreach (['resource_list', 'resource_detail', 'node_statistics', 'session_statistics'] as $action) {
        $response = $call(['action' => $action, 'resource' => 'sessions', 'id' => $session['session_id'], 'authorization' => ['all_metadata' => true]]);
        expect($response['state'] === 'committed', 'Demo 存储读取失败：' . $action);
    }
    $operation = bin2hex(random_bytes(16));
    $target = $sync->connection();
    $target->prepare("SELECT set_config('application_name', ?, false)")->execute(['type_mqtt_' . $operation]);
    $pid = (int)$target->query('SELECT pg_backend_pid()')->fetchColumn();
    $cleanup = $call(['action' => 'cleanup', 'operation_id' => $operation]);
    expect($cleanup['state'] === 'unknown' && $cleanup['released'] === true, 'Demo 缺少精确清理回执');
    $backend = $primary->prepare('SELECT COUNT(*) FROM pg_stat_activity WHERE pid = ?');
    $backend->execute([$pid]);
    expect((int)$backend->fetchColumn() === 0, '目标后端仍在运行');
    expect($snapshot($primary) === $before && $snapshot($standby) === $before, 'Demo 操作改变了协议数据或清除了过期会话');
}
