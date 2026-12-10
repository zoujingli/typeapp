<?php

declare(strict_types=1);

namespace TypeTests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/support.php';

/**
 * 内置模块通过内容、机器类型和适配身份核验，不能用占位文件替代原生扩展。
 * @internal
 * @coversNothing
 */
final class BundledSwooleTest extends TestCase
{
    /** 核验入仓模块及许可材料的摘要、原生文件格式和机器类型与清单一致。 */
    public function testCommittedModulesHaveTheDeclaredContentAndMachineTypes(): void
    {
        $directory = dirname(__DIR__, 2) . '/plugin/type-build/resources/swoole';
        $manifest = json_decode(file_get_contents($directory . '/manifest.json'), true, 32, JSON_THROW_ON_ERROR);
        foreach ($manifest['patches'] as $adapter => $digest) {
            self::assertSame($digest, hash_file('sha256', dirname($directory, 2) . '/src/' . $adapter . '.php'), $adapter);
        }
        $machines = ['Darwin-arm64-8.5.12-zts' => 0x100000C, 'Darwin-arm64-8.5.10-zts' => 0x100000C, 'Linux-arm64-8.5.10-zts' => 183,
            'Linux-x64-8.5.10-zts' => 62, 'Windows-x64-8.5.10-zts' => 0x8664];
        self::assertSame(['Darwin-arm64-8.5.12-zts'], array_keys($manifest['modules']));
        self::assertSame(
            ['Darwin-arm64-8.5.10-zts', 'Linux-arm64-8.5.10-zts', 'Linux-x64-8.5.10-zts', 'Windows-x64-8.5.10-zts'],
            array_keys($manifest['legacy-modules'] ?? [])
        );
        foreach (array_merge($manifest['modules'], $manifest['legacy-modules'] ?? []) as $target => $module) {
            $file = $directory . '/' . $module['file'];
            self::assertSame($module['sha256'], hash_file('sha256', $file), $target);
            $header = file_get_contents($file, false, null, 0, 4096);
            if (str_starts_with($target, 'Linux-')) {
                self::assertSame("\x7fELF\x02\x01", substr($header, 0, 6));
                self::assertSame($machines[$target], unpack('v', substr($header, 18, 2))[1]);
            } elseif (str_starts_with($target, 'Darwin-')) {
                self::assertSame("\xcf\xfa\xed\xfe", substr($header, 0, 4));
                self::assertSame($machines[$target], unpack('V', substr($header, 4, 4))[1]);
            } else {
                self::assertSame('MZ', substr($header, 0, 2));
                $offset = unpack('V', substr($header, 60, 4))[1];
                self::assertSame("PE\0\0", substr($header, $offset, 4));
                self::assertSame($machines[$target], unpack('v', substr($header, $offset + 4, 2))[1]);
            }
        }
        foreach ($manifest['licenses'] as $file => $sha256) {
            self::assertSame($sha256, hash_file('sha256', $directory . '/' . $file), $file);
        }
    }

    /** 验证内置资源选择拒绝缺失、篡改、错误 ABI 和过期源码适配。 */
    public function testSelectionRejectsCorruptionMissingFilesWrongAbiAndStalePatches(): void
    {
        $root = dirname(__DIR__, 2);
        $work = $root . '/build/bundled swoole-' . bin2hex(random_bytes(6));
        $directory = $work . '/resources/swoole';
        $relative = 'fixture/php-8.5.10-zts/swoole.so';
        self::assertTrue(mkdir(dirname($directory . '/' . $relative), 0700, true));
        $manifest = json_decode(file_get_contents($root . '/plugin/type-build/resources/swoole/manifest.json'), true, 32, JSON_THROW_ON_ERROR);
        // 使用当前源码适配身份构造受控模块夹具。入仓模块清单可能保留旧发布资源，
        // 不能让其历史版本字段决定本测试的正向选择路径。
        $manifest['swoole'] = '6.3.1';
        $manifest['source']['reference'] = \Type\Build\SwooleThreadSource::REFERENCE;
        foreach (['SwooleThreadSource', 'SwooleHttpSource', 'SwooleSocketSource'] as $patch) {
            $manifest['patches'][$patch] = hash_file('sha256', $root . '/plugin/type-build/src/' . $patch . '.php');
        }
        if (PHP_OS_FAMILY === 'Windows') {
            $manifest['patches']['SwooleWindowsSource'] = hash_file('sha256', $root . '/plugin/type-build/src/SwooleWindowsSource.php');
        }
        $architecture = match (strtolower(php_uname('m'))) {
            'arm64', 'aarch64' => 'arm64',
            'amd64', 'x86_64', 'x64' => 'x64',
            default => php_uname('m'),
        };
        $target = PHP_OS_FAMILY . '-' . $architecture . '-' . PHP_VERSION . (PHP_ZTS ? '-zts' : '-nts');
        $manifest['modules'] = [$target => ['file' => $relative, 'sha256' => hash('sha256', 'controlled-module'),
            'verification' => ['source' => $manifest['source']['reference'], 'swoole' => $manifest['swoole']]]];
        try {
            self::assertTrue(mkdir($work . '/src', 0700));
            foreach (['BundledSwoole', 'SwooleThreadSource', 'SwooleHttpSource', 'SwooleSocketSource', 'SwooleWindowsSource'] as $class) {
                self::assertTrue(copy($root . '/plugin/type-build/src/' . $class . '.php', $work . '/src/' . $class . '.php'));
            }
            $this->assertRejected($work, '缺少内置 Swoole 清单');
            file_put_contents($directory . '/' . $relative, 'controlled-module');
            file_put_contents($directory . '/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
            [$status, $stdout, $stderr] = $this->select($work);
            self::assertSame(0, $status, $stderr);
            $selected = json_decode($stdout, true, 32, JSON_THROW_ON_ERROR);
            self::assertSame(realpath($directory . '/' . $relative), $selected['file']);
            self::assertSame(realpath($directory . '/manifest.json'), $selected['manifest']);
            // 版本字符串相同仍可能是旧开发快照，不能只更新全局适配摘要就复用旧模块。
            foreach (['source' => str_repeat('0', 40), 'swoole' => '6.2.4'] as $field => $value) {
                $invalid = $manifest;
                $invalid['modules'][$target]['verification'][$field] = $value;
                file_put_contents($directory . '/manifest.json', json_encode($invalid, JSON_THROW_ON_ERROR));
                $this->assertRejected($work, '源码或运行版本已过期');
            }
            $invalid = $manifest;
            $invalid['source']['reference'] = str_repeat('0', 40);
            file_put_contents($directory . '/manifest.json', json_encode($invalid, JSON_THROW_ON_ERROR));
            $this->assertRejected($work, '源码或运行版本已过期');
            $invalid = $manifest;
            unset($invalid['swoole'], $invalid['modules'][$target]['verification']['swoole']);
            file_put_contents($directory . '/manifest.json', json_encode($invalid, JSON_THROW_ON_ERROR));
            $this->assertRejected($work, '源码或运行版本已过期');
            file_put_contents($directory . '/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
            file_put_contents($directory . '/' . $relative, 'corrupted-module');
            $this->assertRejected($work, '摘要不一致');
            unlink($directory . '/' . $relative);
            $this->assertRejected($work, '缺失');
            file_put_contents($directory . '/' . $relative, 'controlled-module');
            $invalid = $manifest;
            $invalid['modules'] = [];
            file_put_contents($directory . '/manifest.json', json_encode($invalid, JSON_THROW_ON_ERROR));
            $this->assertRejected($work, 'PHP ABI');
            $patches = ['SwooleThreadSource', 'SwooleHttpSource', 'SwooleSocketSource'];
            if (PHP_OS_FAMILY === 'Windows') {
                $patches[] = 'SwooleWindowsSource';
            }
            foreach ($patches as $patch) {
                $invalid = $manifest;
                $invalid['patches'][$patch] = str_repeat('0', 64);
                file_put_contents($directory . '/manifest.json', json_encode($invalid, JSON_THROW_ON_ERROR));
                $this->assertRejected($work, '源码适配不一致');
            }
            $invalid = $manifest;
            $invalid['modules'][$target]['file'] = '../outside.so';
            file_put_contents($directory . '/manifest.json', json_encode($invalid, JSON_THROW_ON_ERROR));
            $this->assertRejected($work, '路径');
        } finally {
            \removeTestDirectory($work);
        }
    }

    /** 在独立组件副本中调用同一入口，不能借用已加载的主仓类或注入其他资源路径。 */
    private function select(string $component): array
    {
        return \execute([PHP_BINARY, '-n', '-d', 'display_errors=stderr', '-r',
            'require $argv[1]; echo json_encode((new Type\Build\BundledSwoole())->select(), JSON_THROW_ON_ERROR);',
            $component . '/src/BundledSwoole.php'], dirname($component));
    }

    private function assertRejected(string $component, string $message): void
    {
        [$status, $stdout, $stderr] = $this->select($component);
        self::assertNotSame(0, $status, '内置模块不匹配时必须拒绝');
        self::assertSame('', $stdout);
        self::assertStringContainsString($message, $stderr);
    }
}
