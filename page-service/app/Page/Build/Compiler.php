<?php

namespace App\Page\Build;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * 把一份页面源码交给编译程序（toolchain/compile.mjs）：自检 + 编译，回一段 JSON。
 * 源码不可信，所以编译程序不在 php-fpm 的进程里跑、也不用 php-fpm 的身份：
 *   socket   服务器上用。连 systemd 的 unix socket，systemd 每来一个连接拉起一个编译进程
 *            （单独的低权限用户、没有网络、文件系统只读、限内存和时间，见 22-page-service.sh），
 *            请求写进去、关掉写的一头、读到对方关闭为止。
 *   process  本机和自动测试用。直接起 node，没有上面那些限制。
 * 编译程序本身也不执行源码（只解析、转换），沙箱是第二道。
 */
class Compiler
{
    /**
     * @param  list<string>  $sourceKeys  清单里数据源的名字（自检要对 sdk.query('名字')）
     * @return array{ok: bool, errors: list<array{line: int|null, column: int|null, rule: string, message: string}>, js: string|null, css: string|null, used_sources: list<string>}
     */
    public function compile(string $source, array $sourceKeys): array
    {
        $payload = json_encode(['source' => $source, 'sources' => array_values($sourceKeys)], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($payload === false) {
            throw new BuildUnavailable('源码没法交给编译程序');
        }
        $raw = config('page.build.driver') === 'socket' ? $this->viaSocket($payload) : $this->viaProcess($payload);
        $data = json_decode($raw, true);
        if (! is_array($data) || ! array_key_exists('ok', $data) || ! is_array($data['errors'] ?? null)) {
            Log::warning('page.build.bad_reply', ['bytes' => strlen($raw)]);
            throw new BuildUnavailable('编译程序没有回结果');
        }

        $errors = [];
        foreach ($data['errors'] as $e) {
            if (! is_array($e)) {
                continue;
            }
            $errors[] = [
                'line' => isset($e['line']) && is_numeric($e['line']) ? (int) $e['line'] : null,
                'column' => isset($e['column']) && is_numeric($e['column']) ? (int) $e['column'] : null,
                'rule' => (string) ($e['rule'] ?? 'compile'),
                'message' => mb_substr((string) ($e['message'] ?? ''), 0, 500),
            ];
        }
        // 编译程序自己坏了（不是源码的问题）：按不可用算，别把内部错误当成「源码第几行有问题」存下来
        foreach ($errors as $e) {
            if ($e['rule'] === 'internal' || $e['rule'] === 'input') {
                Log::warning('page.build.internal', ['message' => $e['message']]);
                throw new BuildUnavailable('编译程序出错了');
            }
        }

        $js = is_string($data['js'] ?? null) ? $data['js'] : null;
        $css = is_string($data['css'] ?? null) ? $data['css'] : '';
        if ($errors === [] && ($data['ok'] !== true || $js === null || $js === '')) {
            throw new BuildUnavailable('编译程序没有回结果');
        }
        if ($errors === [] && strlen($js) > (int) config('page.build.max_js_bytes')) {
            $errors[] = ['line' => null, 'column' => null, 'rule' => 'size', 'message' => '页面编出来太大了，拆小一点或者少写一些'];
        }
        if ($errors === [] && strlen($css) > (int) config('page.build.max_css_bytes')) {
            $errors[] = ['line' => null, 'column' => null, 'rule' => 'size', 'message' => '页面的样式太大了'];
        }

        return [
            'ok' => $errors === [],
            'errors' => $errors,
            'js' => $errors === [] ? $js : null,
            'css' => $errors === [] ? $css : null,
            'used_sources' => array_values(array_filter((array) ($data['used_sources'] ?? []), 'is_string')),
        ];
    }

    /** 运行库现在是哪个版本（build-runtime.mjs 写的 dist/current.json）。没构建过返回 null。 */
    public function runtimeVersion(): ?string
    {
        $file = rtrim((string) config('page.build.toolchain'), '/\\').'/dist/current.json';
        if (! is_file($file)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($file), true);
        $version = is_array($data) ? (string) ($data['version'] ?? '') : '';

        return preg_match('/^[0-9A-Za-z._-]{1,32}$/', $version) === 1 ? $version : null;
    }

    private function viaProcess(string $payload): string
    {
        $dir = (string) config('page.build.toolchain');
        $process = new Process([(string) config('page.build.node'), $dir.DIRECTORY_SEPARATOR.'compile.mjs'], $dir, null, $payload, (float) config('page.build.timeout'));
        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            throw new BuildUnavailable('编译超时了');
        } catch (Throwable $e) {
            Log::warning('page.build.process_failed', ['error' => $e->getMessage()]);
            throw new BuildUnavailable('编译程序没起来');
        }
        if (! $process->isSuccessful()) {
            Log::warning('page.build.process_exit', ['code' => $process->getExitCode(), 'stderr' => mb_substr($process->getErrorOutput(), 0, 500)]);
            throw new BuildUnavailable('编译程序没起来');
        }

        return $process->getOutput();
    }

    private function viaSocket(string $payload): string
    {
        $timeout = (float) config('page.build.timeout');
        $path = (string) config('page.build.socket');
        $errno = 0;
        $errstr = '';
        $conn = @stream_socket_client('unix://'.$path, $errno, $errstr, 3.0);
        if ($conn === false) {
            Log::warning('page.build.socket_connect', ['errno' => $errno, 'error' => $errstr]);
            throw new BuildUnavailable('编译程序没起来');
        }
        try {
            $deadline = microtime(true) + $timeout;
            stream_set_timeout($conn, (int) ceil($timeout));
            $sent = 0;
            $length = strlen($payload);
            while ($sent < $length) {
                $n = @fwrite($conn, substr($payload, $sent, 65536));
                if ($n === false || $n === 0) {
                    throw new BuildUnavailable('编译程序没有收下源码');
                }
                $sent += $n;
            }
            // 关掉写的一头：编译程序读到结尾才开始干活
            stream_socket_shutdown($conn, STREAM_SHUT_WR);

            $limit = (int) config('page.build.max_js_bytes') + (int) config('page.build.max_css_bytes') + 1024 * 1024;
            $out = '';
            while (! feof($conn)) {
                $chunk = fread($conn, 65536);
                if ($chunk === false) {
                    break;
                }
                if ($chunk === '') {
                    $meta = stream_get_meta_data($conn);
                    if (! empty($meta['timed_out']) || microtime(true) > $deadline) {
                        throw new BuildUnavailable('编译超时了');
                    }

                    continue;
                }
                $out .= $chunk;
                if (strlen($out) > $limit) {
                    throw new BuildUnavailable('编译结果太大了');
                }
                if (microtime(true) > $deadline) {
                    throw new BuildUnavailable('编译超时了');
                }
            }

            return $out;
        } finally {
            fclose($conn);
        }
    }
}
