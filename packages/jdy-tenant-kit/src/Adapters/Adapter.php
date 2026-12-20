<?php

namespace Jdy2\TenantKit\Adapters;

/**
 * 不在租户库里的对象（数据工厂、AI 小工具、消息、单据转换、二维码、示例数据）的读写适配器（M3 §3.5）。
 *
 * kit 不依赖 Laravel、不发 HTTP：每个适配器通过一个 Port 接口读写对应服务，Port 由 installer（MI）用各服务的内部口实现，
 * 单测用内存替身。适配器只负责「原始数据 ↔ 可移植对象」的转换、键分配、安装顺序与补偿记录。
 *
 * 导出两步（Portabilizer 调）：
 *   prepare()  读原始对象、分配业务键（必须先于租户库对象编码：看板引用数据流、表单绑定 AI 小工具、打印引用二维码）；
 *   export()   把原始对象编码成可移植对象放进包。
 * 安装（PackageInstaller 调）：phase()=pre 的在 MergeApplier 之前装（AI 小工具：表单的 toolId 要先有），post 的在之后装。
 * 每个写操作返回一条补偿记录 {adapter, op, ...}，undo() 逆操作（卸载、回滚都用）。
 */
interface Adapter
{
    /** 可移植对象类型（PortablePackage::DIRS 的键） */
    public function type(): string;

    /** pre = 合并前装；post = 合并后装 */
    public function phase(): string;

    /** 1 = 首批；2 = 二批（受 MARKET_OBJECTS_BATCH2_ENABLED 控制，由调用方判断） */
    public function batch(): int;

    public function prepare(ExportContext $ctx): void;

    public function export(ExportContext $ctx): void;

    /**
     * 安装本类型的全部对象。成功的对象写进 $ctx->installed（业务键 → 目标逻辑键），补偿记录写进 $ctx->journal；
     * 单个对象失败记 $ctx->errors 后继续（这些对象都是非关键步骤，M3 §4.3）。
     */
    public function install(InstallContext $ctx): void;

    /** 逆操作一条补偿记录；返回说明，null = 无需操作 */
    public function undo(array $entry): ?string;
}
