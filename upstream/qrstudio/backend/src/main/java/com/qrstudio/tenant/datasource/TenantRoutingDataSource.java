package com.qrstudio.tenant.datasource;

import com.qrstudio.tenant.context.TenantContext;
import java.util.Map;
import javax.sql.DataSource;
import org.springframework.jdbc.datasource.lookup.AbstractRoutingDataSource;

/**
 * 无企业上下文时走注册库；有 {@link TenantContext#getCompanyId()} 时走对应企业库。
 */
public class TenantRoutingDataSource extends AbstractRoutingDataSource {

    private final DataSource registryDataSource;
    private final TenantDataSourceManager tenantDataSourceManager;

    public TenantRoutingDataSource(
            DataSource registryDataSource,
            TenantDataSourceManager tenantDataSourceManager) {
        this.registryDataSource = registryDataSource;
        this.tenantDataSourceManager = tenantDataSourceManager;
        setDefaultTargetDataSource(registryDataSource);
        setTargetDataSources(Map.of("registry", registryDataSource));
        afterPropertiesSet();
    }

    @Override
    protected Object determineCurrentLookupKey() {
        Long companyId = TenantContext.getCompanyId();
        return companyId == null ? "registry" : companyId;
    }

    @Override
    protected DataSource determineTargetDataSource() {
        Object key = determineCurrentLookupKey();
        if (key == null || "registry".equals(key)) {
            return registryDataSource;
        }
        return tenantDataSourceManager.resolve((Long) key);
    }
}
