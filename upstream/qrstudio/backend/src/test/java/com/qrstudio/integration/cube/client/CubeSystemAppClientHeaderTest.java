package com.qrstudio.integration.cube.client;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertNull;

import java.lang.reflect.Method;
import java.util.function.Consumer;
import org.junit.jupiter.api.Test;
import org.springframework.http.HttpHeaders;

class CubeSystemAppClientHeaderTest {

    @SuppressWarnings("unchecked")
    @Test
    void authHeaders_shouldSetXSystemId_whenSystemIdPositive() throws Exception {
        Method method =
                CubeSystemAppClient.class.getDeclaredMethod(
                        "authHeaders", String.class, Long.class, Long.class, Long.class);
        method.setAccessible(true);

        Consumer<HttpHeaders> consumer =
                (Consumer<HttpHeaders>)
                        method.invoke(null, "Bearer tok", 1L, 2L, 123L);

        HttpHeaders headers = new HttpHeaders();
        consumer.accept(headers);

        assertEquals("123", headers.getFirst("X-System-Id"));
    }

    @SuppressWarnings("unchecked")
    @Test
    void authHeaders_shouldNotSetXSystemId_whenSystemIdNullOrNonPositive() throws Exception {
        Method method =
                CubeSystemAppClient.class.getDeclaredMethod(
                        "authHeaders", String.class, Long.class, Long.class, Long.class);
        method.setAccessible(true);

        Consumer<HttpHeaders> consumer =
                (Consumer<HttpHeaders>) method.invoke(null, "Bearer tok", 1L, 2L, null);

        HttpHeaders headers = new HttpHeaders();
        consumer.accept(headers);

        assertNull(headers.getFirst("X-System-Id"));
    }
}

