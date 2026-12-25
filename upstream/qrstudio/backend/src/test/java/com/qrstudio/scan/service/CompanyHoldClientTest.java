package com.qrstudio.scan.service;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertFalse;
import static org.junit.jupiter.api.Assertions.assertTrue;

import com.sun.net.httpserver.HttpServer;
import java.net.InetSocketAddress;
import java.nio.charset.StandardCharsets;
import java.util.concurrent.atomic.AtomicInteger;
import java.util.concurrent.atomic.AtomicLong;
import java.util.concurrent.atomic.AtomicReference;
import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;

class CompanyHoldClientTest {

    private HttpServer server;
    private final AtomicReference<String> body = new AtomicReference<>("");
    private final AtomicInteger status = new AtomicInteger(200);
    private final AtomicInteger asked = new AtomicInteger();
    private final AtomicLong now = new AtomicLong(1_000_000);
    private CompanyHoldClient client;

    @BeforeEach
    void setUp() throws Exception {
        server = HttpServer.create(new InetSocketAddress("127.0.0.1", 0), 0);
        server.createContext("/api/v1/internal/billing/release/hold/", ex -> {
            asked.incrementAndGet();
            boolean ok = "t".equals(ex.getRequestHeaders().getFirst("X-Release-Holds-Token"));
            byte[] b = body.get().getBytes(StandardCharsets.UTF_8);
            ex.sendResponseHeaders(ok ? status.get() : 403, b.length);
            ex.getResponseBody().write(b);
            ex.close();
        });
        server.start();
        client = new CompanyHoldClient("http://127.0.0.1:" + server.getAddress().getPort() + "/", "t", now::get);
    }

    @AfterEach
    void tearDown() {
        server.stop(0);
    }

    private void answer(String hold) {
        body.set("{\"code\":\"OK\",\"data\":{\"company_id\":7,\"data_hold\":" + hold + ",\"frozen\":[]}}");
    }

    @Test
    void followsBillingAndKeepsLastAnswerWhenBillingIsDown() {
        answer("null");
        assertFalse(client.isHeld(7));
        answer("\"frozen\"");
        assertFalse(client.isHeld(7));
        assertEquals(1, asked.get());
        now.addAndGet(61_000);
        assertTrue(client.isHeld(7));
        status.set(500);
        now.addAndGet(61_000);
        assertTrue(client.isHeld(7));
        assertTrue(client.isHeld(7));
        assertEquals(3, asked.get());
        status.set(200);
        answer("null");
        now.addAndGet(31_000);
        assertFalse(client.isHeld(7));
    }

    @Test
    void wrongCompanyOrBrokenAnswerIsNotTrusted() {
        answer("\"frozen\"");
        assertFalse(client.isHeld(8));
        body.set("not json");
        assertFalse(client.isHeld(9));
    }

    @Test
    void withoutAddressOrTokenNothingIsAsked() {
        assertFalse(new CompanyHoldClient("", "t").isHeld(7));
        assertFalse(new CompanyHoldClient("http://127.0.0.1:1", "").isHeld(7));
        assertEquals(0, asked.get());
    }
}
