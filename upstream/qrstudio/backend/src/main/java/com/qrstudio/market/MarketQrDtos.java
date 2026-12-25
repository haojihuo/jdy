package com.qrstudio.market;

import com.fasterxml.jackson.annotation.JsonIgnoreProperties;
import com.fasterxml.jackson.annotation.JsonInclude;
import com.fasterxml.jackson.annotation.JsonProperty;
import java.util.ArrayList;
import java.util.List;

/**
 * jdy2-market: MG —— 市场内部口的请求 / 可移植对象形状。
 *
 * <p>可移植二维码配置（包内 {@code qrcodes/*.json} 一项）刻意不含：企业 id、创建人 / 修改人、自增 id（只出现在
 * {@code key = "qr:<源 id>"} 里，供打印模板的 {@code qr:*} 引用重映射）、幂等标识、数据源 id、版本号、扫码次数、
 * 绑定的业务记录（「查看单条」用途整条不导出）。系统 / 栏目引用用 kit RefRegistry 认识的键名
 * {@code sourceSystemId / sourceColumnId}，由 installer 在导入前换成目标企业的 id；字段 id、字段 code 不重映射（04 结论）。</p>
 */
public final class MarketQrDtos {

    private MarketQrDtos() {
    }

    /** 导出格式版本：以后改形状就升版本，导入端按版本兼容。 */
    public static final String FORMAT = "jdy2.qrstudio.qr-config/v1";
    /** 原始模式（kit QrCodePort 用）：snake_case 原始行，真实 id，由 kit 自己做可移植化。 */
    public static final String RAW_FORMAT = "jdy2.qrstudio.qr-config.raw/v1";

    @JsonIgnoreProperties(ignoreUnknown = true)
    public static class RawCreateRequest {
        public java.util.Map<String, Object> config;
        public Boolean enable;
        @JsonProperty("idempotency_key")
        public String idempotencyKey;
    }

    @JsonIgnoreProperties(ignoreUnknown = true)
    @JsonInclude(JsonInclude.Include.ALWAYS)
    public static class PortableQrConfig {
        public String key;
        public String name;
        public String generationMode;
        public String purpose;
        public String sourceSystemId;
        public String sourceSystemName;
        /** = qr_config.source_form_id（CUBE 的 column_id，二维码前端叫 formId）。 */
        public String sourceColumnId;
        public String sourceFormName;
        public String sourceFieldId;
        public String sourceFieldName;
        public String sourceFieldCode;
        public String jumpUrl;
        public String expiryPolicy;
        public Integer validDays;
        /** 仅 expiryPolicy=date：截止日期 yyyy-MM-dd（当天 23:59:59 失效）。 */
        public String expiresAt;
        /** 导出时的原状态（enabled/disabled/abnormal），只作参考；导入一律按请求的 enable 决定。 */
        public String status;
        public List<PortableDisplayField> displayFields = new ArrayList<>();
    }

    @JsonIgnoreProperties(ignoreUnknown = true)
    public static class PortableDisplayField {
        /** field_name（用来源字段名）/ custom（自定义名称）。 */
        public String itemType;
        public String displayLabel;
        public String sourceFieldId;
        public String sourceFieldName;
        public Integer sortOrder;
    }

    @JsonIgnoreProperties(ignoreUnknown = true)
    public static class ImportRequest {
        @JsonProperty("idempotency_key")
        public String idempotencyKey;
        /** 默认 false：安装进来的二维码先停用，由 installer 在关键步骤都成功后再调 /enable（或企业自己启用）。 */
        public Boolean enable;
        public List<PortableQrConfig> items;
    }

    @JsonIgnoreProperties(ignoreUnknown = true)
    public static class IdsRequest {
        public List<Long> ids;
        /** module = 功能没买而停；不给 = 整套授权停用 */
        public String reason;
    }

    @JsonIgnoreProperties(ignoreUnknown = true)
    public static class ResumeItem {
        public Long id;
        @JsonProperty("prev_state")
        public String prevState;
    }

    @JsonIgnoreProperties(ignoreUnknown = true)
    public static class ResumeRequest {
        /** 和停用时给的一致 */
        public String reason;
        /** 停用接口返回、installer 存进 ins_suspend_log 的原样清单。 */
        public List<ResumeItem> items;
        /** 也可以只给 id：是否恢复仍以「最后一次操作是不是市场停用」为准。 */
        public List<Long> ids;
    }
}
