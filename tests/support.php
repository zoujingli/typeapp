<?php

declare(strict_types=1);
use Type\Build\BuildPlatform;
use Type\Build\BundledSwoole;
use Type\Testing\Process;

// 测试故障仍保留消息与调用位置；参数不能泄漏凭据或延长 PDO 生命周期，阻塞专用数据库清理。
ini_set('zend.exception_ignore_args', '1');

/** 独立消费者固定主仓工具链版本；开发版本同时约束源码提交，构建入口再次核验。 */
function testToolchainVersion(string $component): string
{
    static $lock = null;
    $lock ??= json_decode(file_get_contents(dirname(__DIR__) . '/toolchain.lock.json'), true, 512, JSON_THROW_ON_ERROR);
    if (!in_array($component, ['typephp', 'phpx'], true) || !is_string($lock[$component]['version'] ?? null)) {
        throw new RuntimeException('测试需要有效的工具链组件版本：' . $component);
    }
    $version = $lock[$component]['version'];
    if (str_starts_with($version, 'dev-')) {
        $reference = $lock[$component]['reference'] ?? null;
        expect(is_string($reference) && preg_match('/^[a-f0-9]{40}$/D', $reference) === 1, '开发工具链需要固定源码提交：' . $component);
        return $version . '#' . $reference;
    }
    return $version;
}

/** 独立消费者使用根 Composer 的 Swoole 最低版本，避免验证入口继续固定历史版本。 */
function testSwooleVersion(): string
{
    static $version;
    if ($version === null) {
        $composer = json_decode((string)file_get_contents(dirname(__DIR__) . '/composer.json'), true, 32, JSON_THROW_ON_ERROR);
        $constraint = $composer['require']['ext-swoole'] ?? null;
        if (!is_string($constraint)
            || preg_match('/>=\s*([0-9]+(?:\.[0-9]+){1,2})/', $constraint, $matches) !== 1) {
            throw new RuntimeException('测试需要有效的 Composer Swoole 版本约束');
        }
        $version = $matches[1];
    }
    return $version;
}

/**
 * 为禁网独立消费者提供主仓已经核验的 Composer 包缓存。
 *
 * 包元数据取自主仓锁文件，只将下载来源改为本地镜像并关闭符号链接。
 * 保留 source.reference，避免 path 仓库重新生成参考值破坏工具链身份校验。
 * 第一方组件仍由调用者显式提供；消费者复制安装后独立编译。
 *
 * @return list<array{type: string, package: array<string, mixed>}> composer package 仓库列表
 */
function localComposerRepositories(string $root): array
{
    $lock = json_decode((string)file_get_contents($root . '/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
    $installed = require $root . '/vendor/composer/installed.php';
    $packages = [];
    foreach (array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []) as $package) {
        if (($package['dist']['type'] ?? '') === 'path') {
            continue;
        }
        $name = $package['name'];
        $reference = $package['source']['reference'] ?? $package['dist']['reference'] ?? null;
        $path = $root . '/vendor/' . $name;
        expect(is_file($path . '/composer.json') && !is_link($path), '离线包镜像缺失或不是独立目录：' . $name);
        expect(($installed['versions'][$name]['reference'] ?? null) === $reference
            && ($installed['versions'][$name]['pretty_version'] ?? null) === $package['version'], '离线包镜像身份与锁文件不符：' . $name);
        $package['dist'] = ['type' => 'path', 'url' => $path, 'reference' => $reference];
        $package['transport-options'] = ['symlink' => false, 'relative' => false];
        $packages[] = ['type' => 'package', 'package' => $package];
    }
    return $packages;
}

/**
 * 捕获两个输出流，避免子进程因管道写满而互相等待。
 *
 * @param null|array<string,string> $environment 显式子进程环境；null 继承控制器环境
 */
function execute(array $command, ?string $directory = null, ?array $environment = null): array
{
    $stdout = tmpfile();
    $stderr = tmpfile();
    if ($stdout === false || $stderr === false) {
        throw new RuntimeException('无法创建进程输出缓冲');
    }
    try {
        $process = proc_open($command, [0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], 1 => $stdout, 2 => $stderr], $pipes, $directory, $environment);
        if (!is_resource($process)) {
            throw new RuntimeException('无法运行验证进程');
        }
        $status = proc_close($process);
        rewind($stdout);
        rewind($stderr);

        return [$status, stream_get_contents($stdout), stream_get_contents($stderr)];
    } finally {
        fclose($stdout);
        fclose($stderr);
    }
}

/**
 * 要求测试前提或观察结果为真；失败消息由调用者提供，不应包含凭据。
 *
 * @throws RuntimeException 条件不成立
 */
function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** 仅删除调用者本轮创建的目录；Windows Git 对象先解除只读属性，不跟随链接。 */
function removeTestDirectory(string $directory): void
{
    expect(is_dir($directory) && !is_link($directory), '测试清理需要已拥有的真实目录');
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        $path = $entry->getPathname();
        if ($entry->isDir() && !$entry->isLink()) {
            expect(rmdir($path), '无法清理测试子目录');
        } else {
            if (PHP_OS_FAMILY === 'Windows' && !$entry->isLink()) {
                expect(chmod($path, 0600), '无法解除测试文件只读属性');
            }
            expect(unlink($path), '无法清理测试文件');
        }
    }
    expect(rmdir($directory), '无法清理测试目录');
}

/** 为隔离外部服务的测试哨兵生成当前平台可执行入口；PHP 正文不含开始标签。 */
function writeTestPhpCommand(string $path, string $code): void
{
    if (PHP_OS_FAMILY === 'Windows') {
        static $launcher = null;
        if ($launcher === null) {
            $compiler = getenv('SystemRoot') . '/Microsoft.NET/Framework64/v4.0.30319/csc.exe';
            expect(is_file($compiler), 'Windows 测试命令需要系统 .NET Framework C# 编译器');
            $build = dirname(__DIR__) . '/build/test-launcher-' . bin2hex(random_bytes(6));
            expect(mkdir($build, 0700), '无法创建测试入口编译目录');
            try {
                successful([realpath($compiler), '/nologo', '/target:exe', '/optimize+', '/out:command.exe', realpath(__DIR__ . '/fixtures/PhpCommand.cs')], $build);
                $launcher = file_get_contents($build . '/command.exe');
                expect(is_string($launcher) && $launcher !== '', '无法读取测试入口');
            } finally {
                removeTestDirectory($build);
            }
        }
        expect(file_put_contents($path . '.php', "<?php\n" . $code) !== false, '无法写入测试命令');
        expect(file_put_contents($path . '.php-binary', PHP_BINARY) !== false, '无法写入测试 PHP 路径');
        expect(file_put_contents($path . '.exe', $launcher) !== false, '无法写入 Windows 测试入口');
    } else {
        expect(file_put_contents($path, "#!/usr/bin/env php\n<?php\n" . $code) !== false && chmod($path, 0755), '无法写入测试入口');
    }
}

/** 前置本轮哨兵目录，保留 Windows 不区分大小写的 Path，并避免重复环境键。 */
function testCommandEnvironment(string $directory, array $environment): array
{
    $original = '';
    foreach ($environment as $key => $value) {
        if ($key === 'PATH' || (PHP_OS_FAMILY === 'Windows' && strcasecmp($key, 'PATH') === 0)) {
            $original = $value;
            unset($environment[$key]);
        }
    }
    $environment['PATH'] = $directory . PATH_SEPARATOR . $original;
    return $environment;
}

/** 本地 Git 夹具 URL；Windows 盘符属于路径，不能被解释为远端主机。 */
function testGitFileUrl(string $path): string
{
    $path = str_replace('\\', '/', $path);
    return 'file://' . (preg_match('/^[A-Za-z]:\//D', $path) === 1 ? '/' : '') . $path;
}

/** 路径须先经realpath解析；只接受指定目录中的后代，不接受目录自身或同名前缀的兄弟目录。 */
function testPathIsWithin(string $path, string $directory): bool
{
    // 仅规范化盘符或UNC路径；Unix文件名中的反斜杠不能误当作目录边界。
    if (preg_match('/^[A-Za-z]:/', $directory) === 1 || str_starts_with($directory, '\\\\')) {
        $path = str_replace('\\', '/', $path);
        $directory = str_replace('\\', '/', $directory);
    }
    return str_starts_with($path, rtrim($directory, '/') . '/');
}

/** @param list<array<string, mixed>> $menus @return list<string> */
function menuPaths(array $menus): array
{
    $paths = [];
    foreach ($menus as $menu) {
        if (isset($menu['path']) && is_string($menu['path'])) {
            $paths[] = $menu['path'];
        }
        if (isset($menu['children']) && is_array($menu['children'])) {
            $paths = [...$paths, ...menuPaths($menu['children'])];
        }
    }
    return $paths;
}

/** @param list<array<string, mixed>> $menus @return list<string> */
function menuLeafPaths(array $menus): array
{
    $paths = [];
    foreach ($menus as $menu) {
        if (isset($menu['children']) && is_array($menu['children']) && $menu['children'] !== []) {
            $paths = [...$paths, ...menuLeafPaths($menu['children'])];
            continue;
        }
        if (isset($menu['path']) && is_string($menu['path'])) {
            $paths[] = $menu['path'];
        }
    }
    return $paths;
}

/**
 * 执行参数数组并要求零退出码，成功时返回标准输出。
 *
 * @param list<string> $command
 * @param null|array<string,string> $environment 显式子进程环境；null 继承控制器环境
 * @throws RuntimeException 命令执行失败
 */
function successful(array $command, ?string $directory = null, ?array $environment = null): string
{
    [$status, $stdout, $stderr] = execute($command, $directory, $environment);
    expect($status === 0, '验证进程失败：' . implode(' ', $command) . "\n" . $stdout . $stderr);

    return $stdout;
}

/**
 * 把本轮受控模块路径并入子进程环境。Process 会整表替换环境，不能依赖宿主继承。
 *
 * @param array<string, string> $environment
 * @return array<string, string>
 */
function controlledRuntimeEnvironment(array $environment): array
{
    foreach (['TYPE_SWOOLE_MODULE', 'TYPE_CURL_MODULE', 'TYPE_NATIVE_PHP_INI', 'COMPOSER_CACHE_DIR', 'COMPOSER_DISABLE_NETWORK'] as $key) {
        $value = getenv($key);
        if (is_string($value) && $value !== '') {
            $environment[$key] = $value;
        }
    }
    return $environment;
}

/**
 * 将已选共享运行库复制到独立消费者的运行目录，移走或禁读源码时仍能按原摘要加载。
 *
 * @return array{file:string,sha256:string} 相对消费者根的显式模块声明
 */
function independentSwooleModule(string $work): array
{
    $override = getenv('TYPE_SWOOLE_MODULE');
    $source = is_string($override) && is_file($override) ? $override : (new BundledSwoole())->select()['file'];
    $relative = 'runtime/' . (PHP_OS_FAMILY === 'Windows' ? 'php_swoole.dll' : 'swoole.so');
    $sha256 = hash_file('sha256', $source);
    expect(mkdir($work . '/runtime', 0700) && copy($source, $work . '/' . $relative)
        && hash_file('sha256', $work . '/' . $relative) === $sha256, '无法保留独立消费者的原运行库字节');
    return ['file' => $relative, 'sha256' => $sha256];
}

/** @return array<int,array{parent: int, state: string}> 保留僵尸状态；可按PPID筛选，观察失败不能等同于进程归零。 */
function unixProcessStates(?int $parent = null): array
{
    expect(($parent === null || $parent > 0) && in_array(PHP_OS_FAMILY, ['Darwin', 'Linux'], true), '进程观察需要明确Unix进程身份');
    $process = new Process(['ps', '-A', '-o', 'pid=,ppid=,stat=']);
    try {
        $result = $process->wait(2);
        expect($result->successful() && trim($result->stdout) !== '', '不能确认子进程清单：进程观察失败');
        $children = [];
        foreach (explode("\n", trim($result->stdout)) as $line) {
            expect(preg_match('/^\s*([1-9][0-9]*)\s+([0-9]+)\s+(\S+)\s*$/D', $line, $match) === 1, '进程观察格式不符');
            if ($parent === null || (int)$match[2] === $parent) {
                $children[(int)$match[1]] = ['parent' => (int)$match[2], 'state' => $match[3]];
            }
        }
        ksort($children, SORT_NUMERIC);
        return $children;
    } finally {
        $process->stop();
    }
}

/**
 * 验证原生产物并构造启动参数；隔离模式仅用于 Linux chroot，要求目录不含 PHP CLI 或 vendor。
 *
 * @param list<string> $environmentKeys 隔离提权时明确保留的环境变量名
 * @return list<string>
 */
function nativeCommand(string $target, bool $isolated = false, array $environmentKeys = []): array
{
    $target = realpath($target);
    expect($target !== false, '原生产物或隔离目录不存在');
    if ($isolated) {
        expect(PHP_OS_FAMILY === 'Linux', 'chroot隔离验收仅适用于Linux，其他平台须运行各自的干净部署测试');
        expect(is_file($target . '/app/type-app'), '隔离目录缺少命令产物');
        expect(is_file($target . '/app/php.ini') && is_dir($target . '/app/php.d'), '隔离目录缺少明确运行配置');
        expect(!is_file($target . '/usr/local/bin/php') && !is_dir($target . '/app/vendor'), '隔离目录不应包含 PHP CLI 或业务源码');
        $prefix = [];
        if (posix_geteuid() !== 0) {
            $prefix = ['sudo', '-n'];
            if ($environmentKeys !== []) {
                $prefix[] = '--preserve-env=' . implode(',', $environmentKeys);
            }
        }

        return [...$prefix, 'env', 'PHPRC=/app/php.ini', 'PHP_INI_SCAN_DIR=/app/php.d', 'chroot', $target, '/app/type-app'];
    }
    if (!class_exists(BuildPlatform::class)) {
        // 格式校验不应要求主仓未使用的数据库或Redis扩展；独立控制器复用同一轻量校验类。
        $verifier = dirname(__DIR__) . '/plugin/type-build/src/BuildPlatform.php';
        expect(is_file($verifier), '独立验收控制器缺少原生格式校验类');
        require_once $verifier;
    }
    (new BuildPlatform())->assertArtifact($target);

    $nativeIni = getenv('TYPE_NATIVE_PHP_INI');
    if ($nativeIni !== false) {
        $scanDirectory = dirname($nativeIni) . DIRECTORY_SEPARATOR . 'php.d';
        expect(is_file($nativeIni) && is_dir($scanDirectory), '显式原生运行配置缺失');
        if (PHP_OS_FAMILY === 'Windows') {
            // Windows 没有可靠的 env 前缀命令；写入本进程环境，execute/proc_open 子进程继承。
            putenv('PHPRC=' . $nativeIni);
            putenv('PHP_INI_SCAN_DIR=' . $scanDirectory);

            return [$target];
        }

        return ['env', 'PHPRC=' . $nativeIni, 'PHP_INI_SCAN_DIR=' . dirname($nativeIni) . '/php.d', $target];
    }

    return [$target];
}

/** 镜像仅由本项目的 scratch 打包脚本产生，测试不拉取外部镜像。 */
function cleanRuntimeCommand(string $image): array
{
    expect(preg_match('/^type-app-clean-test:[0-9-]+$/D', $image) === 1, '隔离镜像不属于本次验证');
    return ['docker', 'run', '--rm', '--pull=never', '--network=none', '--read-only', '--cap-drop=ALL', '--security-opt=no-new-privileges', '--tmpfs', '/tmp:rw,nosuid,nodev,size=16m', $image];
}
