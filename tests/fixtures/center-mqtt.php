<?php

declare(strict_types=1);

use Type\Mqtt\Client;
use Type\Mqtt\Message;
use Type\Mqtt\ProtocolError;
use Type\Testing\Process;

require_once __DIR__ . '/platform-mqtt-access.php';

/** 设备与应用使用 API 签发的身份，通过同一同步后端交换真实 MQTT 5 消息。 */
function verifyCenterMqtt(array $command, array $environment, string $work, Closure $request, string $platform, array $first, array $second, string $owner, string $scenario): void
{
    [$port, $ca, $key] = tenantMqttEndpoint($work);
    $environment += ['IOT_MQTT_PORT' => (string)$port, 'IOT_MQTT_CERTIFICATE' => $ca, 'IOT_MQTT_PRIVATE_KEY' => $key, 'IOT_MQTT_NODE_ID' => 'center-test'];
    $cluster = $scenario === 'reassignment';
    $environment['IOT_MQTT_CLUSTERED'] = $cluster ? 'true' : 'false';
    successful([...$command, 'center:mqtt-install'], $work, $environment);
    $tenant = $first['tenant']['id'];
    $prefix = '/t/' . $tenant . '/center';
    $enrollment = $request('POST', '/platform/enrollments', ['id' => bin2hex(random_bytes(16)), 'tenant_id' => $tenant, 'name' => '通信批次',
        'capacity' => 1, 'register_expires_at' => time() + 3600], $platform, 201)['data'];
    $registered = $request('POST', '/public/devices/register', ['id' => bin2hex(random_bytes(16)), 'tenant_id' => $tenant,
        'device_id' => bin2hex(random_bytes(16)), 'name' => '温度探头', 'code' => $enrollment['code']], '', 201)['data'];
    $app = $request('POST', $prefix . '/applications', ['id' => bin2hex(random_bytes(16)), 'name' => '采集应用'], $owner, 201)['data'];
    $device = $registered['device'];
    $topics = $registered['credential']['topics'];
    $grantPath = $prefix . '/applications/' . $app['application']['id'] . '/devices/' . $device['id'];
    $grant = $request('POST', $grantPath, ['version' => 0, 'ownership_id' => $device['ownership_id'], 'receive' => true, 'send' => true, 'subscribe' => true], $owner)['data']['grant'];
    // 旧连接断开后，持久撤权仍可能在 Broker 中执行；只有公开发布状态生效才允许复用同一 Client ID。
    $waitPublication = static function () use ($request, $prefix, $app, $owner): array {
        $until = microtime(true) + 20;
        $publication = [];
        do {
            $publication = $request('GET', $prefix . '/applications/' . $app['application']['id'], [], $owner)['data']['application']['publication'];
            if (($publication['status'] ?? '') === 'effective') {
                return $publication;
            }
            usleep(100000);
        } while (microtime(true) < $until);
        throw new RuntimeException('应用通信授权撤权未完成：' . json_encode($publication, JSON_THROW_ON_ERROR));
    };
    $client = static fn (array $identity, ?int $endpoint = null): Client => new Client('127.0.0.1', $endpoint ?? $port, $identity['client_id'], $identity['username'], $identity['password'], $ca);
    $node = new Process([...$command, 'center:mqtt'], $work, $environment);
    $peer = null;
    $peerPort = $port;
    $reader = $client($app['credential']);
    $awaitNode = static function (Process $process, string $name) use ($request, $platform): void {
        $until = microtime(true) + 12;
        do {
            if (!$process->running()) {
                $stats = json_decode(trim($process->stdout()), true);
                throw new RuntimeException($name . ' 提前退出 ' . json_encode(array_intersect_key(is_array($stats) ? $stats : [],
                    array_flip(['observationFailures', 'nodeFailures', 'invalidationFailures', 'nodeGeneration'])), JSON_THROW_ON_ERROR) . ' ' . $process->stderr());
            }
            $nodes = $request('GET', '/platform/broker/nodes', [], $platform);
            if ((array_column($nodes['items'], 'state', 'node_id')[$name] ?? '') === 'reporting') {
                return;
            }
            usleep(100000);
        } while (microtime(true) < $until);
        throw new RuntimeException($name . ' 未在期限内上报心跳');
    };
    try {
        $awaitNode($node, 'center-test');
        if ($cluster) {
            do {
                $peerPort = tenantMqttPort();
            } while ($peerPort === $port);
            $peer = new Process([...$command, 'center:mqtt'], $work, array_replace($environment, ['IOT_MQTT_PORT' => (string)$peerPort, 'IOT_MQTT_NODE_ID' => 'center-peer']));
            $awaitNode($peer, 'center-peer');
        }
        $source = $client($registered['credential'], $peerPort);
        try {
            expect(!$source->connect(false), '设备首次接入意外恢复旧会话');
        } catch (ProtocolError $error) {
            throw new RuntimeException(sprintf('设备首次接入被拒绝，CONNACK 0x%02x', $error->reason), previous: $error);
        }
        expect($source->subscribe($topics['subscribe'], 1) === 1, '设备未获得精确下行订阅');
        $source->close();
        expect($source->connect(false), '设备重连未返回 Session Present');
        $payload = random_bytes(24);
        $source->publish(new Message($topics['publish'], $payload, qos: 1, retain: true));
        expect(!$reader->connect(false) && $reader->subscribe($topics['publish'], 1) === 1, '采集应用无法订阅设备上行');
        $retained = $reader->receive(5);
        expect(($retained['message']->retain ?? false) && $retained['message']->topic === $topics['publish']
            && $retained['message']->payload === $payload, '未收到相同字节的 retained 上行');
        $reader->acknowledge($retained['receipt']);
        $down = random_bytes(24);
        $reader->publish(new Message($topics['subscribe'], $down, qos: 1, retain: true));
        $received = $source->receive(5);
        expect(($received['message']->payload ?? null) === $down && $received['message']->topic === $topics['subscribe'], '恢复的订阅未收到下行');
        $source->acknowledge($received['receipt']);
        if ($scenario === 'communication') {
            $request('POST', $grantPath, ['ownership_id' => $device['ownership_id'], 'version' => $grant['version'],
                'receive' => false, 'send' => false, 'subscribe' => false], $owner);
            expectCenterDisconnect($reader);
            $waitPublication();
            $fresh = $client($app['credential']);
            try {
                $fresh->connect(false);
                expectCenterDenied(static fn () => $fresh->subscribe($topics['publish'], 1));
            } finally {
                $fresh->stop();
            }
        } else {
            $target = $second['tenant']['id'];
            $targetToken = $request('POST', '/t/' . $target . '/system/auth/login', ['login' => 'root-user', 'password' => $second['credential']['password']])['data']['accessToken'];
            $path = '/platform/devices/' . $device['id'];
            $version = $request('GET', $path, [], $platform)['data']['version'];
            $transfer = $request('POST', $path . '/usage/reassign', ['id' => bin2hex(random_bytes(16)), 'version' => $version, 'target_tenant_id' => $target], $platform, 202)['data'];
            expect($transfer['requires_store'] && $transfer['status'] === 'isolating', '转配没有进入协议资源隔离');
            expectCenterDisconnect($source);
            $until = microtime(true) + 30;
            do {
                $transfer = $request('POST', '/platform/reassignments/' . $transfer['id'], ['action' => 'advance', 'version' => $transfer['version']], $platform)['data'];
                if ($transfer['status'] === 'awaiting_acceptance') {
                    break;
                }
                usleep(100000);
            } while (microtime(true) < $until);
            expect($transfer['status'] === 'awaiting_acceptance' && $transfer['retained']['publish']['state'] === 'absent'
                && $transfer['retained']['subscribe']['state'] === 'absent', '旧归属的双向 retained 未清理');
            $accept = ['id' => bin2hex(random_bytes(16)), 'action' => 'accept', 'version' => $transfer['version']];
            $targetPath = '/t/' . $target . '/center/reassignments/' . $transfer['id'];
            $request('POST', $targetPath, $accept, $owner, 401);
            $accepted = $request('POST', $targetPath, $accept, $targetToken)['data'];
            expect($accepted['operation']['status'] === 'completed' && $accepted['credential']['topics']['subscribe'] !== $topics['subscribe']
                && $request('POST', $targetPath, $accept, $targetToken)['data']['credential'] === null, '新归属未独立签发一次性凭据');
            $previous = $client($registered['credential']);
            $current = $client($accepted['credential'], $peerPort);
            try {
                expectCenterDenied(static fn () => $previous->connect(false));
                $previousPeer = $client($registered['credential'], $peerPort);
                try {
                    expectCenterDenied(static fn () => $previousPeer->connect(false));
                } finally {
                    $previousPeer->stop();
                }
                expect(!$current->connect(false) && $current->subscribe($accepted['credential']['topics']['subscribe'], 1) === 1, '目标客户未取得全新可用会话');
                expectCenterDenied(static fn () => $current->subscribe($topics['subscribe'], 1));
            } finally {
                $previous->stop();
                $current->stop();
            }
        }
        $source->stop();
        $reader->stop();
        expect($peer === null || $peer->stop(5)->successful(), 'Center 第二节点未正常停止');
        expect($node->stop(5)->successful(), 'Center 节点未正常停止：' . $node->stderr());
    } finally {
        $reader->stop();
        if (isset($source)) {
            $source->stop();
        }
        $peer?->stop();
        $node->stop();
    }
}

/** 只有认证或授权拒绝能证明旧能力已撤销。 */
function expectCenterDenied(Closure $operation): void
{
    try {
        $operation();
    } catch (ProtocolError $error) {
        expect(in_array($error->reason, [0x86, 0x87], true), '收到非授权原因的 MQTT 拒绝：' . $error->reason);
        return;
    }
    throw new RuntimeException('已撤销的 MQTT 操作仍可执行');
}

/** 旧连接必须在预算内由节点关闭。 */
function expectCenterDisconnect(Client $client): void
{
    $until = microtime(true) + 5;
    do {
        try {
            $client->receive(0.1);
        } catch (ProtocolError $error) {
            expect(in_array($error->reason, [0x87, 0x8e], true), '旧连接收到错误的 MQTT 原因码');
            return;
        } catch (RuntimeException $error) {
            expect($error->getMessage() === 'mqtt_client_disconnected', '旧连接未按预期断开：' . $error->getMessage());
            return;
        }
    } while (microtime(true) < $until);
    throw new RuntimeException('旧连接未在时限内断开');
}
