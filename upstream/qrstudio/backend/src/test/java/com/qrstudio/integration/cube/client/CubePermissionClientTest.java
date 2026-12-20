package com.qrstudio.integration.cube.client;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertTrue;

import com.qrstudio.config.QrStudioProperties;
import com.qrstudio.integration.cube.dto.CubeAdminPermEffectiveDto;
import com.qrstudio.integration.cube.dto.CubeMemberMenuEffectiveDto;
import com.sun.net.httpserver.HttpServer;
import java.io.IOException;
import java.io.OutputStream;
import java.net.InetSocketAddress;
import java.nio.charset.StandardCharsets;
import java.util.Optional;
import java.util.concurrent.atomic.AtomicReference;
import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;
import org.springframework.web.client.RestClient;

/**
 * 校验 effective 实际请求路径（含 /internal），避免再落到错误 URL 后静默回退 menu。
 */
class CubePermissionClientTest {

    private HttpServer server;
    private CubePermissionClient client;
    private final AtomicReference<String> lastPath = new AtomicReference<>();

    @BeforeEach
    void setUp() throws IOException {
        server = HttpServer.create(new InetSocketAddress("127.0.0.1", 0), 0);
        server.createContext("/", exchange -> {
            lastPath.set(exchange.getRequestURI().getPath()
                    + (exchange.getRequestURI().getRawQuery() == null
                    ? ""
                    : "?" + exchange.getRequestURI().getRawQuery()));
            String path = exchange.getRequestURI().getPath();
            String body;
            if (path.equals("/api/v1/internal/admin-perm/effective")) {
                body = """
                        {
                          "company_id": 1,
                          "user_id": 2,
                          "permission_level": "admin",
                          "perm_keys": ["qrCodeSettings"]
                        }
                        """;
            } else if (path.equals("/api/v1/internal/member-menu-grants/effective")) {
                body = """
                        {
                          "company_id": 1,
                          "user_id": 2,
                          "route_keys": ["basic-settings_qr-code"]
                        }
                        """;
            } else {
                exchange.sendResponseHeaders(404, -1);
                exchange.close();
                return;
            }
            byte[] bytes = body.getBytes(StandardCharsets.UTF_8);
            exchange.getResponseHeaders().add("Content-Type", "application/json; charset=utf-8");
            exchange.sendResponseHeaders(200, bytes.length);
            try (OutputStream os = exchange.getResponseBody()) {
                os.write(bytes);
            }
        });
        server.start();

        QrStudioProperties properties = new QrStudioProperties();
        properties.getCube().setEnabled(true);
        properties.getCube().setBaseUrl("http://127.0.0.1:" + server.getAddress().getPort());
        client = new CubePermissionClient(properties, RestClient.builder());
    }

    @AfterEach
    void tearDown() {
        if (server != null) {
            server.stop(0);
        }
    }

    @Test
    void adminEffectiveHitsInternalPath() {
        Optional<CubeAdminPermEffectiveDto> result =
                client.fetchAdminPermEffective("Bearer tok", 1L, 2L);

        assertTrue(result.isPresent());
        assertEquals("admin", result.get().getPermissionLevel());
        assertEquals("/api/v1/internal/admin-perm/effective?user_id=2", lastPath.get());
    }

    @Test
    void memberMenuEffectiveHitsInternalPath() {
        Optional<CubeMemberMenuEffectiveDto> result =
                client.fetchMemberMenuEffective("Bearer tok", 1L, 2L);

        assertTrue(result.isPresent());
        assertEquals(1, result.get().getRouteKeys().size());
        assertEquals("/api/v1/internal/member-menu-grants/effective?user_id=2", lastPath.get());
    }
}
