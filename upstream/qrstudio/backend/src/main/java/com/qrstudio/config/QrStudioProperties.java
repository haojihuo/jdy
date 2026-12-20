package com.qrstudio.config;

import java.util.List;
import org.springframework.boot.context.properties.ConfigurationProperties;

@ConfigurationProperties(prefix = "qrstudio")
public class QrStudioProperties {

    private Cors cors = new Cors();
    private Scan scan = new Scan();
    private MobileH5 mobileH5 = new MobileH5();
    private Cube cube = new Cube();
    private Auth auth = new Auth();
    private DependencyRevalidation dependencyRevalidation = new DependencyRevalidation();

    public Cors getCors() {
        return cors;
    }

    public void setCors(Cors cors) {
        this.cors = cors;
    }

    public Scan getScan() {
        return scan;
    }

    public void setScan(Scan scan) {
        this.scan = scan;
    }

    public MobileH5 getMobileH5() {
        return mobileH5;
    }

    public void setMobileH5(MobileH5 mobileH5) {
        this.mobileH5 = mobileH5;
    }

    public Cube getCube() {
        return cube;
    }

    public void setCube(Cube cube) {
        this.cube = cube;
    }

    public Auth getAuth() {
        return auth;
    }

    public void setAuth(Auth auth) {
        this.auth = auth;
    }

    public DependencyRevalidation getDependencyRevalidation() {
        return dependencyRevalidation;
    }

    public void setDependencyRevalidation(DependencyRevalidation dependencyRevalidation) {
        this.dependencyRevalidation = dependencyRevalidation;
    }

    public static class Cors {
        private List<String> allowedOrigins = List.of();
        /** 如 http://127.0.0.1:* ，避免本地 Vite 端口/主机名对不上导致预检 403。 */
        private List<String> allowedOriginPatterns = List.of();

        public List<String> getAllowedOrigins() {
            return allowedOrigins;
        }

        public void setAllowedOrigins(List<String> allowedOrigins) {
            this.allowedOrigins = allowedOrigins;
        }

        public List<String> getAllowedOriginPatterns() {
            return allowedOriginPatterns;
        }

        public void setAllowedOriginPatterns(List<String> allowedOriginPatterns) {
            this.allowedOriginPatterns = allowedOriginPatterns;
        }
    }

    public static class Scan {
        private String fallbackUrl = "https://example.local/mobile/placeholder";
        /** 写入二维码的公开访问前缀，例如 http://127.0.0.1:18080 */
        private String publicBaseUrl = "http://127.0.0.1:18080";

        public String getFallbackUrl() {
            return fallbackUrl;
        }

        public void setFallbackUrl(String fallbackUrl) {
            this.fallbackUrl = fallbackUrl;
        }

        public String getPublicBaseUrl() {
            return publicBaseUrl;
        }

        public void setPublicBaseUrl(String publicBaseUrl) {
            this.publicBaseUrl = publicBaseUrl;
        }
    }

    /**
     * 移动 H5 站点地址，只用于入口码扫码后的 302。
     * 与 {@link Scan#publicBaseUrl}（二维码短链自身域名）分开配置。
     */
    public static class MobileH5 {
        /** 站点 origin，例如 http://127.0.0.1:5173 或 https://cloud.example.com，不要带 hash。 */
        private String origin = "";
        /** 子目录部署路径，根目录留空；例如 /m。 */
        private String deployPath = "";

        public String getOrigin() {
            return origin;
        }

        public void setOrigin(String origin) {
            this.origin = origin;
        }

        public String getDeployPath() {
            return deployPath;
        }

        public void setDeployPath(String deployPath) {
            this.deployPath = deployPath;
        }
    }

    /**
     * 津点云 CUBE 上游（推荐走网关）。
     * <p>本地在 application-local.yml 开启；勿把真实 Token 提交进仓库。</p>
     */
    public static class Cube {
        /** 未开启时 /cube/systems 返回空列表。 */
        private boolean enabled = false;
        /** 网关根地址，例如 http://127.0.0.1:8080，不要带 /api 后缀。 */
        private String baseUrl = "";
        /** 本地联调可选：请求未带 Authorization 时使用的 Bearer Token（不含 Bearer 前缀）。 */
        private String localBearerToken = "";
        private int connectTimeoutMs = 3000;
        private int readTimeoutMs = 10000;

        public boolean isEnabled() {
            return enabled;
        }

        public void setEnabled(boolean enabled) {
            this.enabled = enabled;
        }

        public String getBaseUrl() {
            return baseUrl;
        }

        public void setBaseUrl(String baseUrl) {
            this.baseUrl = baseUrl;
        }

        public String getLocalBearerToken() {
            return localBearerToken;
        }

        public void setLocalBearerToken(String localBearerToken) {
            this.localBearerToken = localBearerToken;
        }

        public int getConnectTimeoutMs() {
            return connectTimeoutMs;
        }

        public void setConnectTimeoutMs(int connectTimeoutMs) {
            this.connectTimeoutMs = connectTimeoutMs;
        }

        public int getReadTimeoutMs() {
            return readTimeoutMs;
        }

        public void setReadTimeoutMs(int readTimeoutMs) {
            this.readTimeoutMs = readTimeoutMs;
        }
    }

    /**
     * 津点云内部模式认证：复用宿主 Bearer，经统一外部认证校验入口权限，不建二维码 Session / Cookie。
     */
    public static class Auth {
        private boolean enabled = false;
        /** 津点云统一外部认证中注册的应用编码。 */
        private String appCode = "qrstudio";
        /** 旧进门权限码，仅供 {@code CubePermissionService} 兼容保留；认证主链路不读取。 */
        private String requiredPermission = "qrCodeSettings";
        /** 旧进门菜单路由，仅供 {@code CubePermissionService} 兼容保留；认证主链路不读取。 */
        private String requiredMenuRouteKey = "basic-settings_qr-code";
        /** 统一外部认证结果的短时缓存秒数；0 表示不缓存。 */
        private int identityCacheTtlSeconds = 30;
        /** 身份缓存最大条数，超出淘汰最旧项。 */
        private int identityCacheMaxEntries = 1000;

        public boolean isEnabled() {
            return enabled;
        }

        public void setEnabled(boolean enabled) {
            this.enabled = enabled;
        }

        public String getAppCode() {
            return appCode;
        }

        public void setAppCode(String appCode) {
            this.appCode = appCode;
        }

        public String getRequiredPermission() {
            return requiredPermission;
        }

        public void setRequiredPermission(String requiredPermission) {
            this.requiredPermission = requiredPermission;
        }

        public String getRequiredMenuRouteKey() {
            return requiredMenuRouteKey;
        }

        public void setRequiredMenuRouteKey(String requiredMenuRouteKey) {
            this.requiredMenuRouteKey = requiredMenuRouteKey;
        }

        public int getIdentityCacheTtlSeconds() {
            return identityCacheTtlSeconds;
        }

        public void setIdentityCacheTtlSeconds(int identityCacheTtlSeconds) {
            this.identityCacheTtlSeconds = identityCacheTtlSeconds;
        }

        public int getIdentityCacheMaxEntries() {
            return identityCacheMaxEntries;
        }

        public void setIdentityCacheMaxEntries(int identityCacheMaxEntries) {
            this.identityCacheMaxEntries = identityCacheMaxEntries;
        }
    }

    /**
     * 后台定时复检，默认保持关闭；页面打开时由管理端按当前页主动复检。
     */
    public static class DependencyRevalidation {
        private boolean enabled = false;
        /** 上一轮结束后再等待的毫秒数（fixedDelay）。 */
        private long fixedDelayMs = 300_000L;
        /** 启动后首次执行前的等待，避免启动瞬时打满上游。 */
        private long initialDelayMs = 60_000L;
        private int pageSize = 100;
        /** 同一企业内翻页间隔，用于简单限流；0 表示不暂停。 */
        private long pauseBetweenPagesMs = 0L;

        public boolean isEnabled() {
            return enabled;
        }

        public void setEnabled(boolean enabled) {
            this.enabled = enabled;
        }

        public long getFixedDelayMs() {
            return fixedDelayMs;
        }

        public void setFixedDelayMs(long fixedDelayMs) {
            this.fixedDelayMs = fixedDelayMs;
        }

        public long getInitialDelayMs() {
            return initialDelayMs;
        }

        public void setInitialDelayMs(long initialDelayMs) {
            this.initialDelayMs = initialDelayMs;
        }

        public int getPageSize() {
            return pageSize;
        }

        public void setPageSize(int pageSize) {
            this.pageSize = pageSize;
        }

        public long getPauseBetweenPagesMs() {
            return pauseBetweenPagesMs;
        }

        public void setPauseBetweenPagesMs(long pauseBetweenPagesMs) {
            this.pauseBetweenPagesMs = pauseBetweenPagesMs;
        }
    }
}
