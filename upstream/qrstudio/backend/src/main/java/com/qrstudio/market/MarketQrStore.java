package com.qrstudio.market;

import com.qrstudio.qrconfig.entity.QrConfig;
import com.qrstudio.qrconfig.entity.QrConfigDisplayField;
import com.qrstudio.qrconfig.entity.QrConfigOperationLog;
import com.qrstudio.qrconfig.entity.QrConfigTargetRecord;
import java.util.Collection;
import java.util.List;

/**
 * jdy2-market: MG —— 市场口对二维码表的全部读写，都在「当前租户库」（TenantContext）里进行。
 *
 * <p>单独抽一层接口是为了单测：qrstudio 没有 H2 / 内存库依赖，测试用按企业分区的内存实现，
 * 才能真正验证跨企业隔离、幂等、停用→启用精确还原；线上实现 {@link MybatisMarketQrStore} 复用上游的 Mapper 和签码服务。</p>
 */
public interface MarketQrStore {

    /** 未删除的配置，按 id 升序；不存在（或属于别的企业库）的 id 直接不出现在结果里。 */
    List<QrConfig> findConfigsByIds(Collection<Long> ids);

    /** 未删除、来源系统在给定集合里的配置。 */
    List<QrConfig> findConfigsBySystemIds(Collection<String> systemIds);

    /** 未删除的展示字段，按 sort_order。 */
    List<QrConfigDisplayField> findDisplayFields(long configId);

    /** 未删除的「查看单条」绑定记录（原始模式导出用，kit 据此提示并去掉）。 */
    List<QrConfigTargetRecord> findTargetRecords(long configId);

    /**
     * 按幂等标识查配置，**包括已软删的**（client_request_id 唯一索引不区分删除状态）。
     * @return null = 没有；正数 = 未删除的配置 id；负数 = 已删除（-id）
     */
    Long findIdByClientRequestId(String clientRequestId);

    /** 企业库里 cube_main 数据源的 id（租户迁移 V1 自带这一行）。 */
    long requireCubeDataSourceId();

    /** 插入后回填 id。 */
    void insertConfig(QrConfig config);

    void insertDisplayField(QrConfigDisplayField field);

    /** 按乐观锁更新（状态、修改人、时间）；版本不对返回 false。成功后 config.version 为新版本。 */
    boolean updateConfig(QrConfig config);

    /** 入口码签一张短码并登记全局路由（字段码不在这里签，打印取码时按记录补签）。 */
    void issueEntryCode(QrConfig config);

    /** 照上游 QrConfigService.remove：子表软删、码失效并在提交后删路由、写删除日志、主表软删。 */
    boolean deleteConfig(QrConfig config, String operatorId, String operatorName);

    /** 该配置最近一条操作日志（按 id 倒序），没有返回 null。 */
    QrConfigOperationLog latestOperationLog(long configId);

    /** 功能没开通而锁着（{@link QrModuleLock}）。 */
    boolean moduleLocked(long configId);

    void recordOperation(long configId, String action, String operatorId, String operatorName, String summary);
}
