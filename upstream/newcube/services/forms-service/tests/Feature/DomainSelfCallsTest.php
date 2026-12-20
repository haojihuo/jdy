<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * app/Domain 下 $this->foo() 调的方法必须真实存在。
 *
 * 这条测试是拿真事换来的：workflow-service 那边有个方法在重构里被改了名，
 * 调用点没跟着改，PHP 要跑到那一行才报 undefined method，而那条路径的错误
 * 又被上游吞掉了，结果审批人改的数据一直没进快照，直到流程按旧值选错节点才暴露。
 * 本服务同样是「跨服务调用失败容易被静默」的地方，所以一并加上这道扫描。
 */
class DomainSelfCallsTest extends TestCase
{
    public function test_domain_classes_have_no_calls_to_missing_own_methods(): void
    {
        $missing = [];

        foreach ($this->domainClasses() as $file => $class) {
            $src = (string) file_get_contents($file);

            // 只认 $this->name( 这种直接调用；$this->prop->name( 后面跟的是 ->，匹配不到
            preg_match_all('/\$this->([a-zA-Z_][a-zA-Z0-9_]*)\s*\(/', $src, $m);

            foreach (array_unique($m[1]) as $method) {
                if (! method_exists($class, $method)) {
                    $missing[] = $class.'::'.$method.'()';
                }
            }
        }

        $this->assertSame([], $missing, '调用了不存在的方法：'.implode('、', $missing));
    }

    /**
     * app/Domain 下的类：文件路径 → 完全限定类名。
     *
     * @return array<string, class-string>
     */
    private function domainClasses(): array
    {
        $dir = app_path('Domain');
        $this->assertDirectoryExists($dir);

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir));
        $classes = [];

        foreach ($files as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $src = (string) file_get_contents($file->getPathname());
            if (! preg_match('/^namespace\s+([^;]+);/m', $src, $ns)) {
                continue;
            }
            // 行首匹配，避免把注释或字符串里的 class 当成声明
            if (! preg_match('/^(?:final\s+|abstract\s+|readonly\s+)*class\s+([a-zA-Z_]\w*)/m', $src, $cls)) {
                continue;
            }

            $fqcn = trim($ns[1]).'\\'.$cls[1];
            if (class_exists($fqcn)) {
                $classes[$file->getPathname()] = $fqcn;
            }
        }

        $this->assertNotEmpty($classes, '没有扫到任何 Domain 类，扫描逻辑可能失效了');

        return $classes;
    }
}
