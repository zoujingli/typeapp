<?php

declare(strict_types=1);

use Type\Mqtt\Client;
use Type\Mqtt\ProtocolError;
use Type\Testing\Process;

require_once __DIR__ . '/mqtt-wire.php';

/** 为本轮回环节点签发 TLS 证书，并选择可用端口。 */
function tenantMqttEndpoint(string $work): array
{
    $config = $work . '/tls.cnf';
    $certificate = $work . '/server.pem';
    $keyFile = $work . '/server.key';
    file_put_contents($config, "[req]\ndistinguished_name=dn\nx509_extensions=server\n[dn]\n[server]\nsubjectAltName=IP:127.0.0.1\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,digitalSignature,keyEncipherment,keyCertSign\nextendedKeyUsage=serverAuth\n");
    $options = ['config' => $config, 'private_key_bits' => 2048, 'digest_alg' => 'sha256'];
    $key = openssl_pkey_new($options);
    $csr = openssl_csr_new(['commonName' => '127.0.0.1'], $key, $options);
    $signed = openssl_csr_sign($csr, null, $key, 1, $options);
    expect($signed !== false && openssl_x509_export_to_file($signed, $certificate)
        && openssl_pkey_export_to_file($key, $keyFile) && chmod($keyFile, 0600), '无法准备 TLS 证书');
    return [tenantMqttPort(), $certificate, $keyFile];
}

function tenantMqttPort(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    expect(is_resource($socket), '无法分配 MQTT 测试端口');
    $port = (int)substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    return $port;
}

/** 使用当前安装的平台账号管理节点，通过受信 TLS 连接观察消息投递与凭据轮换。 */
function verifyPlatformMqttAccess(array $command, array $environment, string $work, Closure $request, string $token): void
{
    [$port, $certificate, $keyFile] = tenantMqttEndpoint($work);
    $password = bin2hex(random_bytes(24));
    $rotated = bin2hex(random_bytes(24));
    $environment = array_replace($environment, [
        'BROKER_CLIENT_USERNAME' => 'example', 'BROKER_CLIENT_PASSWORD' => $password,
        'BROKER_TOPIC_PREFIX' => 'candidate/', 'BROKER_NODE_ID' => 'candidate-node',
        'BROKER_LISTEN' => '127.0.0.1', 'BROKER_PORT' => (string)$port,
        'BROKER_PLAINTEXT' => 'false', 'BROKER_CERTIFICATE' => $certificate, 'BROKER_PRIVATE_KEY' => $keyFile,
    ]);
    $client = static fn (string $id, string $secret): Client => new Client('127.0.0.1', $port, $id, 'example', $secret, caFile: $certificate, sessionExpiry: 0);
    $node = new Process([...$command, 'broker:run'], $work, $environment);
    $old = $client('old', $password);
    $new = $client('new', $rotated);
    $stale = $client('stale', $password);
    try {
        $deadline = microtime(true) + 12;
        do {
            expect($node->running(), '协议节点退出：' . $node->stderr());
            $nodes = $request('GET', '/platform/broker/nodes', [], $token);
            if (($nodes['items'][0]['state'] ?? '') === 'reporting') {
                break;
            }
            usleep(50000);
        } while (microtime(true) < $deadline);
        expect(($nodes['items'][0]['node_id'] ?? '') === 'candidate-node' && $nodes['items'][0]['state'] === 'reporting', '协议节点未就绪');
        $access = '/platform/broker/access';
        $principals = $request('GET', $access . '/principals', [], $token);
        expect(count($principals['items']) === 1 && $principals['items'][0]['login'] === 'example', '节点未登记引导主体');
        $principal = $principals['items'][0];
        expect(!$old->connect(true) && $old->subscribe('candidate/messages', 0) === 0, '节点未授权 TLS 订阅');
        $payload = random_bytes(24);
        $writer = mqttSocket($port, $certificate);
        try {
            mqttWrite($writer, mqttConnect(4, 'publisher', password: $password));
            mqttAck($writer, 4);
            mqttWrite($writer, mqttPublish(4, 'candidate/messages', $payload));
            mqttWrite($writer, "\xc0\0");
            expect(mqttRead($writer) === "\xd0\0", '节点未确认发布者仍在线');
        } finally {
            fclose($writer);
        }
        $received = $old->receive(3);
        expect(($received['message']->payload ?? null) === $payload && $received['message']->topic === 'candidate/messages', 'TLS 消息内容不一致');
        $publication = $request('POST', $access . '/principals/' . $principal['id'], [
            'name' => $principal['name'], 'enabled' => 1, 'rotate' => 1, 'password' => $rotated,
            'expected_version' => $principals['current_version'], 'grants' => $principal['grants'],
        ], $token)['data'];
        expect($publication['tightening'] === true, '轮换未登记为授权收紧');
        $deadline = microtime(true) + 5.2;
        $closed = false;
        do {
            try {
                $old->receive(0.1);
            } catch (ProtocolError $error) {
                expect(in_array($error->reason, [0x87, 0x8E], true), '撤权时协议拒绝原因不符');
                $closed = true;
            } catch (RuntimeException $error) {
                expect($error->getMessage() === 'mqtt_client_disconnected', '撤权未关闭旧连接');
                $closed = true;
            }
        } while (!$closed && microtime(true) < $deadline);
        expect($closed && $node->running(), '节点未在期限内撤销旧连接');
        try {
            $stale->connect(true);
            throw new RuntimeException('旧口令仍能认证');
        } catch (ProtocolError $error) {
            expect(in_array($error->reason, [0x86, 0x87], true), '旧口令认证的拒绝原因错误');
        }
        expect(!$new->connect(true) && $new->subscribe('candidate/messages', 0) === 0, '新凭据未生效');
        $new->stop();
        $stopped = $node->stop(5);
        expect($stopped->successful(), '协议节点未正常停止：' . json_encode(['exit' => $stopped->exitCode,
            'signal' => $stopped->signal, 'timed_out' => $stopped->timedOut], JSON_THROW_ON_ERROR) . ' ' . $stopped->stderr);
    } finally {
        $old->stop();
        $new->stop();
        $stale->stop();
        $node->stop();
    }
}
