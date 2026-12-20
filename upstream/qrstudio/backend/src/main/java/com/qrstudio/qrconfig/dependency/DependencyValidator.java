package com.qrstudio.qrconfig.dependency;

/**
 * 按数据源适配器实现的依赖校验器。
 */
public interface DependencyValidator {

    /** 适配器编码，对应 {@code qr_data_source.adapter_code}。 */
    String adapterCode();

    /**
     * 校验配置依赖是否可用。
     *
     * @param input 配置快照
     * @param auth 当前管理端 Authorization
     * @param companyId 当前企业 ID
     * @param userId 当前用户 ID（按人过滤；后台复检可为 null）
     * @param cache 批量校验时的远程结果缓存，单次校验可传新实例
     */
    DependencyCheckResult validate(
            DependencyCheckInput input,
            String auth,
            Long companyId,
            Long userId,
            DependencyLookupCache cache);
}
