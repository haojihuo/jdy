<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * 审批域里 $this->foo() 调的方法必须真实存在。
 *
 * 这条测试是拿真事换来的：syncFormData 里一直调着 editableFieldIdsFor()，
 * 而那个方法在早先的重构里被换成了 writePermissionsFor()，调用点没跟着改。
 * PHP 要跑到那一行才报 undefined method，而这条路径又被上游吞掉了错误，
 * 结果是审批人改的数据一直没进快照，直到条件分支按旧值选错了节点才暴露。
 *
 * 项目里没有静态分析，这里用一次源码扫描把这类「重构后留下的孤立调用」挡在提交前。
 */
class WorkflowDomainSelfCallsTest extends TestCase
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
     * app/Domain/Workflow 下的类：文件路径 → 完全限定类名。
     *
     * @return array<string, class-string>
     */
    private function domainClasses(): array
    {
        $dir = app_path('Domain/Workflow');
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

        $this->assertNotEmpty($classes, '没有扫到任何审批域的类，扫描逻辑可能失效了');

        return $classes;
    }
}
