package com.qrstudio.scan.service;

import com.fasterxml.jackson.databind.JsonNode;
import com.fasterxml.jackson.databind.ObjectMapper;
import java.net.URI;
import java.net.http.HttpClient;
import java.net.http.HttpRequest;
import java.net.http.HttpResponse;
import java.time.Duration;
import java.util.Map;
import java.util.concurrent.ConcurrentHashMap;
import java.util.function.LongSupplier;
import org.springframework.beans.factory.annotation.Value;
import org.springframework.stereotype.Component;

/**
 * 企业到期停用（契约 product/67 §8）：停用的企业，扫码回 410。问计费的「停没停」只读接口，结果用 60 秒。
 * 没配地址或口令就不问、当没停；问不到用上一次的结果，没有上一次就放行，30 秒内不再问。
 */
@Component
public class CompanyHoldClient {

    private static final long TTL_MS = 60_000;
    private static final long RETRY_MS = 30_000;
    private static final int MAX_ENTRIES = 10_000;

    private final String baseUrl;
    private final String token;
    private final ObjectMapper mapper = new ObjectMapper();
    private final HttpClient http = HttpClient.newBuilder().connectTimeout(Duration.ofSeconds(1)).build();
    private final Map<Long, Entry> cache = new ConcurrentHashMap<>();
    private final LongSupplier clock;

    private record Entry(boolean held, long until) {
    }

    @org.springframework.beans.factory.annotation.Autowired
    public CompanyHoldClient(
            @Value("${JDY2_RELEASE_BILLING_URL:}") String baseUrl,
            @Value("${JDY2_RELEASE_HOLDS_TOKEN:}") String token) {
        this(baseUrl, token, System::currentTimeMillis);
    }

    CompanyHoldClient(String baseUrl, String token, LongSupplier clock) {
        this.baseUrl = baseUrl == null ? "" : baseUrl.trim().replaceAll("/+$", "");
        this.token = token == null ? "" : token.trim();
        this.clock = clock;
    }

    public boolean isHeld(long companyId) {
        if (companyId <= 0 || baseUrl.isEmpty() || token.isEmpty()) {
            return false;
        }
        long now = clock.getAsLong();
        Entry last = cache.get(companyId);
        if (last != null && last.until() > now) {
            return last.held();
        }
        Boolean got = ask(companyId);
        boolean held = got != null ? got : last != null && last.held();
        if (cache.size() >= MAX_ENTRIES) {
            cache.values().removeIf(e -> !e.held());
        }
        cache.put(companyId, new Entry(held, now + (got != null ? TTL_MS : RETRY_MS)));
        return held;
    }

    /** null = 没问到 */
    private Boolean ask(long companyId) {
        try {
            HttpRequest request = HttpRequest.newBuilder(URI.create(baseUrl + "/api/v1/internal/billing/release/hold/" + companyId))
                    .timeout(Duration.ofSeconds(2)).header("Accept", "application/json").header("X-Release-Holds-Token", token).GET().build();
            HttpResponse<String> response = http.send(request, HttpResponse.BodyHandlers.ofString());
            JsonNode data = response.statusCode() == 200 ? mapper.readTree(response.body()).path("data") : null;
            if (data == null || data.path("company_id").asLong(-1) != companyId || !data.has("data_hold")) {
                return null;
            }
            return !data.path("data_hold").isNull() && !data.path("data_hold").asText("").isEmpty();
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
            return null;
        } catch (Exception e) {
            return null;
        }
    }
}
