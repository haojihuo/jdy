package com.qrstudio.tenant.datasource;

import com.zaxxer.hikari.HikariDataSource;
import javax.sql.DataSource;
import org.springframework.beans.factory.annotation.Qualifier;
import org.springframework.boot.autoconfigure.flyway.FlywayDataSource;
import org.springframework.boot.autoconfigure.jdbc.DataSourceProperties;
import org.springframework.context.annotation.Bean;
import org.springframework.context.annotation.Configuration;
import org.springframework.context.annotation.Lazy;
import org.springframework.context.annotation.Primary;
import org.springframework.jdbc.core.JdbcTemplate;

@Configuration
public class TenantDataSourceConfiguration {

    /**
     * 注册库。Flyway 只迁移该库，避免与企业库路由形成循环依赖。
     */
    @Bean(name = "registryDataSource")
    @FlywayDataSource
    public DataSource registryDataSource(DataSourceProperties properties) {
        return properties.initializeDataSourceBuilder().type(HikariDataSource.class).build();
    }

    @Bean(name = "registryJdbcTemplate")
    public JdbcTemplate registryJdbcTemplate(@Qualifier("registryDataSource") DataSource registryDataSource) {
        return new JdbcTemplate(registryDataSource);
    }

    @Bean(name = "dataSource")
    @Primary
    public DataSource dataSource(
            @Qualifier("registryDataSource") DataSource registryDataSource,
            @Lazy TenantDataSourceManager tenantDataSourceManager) {
        return new TenantRoutingDataSource(registryDataSource, tenantDataSourceManager);
    }

    @Bean
    @Primary
    public JdbcTemplate jdbcTemplate(@Qualifier("dataSource") DataSource dataSource) {
        return new JdbcTemplate(dataSource);
    }
}
