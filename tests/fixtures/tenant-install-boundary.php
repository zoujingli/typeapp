<?php

declare(strict_types=1);

use Type\Testing\Process;
use TypeApp\Release\UpgradeBaseline;

require_once dirname(__DIR__, 2) . '/tools/release/UpgradeBaseline.php';

/** 用已发布的旧程序生成真实旧库，逐次验证候选命令拒绝访问后原数据保持完整。 */
function verifyTenantInstallBoundary(string $program, string $driver, string $work, array $environment): array
{
    $platform = match (PHP_OS_FAMILY) {
        'Darwin' => 'macos-arm64',
        'Linux' => in_array(php_uname('m'), ['aarch64', 'arm64'], true) ? 'linux-arm64' : 'linux-x64',
        default => throw new RuntimeException('发布矩阵不包含当前平台'),
    };
    $directory = dirname(__DIR__, 2) . '/build/upgrade-baseline';
    $baseline = UpgradeBaseline::verify($directory, $platform, $driver);
    $legacy = $work . '/old';
    $current = $work . '/new';
    expect(mkdir($legacy, 0700) && mkdir($current, 0700), '无法准备两个独立程序目录');
    if ($driver === 'sqlite') {
        $environment['DB_SQLITE_FILE'] = $work . '/legacy.sqlite';
    }
    $oldEnvironment = array_replace($environment, [
        'APP_ENV' => UpgradeBaseline::definition()['environment'], 'APP_BASE_PATH' => $legacy,
        'APP_ADMIN_PASSWORD' => bin2hex(random_bytes(24)), 'APP_CUSTOMER_PASSWORD' => bin2hex(random_bytes(24)),
    ]);
    $result = (new Process([$directory . '/' . $baseline['file'], 'app:install', 'operator', '平台管理员',
        'customer', '客户管理员', '旧版测试客户'], $legacy, $oldEnvironment))->wait(60);
    expect($result->successful(), '公开旧版未能在专用库中初始化');
    $data = json_decode($result->stdout, true, 64, JSON_THROW_ON_ERROR)['data'];
    expect(is_string($data['tenant_id'] ?? null) && $data['tenant_id'] !== '', '旧版初始化未产生客户');
    $database = $driver === 'sqlite' ? new PDO('sqlite:' . $environment['DB_SQLITE_FILE'])
        : new PDO($driver . ':host=' . $environment['DB_HOST'] . ';port=' . $environment['DB_PORT'] . ';dbname=' . $environment['DB_DATABASE'],
            $environment['DB_USERNAME'], $environment['DB_PASSWORD']);
    $snapshot = static function () use ($database, $driver): array {
        $catalog = match ($driver) {
            'mysql' => 'SHOW TABLES',
            'pgsql' => 'SELECT tablename FROM pg_tables WHERE schemaname = current_schema()',
            default => "SELECT name FROM sqlite_schema WHERE type = 'table'",
        };
        $hashes = [];
        foreach ($database->query($catalog)->fetchAll(PDO::FETCH_COLUMN) as $table) {
            expect(preg_match('/^[a-z0-9_]+$/D', $table) === 1, '基线含非预期的表名');
            $quote = $driver === 'mysql' ? '`' : '"';
            $rows = $database->query('SELECT * FROM ' . $quote . $table . $quote)->fetchAll(PDO::FETCH_ASSOC);
            $encoded = array_map(static fn (array $row): string => serialize($row), $rows);
            sort($encoded, SORT_STRING);
            $hashes[$table] = hash('sha256', serialize($encoded));
        }
        ksort($hashes);
        return $hashes;
    };
    $before = $snapshot();
    expect(isset($before['type_migrations'], $before['admin_roles'], $before['customer_roles']), '旧库未包含版本与人员授权数据');
    $environment['APP_ENV'] = 'prod';
    $environment['APP_BASE_PATH'] = $current;
    foreach ([
        [['app:install', 'platform-root', '平台超管'], 1, 'TYPE_MIGRATION_NOT_EMPTY'],
        [['app:upgrade', '--dry-run'], 70, 'TYPE_MIGRATION_CHANGED'],
        [['app:upgrade'], 70, 'TYPE_MIGRATION_CHANGED'],
        [['migrate', 'up'], 70, 'TYPE_MIGRATION_CHANGED'],
    ] as [$arguments, $exit, $error]) {
        $result = (new Process([$program, ...$arguments], $current, $environment))->wait(60);
        expect($result->exitCode === $exit && !$result->timedOut && str_contains($result->stderr, $error),
            '候选未按固定基线的迁移契约拒绝命令 ' . implode(' ', $arguments));
        expect($snapshot() === $before && !is_file($current . '/public/index.html'), '拒绝旧安装后数据或前端发生变化');
    }
    return $baseline;
}
