<?php

declare(strict_types=1);

/** 编码测试输入，独立于 Broker 实现。 */
function mqttField(string $value): string
{
    return pack('n', strlen($value)) . $value;
}

/** 独立编码 MQTT 可变长度整数；调用方提供协议允许范围内的值。 */
function mqttLength(int $value): string
{
    $bytes = '';
    do {
        $byte = $value % 128;
        $value = intdiv($value, 128);
        $bytes .= chr($value > 0 ? $byte | 128 : $byte);
    } while ($value > 0);
    return $bytes;
}

/** 构造 MQTT 3.1.1 或 5 的线协议 CONNECT；keepalive 单位为秒，properties 为已编码 MQTT 5 属性。 */
function mqttConnect(int $version, string $id = 'wire-client', int $keepalive = 10, string $properties = '', string $password = 'mqtt-test-secret'): string
{
    $payload = mqttField('MQTT') . chr($version) . "\xc2" . pack('n', $keepalive)
        . ($version === 5 ? mqttLength(strlen($properties)) . $properties : '')
        . mqttField($id) . mqttField('example') . mqttField($password);
    return "\x10" . mqttLength(strlen($payload)) . $payload;
}

/** @return resource */
function mqttSocket(int $port, ?string $certificate = null, string $peer = '127.0.0.1'): mixed
{
    $options = $certificate === null ? [] : ['ssl' => ['cafile' => $certificate, 'verify_peer' => true,
        'verify_peer_name' => true, 'peer_name' => $peer, 'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT]];
    $socket = @stream_socket_client(($certificate === null ? 'tcp' : 'tls') . '://127.0.0.1:' . $port, $errno, $error, 3, STREAM_CLIENT_CONNECT, stream_context_create($options));
    expect(is_resource($socket), 'MQTT 客户端连接失败：' . $errno . ' ' . $error);
    stream_set_timeout($socket, 3);
    return $socket;
}

/** 逐段读完整报文；只在报文开始前的真实EOF返回空串，错误保留读取阶段与流状态。 */
function mqttRead(mixed $socket): string
{
    $first = fread($socket, 1);
    if ($first === false || $first === '') {
        expect($first === '' && feof($socket), 'MQTT 首字节读取失败：type=' . get_debug_type($first)
            . ' metadata=' . json_encode(array_intersect_key(stream_get_meta_data($socket), array_flip(['timed_out', 'blocked', 'eof', 'unread_bytes']))));
        return '';
    }
    $wire = $first;
    $length = 0;
    $multiplier = 1;
    do {
        $byte = fread($socket, 1);
        if ($byte === false || $byte === '') {
            throw new RuntimeException('MQTT 响应长度不完整：prefix=' . bin2hex($wire) . ' type=' . get_debug_type($byte)
                . ' metadata=' . json_encode(array_intersect_key(stream_get_meta_data($socket), array_flip(['timed_out', 'blocked', 'eof', 'unread_bytes']))));
        }
        $wire .= $byte;
        $value = ord($byte);
        $length += ($value & 127) * $multiplier;
        $multiplier *= 128;
        expect($multiplier <= 268435456, 'MQTT 响应变长整数越界');
    } while (($value & 128) !== 0);
    while ($length > 0) {
        $chunk = fread($socket, $length);
        if ($chunk === false || $chunk === '') {
            throw new RuntimeException('MQTT 响应正文不完整：prefix=' . bin2hex(substr($wire, 0, 8)) . ' remaining=' . $length . ' type=' . get_debug_type($chunk)
                . ' metadata=' . json_encode(array_intersect_key(stream_get_meta_data($socket), array_flip(['timed_out', 'blocked', 'eof', 'unread_bytes']))));
        }
        $wire .= $chunk;
        $length -= strlen($chunk);
    }
    return $wire;
}

/**
 * 处理测试连接短写，直到报文字节全部发送；连接错误使测试失败，所有权仍归调用者。
 *
 * @param resource $socket
 */
function mqttWrite(mixed $socket, string $bytes): void
{
    $offset = 0;
    while ($offset < strlen($bytes)) {
        $written = fwrite($socket, substr($bytes, $offset));
        expect(is_int($written) && $written > 0, 'MQTT 测试输入写入失败');
        $offset += $written;
    }
}

/**
 * 读取成功且无历史会话的 CONNACK，并核验对应协议版本的确认布局。
 *
 * @param resource $socket
 */
function mqttAck(mixed $socket, int $version): string
{
    $ack = mqttRead($socket);
    expect(strlen($ack) >= 4 && ord($ack[0]) === 0x20 && ord($ack[2]) === 0 && ord($ack[3]) === 0, 'MQTT CONNECT 未成功：' . bin2hex($ack));
    expect($version !== 4 || $ack === "\x20\x02\x00\x00", 'MQTT 3.1.1 CONNACK 携带其他版本属性');
    return $ack;
}

/** 以固定头和独立编码的剩余长度包装 MQTT 正文字节，用于构造预期线协议数据。 */
function mqttPacket(int $header, string $body): string
{
    return chr($header) . mqttLength(strlen($body)) . $body;
}

/** 构造指定版本的 QoS 0 发布报文，MQTT 5 属性由调用者提供编码后的字节。 */
function mqttPublish(int $version, string $topic, string $payload, string $properties = ''): string
{
    return mqttPacket(0x30, mqttField($topic) . ($version === 5 ? mqttLength(strlen($properties)) . $properties : '') . $payload);
}
