package com.qrstudio.managescope;

import com.qrstudio.common.ApiException;
import com.qrstudio.integration.cube.service.CubeSystemService;
import com.qrstudio.qrconfig.dto.QrConfigRevalidateRequest;
import com.qrstudio.qrconfig.dto.QrConfigUpsertRequest;
import com.qrstudio.qrconfig.entity.QrConfig;
import com.qrstudio.qrconfig.mapper.QrConfigMapper;
import jakarta.servlet.http.HttpServletRequest;
import jakarta.servlet.http.HttpServletResponse;
import java.lang.reflect.Type;
import java.util.ArrayList;
import java.util.List;
import java.util.Map;
import java.util.Optional;
import java.util.Set;
import org.springframework.beans.factory.ObjectProvider;
import org.springframework.context.annotation.Configuration;
import org.springframework.context.annotation.Lazy;
import org.springframework.core.MethodParameter;
import org.springframework.http.HttpHeaders;
import org.springframework.http.HttpInputMessage;
import org.springframework.http.HttpStatus;
import org.springframework.http.converter.HttpMessageConverter;
import org.springframework.stereotype.Component;
import org.springframework.util.StringUtils;
import org.springframework.web.bind.annotation.ControllerAdvice;
import org.springframework.web.context.request.RequestContextHolder;
import org.springframework.web.context.request.ServletRequestAttributes;
import org.springframework.web.servlet.HandlerInterceptor;
import org.springframework.web.servlet.HandlerMapping;
import org.springframework.web.servlet.config.annotation.InterceptorRegistry;
import org.springframework.web.servlet.config.annotation.WebMvcConfigurer;
import org.springframework.web.servlet.mvc.method.annotation.RequestBodyAdviceAdapter;

/**
 * jdy2-qr-scope（XL，RG-1）：二维码管理按所属系统核对。上游按编号的接口只查企业，同企业的人能改任何系统的码。
 *
 * <p>查看（详情、预览、扫码日志、短码、配置日志）：能进那个系统、看得到那张表单；能维护的人也可以。
 * 新建、修改、启停、删除、改跳转地址：系统在可搭建范围内，并且有维护权限，改系统时新旧两个都要。
 * 企业超管不受限；系统已删除的码只给企业超管。按记录发码、打印取码用的是上游自己的记录权限检查，这里不管。
 * 扫码（/q/**、/api/v1/scan/**）不在这里。认的是 Spring 匹配到的接口模板，换写法的地址绕不过去。</p>
 */
@Component
public class QrManageScopeGuard implements HandlerInterceptor {

    private static final String BASE = "/api/v1/qr-configs";
    private static final Set<String> VIEW = Set.of("GET ", "POST /preview", "POST /preview-batch",
            "GET /scan-logs", "GET /qr-codes", "GET /config-logs");
    /** 员工打印时用，按记录核对权限 */
    private static final Set<String> RECORD_CHECKED = Set.of("POST /field-codes/issue", "POST /field-codes/issue-batch", "POST /print-payloads");

    /** 上游的 @WebMvcTest 只装网页层，没有下面这几个对象，所以用到时才取。取不到就抛错，不会放行按编号的操作。 */
    private final ObjectProvider<QrManageScopeClient> client;
    private final QrConfigMapper configMapper;
    private final CubeSystemService cubeSystemService;

    public QrManageScopeGuard(ObjectProvider<QrManageScopeClient> client, @Lazy QrConfigMapper configMapper, @Lazy CubeSystemService cubeSystemService) {
        this.client = client;
        this.configMapper = configMapper;
        this.cubeSystemService = cubeSystemService;
    }

    @Override
    public boolean preHandle(HttpServletRequest request, HttpServletResponse response, Object handler) {
        String pattern = String.valueOf(request.getAttribute(HandlerMapping.BEST_MATCHING_PATTERN_ATTRIBUTE));
        if (!pattern.equals(BASE) && !pattern.startsWith(BASE + "/")) {
            return true;
        }
        String item = BASE + "/{id}";
        boolean byId = pattern.equals(item) || pattern.startsWith(item + "/");
        if (!byId && client.getIfAvailable() == null || !client.getObject().enabled()) {
            return true;
        }
        String method = "HEAD".equals(request.getMethod()) ? "GET" : request.getMethod();
        String action = byId ? method + " " + pattern.substring(item.length()) : "";
        if (RECORD_CHECKED.contains(action)) {
            return true;
        }
        QrManageScope scope = scope(request);
        if (!byId || scope.superAdmin()) {
            return true;
        }
        QrConfig config = find(pathId(request));
        if (config == null) {
            return true; // 上游回 404
        }
        if (VIEW.contains(action) ? !canView(request, scope, config) : !scope.canManage(config.getSourceSystemId())) {
            throw denied(VIEW.contains(action) ? "没有这个二维码所属系统的权限" : "这个二维码所属的系统不在您的可搭建范围内，不能修改");
        }
        return true;
    }

    private QrManageScope scope(HttpServletRequest request) {
        if (request.getAttribute(QrManageScope.ATTRIBUTE) instanceof QrManageScope scope) {
            return scope;
        }
        QrManageScope scope = client.getObject().fetch(request.getHeader(HttpHeaders.AUTHORIZATION));
        request.setAttribute(QrManageScope.ATTRIBUTE, scope);
        return scope;
    }

    private boolean canView(HttpServletRequest request, QrManageScope scope, QrConfig config) {
        String systemId = config.getSourceSystemId();
        if (scope.canManage(systemId)) {
            return true;
        }
        if (!scope.canEnter(systemId)) {
            return false;
        }
        if (!StringUtils.hasText(config.getSourceFormId())) {
            return true;
        }
        try {
            Optional<Set<String>> forms = cubeSystemService.listVisibleFormIds(request, systemId);
            return forms.isPresent() && forms.get().contains(config.getSourceFormId());
        } catch (ApiException ex) {
            if (ex.getStatus() == HttpStatus.FORBIDDEN) {
                return false;
            }
            throw ex;
        }
    }

    private QrConfig find(String id) {
        try {
            return id == null ? null : configMapper.selectById(Long.valueOf(id.trim()));
        } catch (NumberFormatException ex) {
            return null;
        }
    }

    private static String pathId(HttpServletRequest request) {
        Object vars = request.getAttribute(HandlerMapping.URI_TEMPLATE_VARIABLES_ATTRIBUTE);
        Object id = vars instanceof Map<?, ?> map ? map.get("id") : null;
        return id == null ? null : String.valueOf(id);
    }

    private static ApiException denied(String message) {
        return new ApiException(HttpStatus.FORBIDDEN, "QR_SCOPE_DENIED", message);
    }

    /** 新建、修改：目标系统也要能维护；复检：只检自己看得到的。 */
    void checkBody(HttpServletRequest request, Object body, String methodName) {
        if (!client.getObject().enabled()) {
            return;
        }
        if (body instanceof QrConfigUpsertRequest upsert && !"validate".equals(methodName)) {
            if (!scope(request).canManage(upsert.getSystemId())) {
                throw denied("所选系统不在您的可搭建范围内，不能给它建二维码");
            }
        } else if (body instanceof QrConfigRevalidateRequest revalidate && !scope(request).superAdmin()) {
            List<String> ids = new ArrayList<>();
            for (String id : revalidate.getIds()) {
                QrConfig config = find(id);
                if (config != null && canView(request, scope(request), config)) {
                    ids.add(id);
                }
            }
            revalidate.setIds(ids);
        }
    }

    @Configuration
    static class Registration implements WebMvcConfigurer {
        private final QrManageScopeGuard guard;

        Registration(QrManageScopeGuard guard) {
            this.guard = guard;
        }

        @Override
        public void addInterceptors(InterceptorRegistry registry) {
            registry.addInterceptor(guard);
        }
    }

    @ControllerAdvice
    static class BodyAdvice extends RequestBodyAdviceAdapter {
        private final QrManageScopeGuard guard;

        BodyAdvice(QrManageScopeGuard guard) {
            this.guard = guard;
        }

        @Override
        public boolean supports(MethodParameter parameter, Type type, Class<? extends HttpMessageConverter<?>> converter) {
            return parameter.getParameterType() == QrConfigUpsertRequest.class
                    || parameter.getParameterType() == QrConfigRevalidateRequest.class;
        }

        @Override
        public Object afterBodyRead(Object body, HttpInputMessage input, MethodParameter parameter, Type type,
                Class<? extends HttpMessageConverter<?>> converter) {
            if (RequestContextHolder.getRequestAttributes() instanceof ServletRequestAttributes attributes && parameter.getMethod() != null) {
                guard.checkBody(attributes.getRequest(), body, parameter.getMethod().getName());
            }
            return body;
        }
    }
}
