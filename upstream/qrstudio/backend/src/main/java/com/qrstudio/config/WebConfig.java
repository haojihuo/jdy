package com.qrstudio.config;

import java.util.List;
import org.springframework.boot.context.properties.EnableConfigurationProperties;
import org.springframework.boot.web.servlet.FilterRegistrationBean;
import org.springframework.context.annotation.Bean;
import org.springframework.context.annotation.Configuration;
import org.springframework.core.Ordered;
import org.springframework.web.cors.CorsConfiguration;
import org.springframework.web.cors.UrlBasedCorsConfigurationSource;
import org.springframework.web.filter.CorsFilter;

@Configuration
@EnableConfigurationProperties(QrStudioProperties.class)
public class WebConfig {

    private final QrStudioProperties properties;

    public WebConfig(QrStudioProperties properties) {
        this.properties = properties;
    }

    /**
     * Filter 链最前处理 CORS（含预检 OPTIONS）。
     * <p>否则 AuthTokenFilter 先返回 401 时没有 ACAO 头，浏览器会报 Failed to fetch。</p>
     */
    @Bean
    public FilterRegistrationBean<CorsFilter> corsFilterRegistration() {
        List<String> origins = properties.getCors().getAllowedOrigins();
        List<String> originPatterns = properties.getCors().getAllowedOriginPatterns();
        CorsConfiguration config = new CorsConfiguration();
        config.setAllowCredentials(false);
        if (origins != null) {
            for (String origin : origins) {
                if (origin != null && !origin.isBlank()) {
                    config.addAllowedOrigin(origin.trim());
                }
            }
        }
        if (originPatterns != null) {
            for (String pattern : originPatterns) {
                if (pattern != null && !pattern.isBlank()) {
                    config.addAllowedOriginPattern(pattern.trim());
                }
            }
        }
        config.addAllowedHeader(CorsConfiguration.ALL);
        config.addAllowedMethod(CorsConfiguration.ALL);
        config.setMaxAge(3600L);

        UrlBasedCorsConfigurationSource source = new UrlBasedCorsConfigurationSource();
        source.registerCorsConfiguration("/api/**", config);

        FilterRegistrationBean<CorsFilter> bean = new FilterRegistrationBean<>(new CorsFilter(source));
        bean.setOrder(Ordered.HIGHEST_PRECEDENCE);
        return bean;
    }
}
