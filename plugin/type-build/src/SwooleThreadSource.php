<?php

declare(strict_types=1);

namespace Type\Build;

/** 为官方 Swoole 6.3.1 线程/协程运行时保留必要的 TypeApp 生命周期适配。 */
final class SwooleThreadSource
{
    public const REFERENCE = '16a1cec6f3f76f36af59e3d7c2bb0b2631a42a5c';

    public const ARCHIVE_SHA256 = '0c5eb790ca61ef236e7f5fbd3249ce9f1a4ea8a30123cb530d2480485f31d1ec';

    /**
     * 只修改固定的 Swoole 6.3.1 源码副本。
     * 官方 Thread 构造器、join、getResult 和参数传递直接复用，不再注入私有线程 ABI。
     *
     * @return array<string, array{before: string, after: string}>
     */
    public function apply(string $directory): array
    {
        $hashes = [
            'ext-src/swoole_thread.cc' => '5252844f27317e95a91c5650c4dca66369a1654bd7d1dce17d8355320ca17c93',
            'ext-src/swoole_coroutine.cc' => '0ac0157a6c81e4b10bf204376e2023b3a32b6e30894737e7fdbcfe1a536bc675',
            'ext-src/php_swoole.cc' => 'c9ea2c2b351c06b49032b09b4f15533e51975b0990c24933acaf1fc4016a37ae',
            'ext-src/php_swoole_private.h' => '6d611c999f4255a707191f70f6936c922e2e35324bccea416511f15ef86fcb1b',
        ];
        $contents = [];
        foreach ($hashes as $file => $hash) {
            $path = $directory . '/' . $file;
            if (!is_file($path) || is_link($path) || hash_file('sha256', $path) !== $hash) {
                throw new \RuntimeException('Swoole 6.3.1 线程适配需要固定原文：' . $file);
            }
            $contents[$file] = (string)file_get_contents($path);
        }

        $thread = $contents['ext-src/swoole_thread.cc'];
        $thread = $this->replace($thread, <<<'CPP'
static std::atomic<size_t> thread_num(1);
CPP, <<<'CPP'
static std::atomic<size_t> thread_num(1);

// Publish TypeApp's completion state during the thread-local cleanup phase.
// The official join() remains the blocking owner-side operation and may still
// wait for other thread-local destructors.
struct TypeAppThreadCompletion {
    std::shared_ptr<Thread> thread;
    int status = 0;

    ~TypeAppThreadCompletion() {
        thread_num.fetch_sub(1);
        if (thread) {
            thread->exit(status);
        }
    }
};

static thread_local std::unique_ptr<TypeAppThreadCompletion> typeapp_thread_completion;
CPP);
        $thread = $this->replace($thread, <<<'CPP'
    thread->enter();
    ts_resource(0);
CPP, <<<'CPP'
    typeapp_thread_completion = std::make_unique<TypeAppThreadCompletion>();
    typeapp_thread_completion->thread = thread;
    thread->enter();
    ts_resource(0);
CPP);
        $thread = $this->replace($thread, <<<'CPP'
    if (php_request_startup() != SUCCESS) {
        EG(exit_status) = 1;
        goto _startup_error;
    }
CPP, <<<'CPP'
    if (php_request_startup() != SUCCESS) {
        // 请求启动失败也必须执行关闭阶段，避免线程局部资源跨越 TSRM 清理边界。
        php_request_shutdown(nullptr);
        EG(exit_status) = 1;
        goto _startup_error;
    }
CPP);
        $thread = $this->replace($thread, <<<'CPP'
    const int exit_status = EG(exit_status);
    swoole_thread_clean(false);
    ts_free_thread();
    thread_num.fetch_sub(1);
    // Publish the result only after RSHUTDOWN and TSRM cleanup, including
    // detached workers. is_alive() acquires this completion barrier.
    thread->exit(exit_status);
CPP, <<<'CPP'
    const int exit_status = EG(exit_status);
    swoole_thread_clean(false);
    ts_free_thread();
    // The completion marker publishes the exit state during thread cleanup.
    typeapp_thread_completion->status = exit_status;
CPP);
        $thread = $this->replace($thread, <<<'CPP'
void ArrayItem::fetch(zval *return_value) const {
    switch (type) {
CPP, <<<'CPP'
void ArrayItem::fetch(zval *return_value) const {
    switch (type) {
    case IS_NULL:
        RETVAL_NULL();
        break;
CPP);
        $contents['ext-src/swoole_thread.cc'] = $thread;

        $contents['ext-src/swoole_coroutine.cc'] = $this->coroutineInterruptSource($contents['ext-src/swoole_coroutine.cc']);
        $contents['ext-src/php_swoole_private.h'] = $this->replace(
            $contents['ext-src/php_swoole_private.h'],
            'void php_swoole_coroutine_minit(int module_number);',
            "void php_swoole_coroutine_minit(int module_number);\nvoid php_swoole_coroutine_mshutdown();"
        );
        $contents['ext-src/php_swoole.cc'] = $this->replace(
            $contents['ext-src/php_swoole.cc'],
            '    php_swoole_runtime_mshutdown();',
            "    php_swoole_coroutine_mshutdown();\n    php_swoole_runtime_mshutdown();"
        );

        $report = [];
        foreach ($contents as $file => $content) {
            $path = $directory . '/' . $file;
            if (file_put_contents($path, $content) !== strlen($content)) {
                throw new \RuntimeException('无法保存 Swoole 6.3.1 线程适配：' . $file);
            }
            $report[$file] = ['before' => $hashes[$file], 'after' => hash('sha256', $content)];
        }
        return $report;
    }

    /** Zend 中断回调属于进程级状态，线程激活时不能反复覆盖并保存自身。 */
    private function coroutineInterruptSource(string $source): string
    {
        $source = $this->replace(
            $source,
            '    PHPContext *task = PHPCoroutine::get_context();',
            '    PHPContext *task = PHPCoroutine::is_activated() ? PHPCoroutine::get_context() : nullptr;'
        );
        $source = $this->replace(
            $source,
            "    /* replace interrupt function */\n    orig_interrupt_function = zend_interrupt_function;\n    zend_interrupt_function = coro_interrupt_function;",
            "#ifndef SW_THREAD\n    /* replace interrupt function */\n    orig_interrupt_function = zend_interrupt_function;\n    zend_interrupt_function = coro_interrupt_function;\n#endif"
        );
        $source = $this->replace(
            $source,
            '    zend_interrupt_function = orig_interrupt_function;',
            "#ifndef SW_THREAD\n    zend_interrupt_function = orig_interrupt_function;\n#endif"
        );
        $source = $this->replace(
            $source,
            'void php_swoole_coroutine_minit(int module_number) {',
            "void php_swoole_coroutine_minit(int module_number) {\n#ifdef SW_THREAD\n    orig_interrupt_function = zend_interrupt_function;\n    zend_interrupt_function = coro_interrupt_function;\n#endif"
        );
        return $this->replace(
            $source,
            'void php_swoole_coroutine_rinit() {',
            <<<'CPP'
void php_swoole_coroutine_mshutdown() {
#ifdef SW_THREAD
    if (zend_interrupt_function == coro_interrupt_function) {
        zend_interrupt_function = orig_interrupt_function;
    }
    orig_interrupt_function = nullptr;
#endif
}

void php_swoole_coroutine_rinit() {
CPP
        );
    }

    private function replace(string $source, string $before, string $after): string
    {
        if (substr_count($source, $before) !== 1) {
            throw new \RuntimeException('Swoole 6.3.1 原文替换位置不唯一，拒绝继续');
        }
        return str_replace($before, $after, $source);
    }
}
