package com.qrstudio.integration.cube.client;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertThrows;

import com.qrstudio.common.ApiException;
import com.qrstudio.config.QrStudioProperties;
import com.qrstudio.integration.cube.dto.CubeAuthMeDto;
import com.qrstudio.integration.cube.dto.CubeExternalAuthContextDto;
import com.sun.net.httpserver.HttpServer;
import java.io.IOException;
import java.io.OutputStream;
import java.net.InetSocketAddress;
import java.nio.charset.StandardCharsets;
import java.util.concurrent.atomic.AtomicReference;
import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;
import org.springframework.http.HttpStatus;
import org.springframework.web.client.RestClient;

class CubeAuthClientTest {

    private HttpServer server;
    private QrStudioProperties properties;
    private CubeAuthClient client;
    private final AtomicReference<String> lastAuthorization = new AtomicReference<>();
    private int meStatus = 200;
    private int contextStatus = 200;
    private String meBody = """
            {
              "user_id": 12,
              "company_id": 34,
              "username": "alice",
              "company_name": "测试公司"
            }
            """;
    private String contextBody = """
            {
              "app_code": "qrstudio",
              "allowed": true,
              "user_id": 12,
              "company_id": 34,
              "username": "alice",
              "company_status": "active",
              "route_key": "basic-settings_qr-code"
            }
            """;

    @BeforeEach
    void setUp() throws IOException {
        server = HttpServer.create(new InetSocketAddress("127.0.0.1", 0), 0);
        server.createContext("/api/v1/auth/me", exchange -> {
            lastAuthorization.set(exchange.getRequestHeaders().getFirst("Authorization"));
            byte[] bytes = meBody.getBytes(StandardCharsets.UTF_8);
            exchange.getResponseHeaders().add("Content-Type", "application/json; charset=utf-8");
            exchange.sendResponseHeaders(meStatus, bytes.length);
            try (OutputStream os = exchange.getResponseBody()) {
                os.write(bytes);
            }
        });
        server.createContext("/api/v1/external-auth/context", exchange -> {
            lastAuthorization.set(exchange.getRequestHeaders().getFirst("Authorization"));
            byte[] bytes = contextBody.getBytes(StandardCharsets.UTF_8);
            exchange.getResponseHeaders().add("Content-Type", "application/json; charset=utf-8");
            exchange.sendResponseHeaders(contextStatus, bytes.length);
            try (OutputStream os = exchange.getResponseBody()) {
                os.write(bytes);
            }
        });
        server.start();

        properties = new QrStudioProperties();
        properties.getCube().setEnabled(true);
        properties.getCube().setBaseUrl("http://127.0.0.1:" + server.getAddress().getPort());
        client = new CubeAuthClient(properties, RestClient.builder());
    }

    @AfterEach
    void tearDown() {
        if (server != null) {
            server.stop(0);
        }
    }

    @Test
    void fetchMeParsesIdentityFields() {
        CubeAuthMeDto me = client.fetchMe("Bearer tok-abc");

        assertEquals(12L, me.getUserId());
        assertEquals(34L, me.getCompanyId());
        assertEquals("alice", me.getUsername());
        assertEquals("测试公司", me.getCompanyName());
        assertEquals("Bearer tok-abc", lastAuthorization.get());
    }

    @Test
    void fetchMeMapsUnauthorized() {
        meStatus = 401;
        meBody = "{\"message\":\"unauthorized\"}";

        ApiException ex = assertThrows(ApiException.class, () -> client.fetchMe("Bearer bad"));
        assertEquals(HttpStatus.UNAUTHORIZED, ex.getStatus());
        assertEquals("CUBE_UNAUTHORIZED", ex.getCode());
    }

    @Test
    void fetchMeMapsGatewayUnauthenticated500AsUnauthorized() {
        meStatus = 500;
        meBody = "{\"message\":\"Unauthenticated\"}";

        ApiException ex = assertThrows(ApiException.class, () -> client.fetchMe("Bearer stale"));
        assertEquals(HttpStatus.UNAUTHORIZED, ex.getStatus());
        assertEquals("CUBE_UNAUTHORIZED", ex.getCode());
    }

    @Test
    void fetchMeRequiresToken() {
        ApiException ex = assertThrows(ApiException.class, () -> client.fetchMe(" "));
        assertEquals("MISSING_HOST_TOKEN", ex.getCode());
    }

    @Test
    void fetchMeRequiresCubeEnabled() {
        properties.getCube().setEnabled(false);
        ApiException ex = assertThrows(ApiException.class, () -> client.fetchMe("Bearer tok"));
        assertEquals("CUBE_DISABLED", ex.getCode());
    }

    @Test
    void fetchExternalAuthContextParsesAndForwardsToken() {
        CubeExternalAuthContextDto context =
                client.fetchExternalAuthContext("Bearer tok-abc", "qrstudio");

        assertEquals("qrstudio", context.getAppCode());
        assertEquals(true, context.getAllowed());
        assertEquals(12L, context.getUserId());
        assertEquals(34L, context.getCompanyId());
        assertEquals("Bearer tok-abc", lastAuthorization.get());
    }

    @Test
    void fetchExternalAuthContextMapsForbiddenApplication() {
        contextStatus = 403;
        contextBody = "{\"code\":\"EXTERNAL_APP_FORBIDDEN\"}";

        ApiException ex = assertThrows(
                ApiException.class,
                () -> client.fetchExternalAuthContext("Bearer tok", "qrstudio"));

        assertEquals(HttpStatus.FORBIDDEN, ex.getStatus());
        assertEquals("NO_QR_PERMISSION", ex.getCode());
    }
}
