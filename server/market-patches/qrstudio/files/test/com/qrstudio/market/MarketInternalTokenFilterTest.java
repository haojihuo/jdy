package com.qrstudio.market;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertFalse;
import static org.junit.jupiter.api.Assertions.assertNull;
import static org.junit.jupiter.api.Assertions.assertTrue;

import com.fasterxml.jackson.databind.ObjectMapper;
import com.qrstudio.auth.AuthPathMatcher;
import com.qrstudio.tenant.context.TenantContext;
import java.util.concurrent.atomic.AtomicReference;
import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.Test;
import org.springframework.mock.web.MockFilterChain;
import org.springframework.mock.web.MockHttpServletRequest;
import org.springframework.mock.web.MockHttpServletResponse;

/** jdy2-market: MG —— 市场内部口令过滤器：口令 / 企业头 / 反代头 / 路径规范化。 */
class MarketInternalTokenFilterTest {

    private static final String TOKEN = "unit-test-market-token";
    private static final String PATH = "/internal/market/qr-configs/export";

    @AfterEach
    void clear() {
        TenantContext.clear();
    }

    private static MarketInternalTokenFilter filter(String token) {
        return new MarketInternalTokenFilter(token, new ObjectMapper());
    }

    private static MockHttpServletRequest request(String uri) {
        MockHttpServletRequest r = new MockHttpServletRequest("GET", uri);
        r.setRemoteAddr("127.0.0.1");
        return r;
    }

    private static MockHttpServletRequest authorized(String uri) {
        MockHttpServletRequest r = request(uri);
        r.addHeader(MarketInternalTokenFilter.TOKEN_HEADER, TOKEN);
        r.addHeader(MarketInternalTokenFilter.COMPANY_HEADER, "7");
        return r;
    }

    private static MockHttpServletResponse run(MarketInternalTokenFilter f, MockHttpServletRequest r, MockFilterChain chain)
            throws Exception {
        MockHttpServletResponse resp = new MockHttpServletResponse();
        f.doFilter(r, resp, chain);
        return resp;
    }

    @Test
    void serverWithoutTokenRejectsEverything() throws Exception {
        MockFilterChain chain = new MockFilterChain();
        MockHttpServletResponse resp = run(filter("  "), authorized(PATH), chain);
        assertEquals(403, resp.getStatus());
        assertTrue(resp.getContentAsString().contains("MARKET_TOKEN_NOT_CONFIGURED"));
        assertNull(chain.getRequest());
    }

    @Test
    void missingTokenIs403() throws Exception {
        MockHttpServletRequest r = request(PATH);
        r.addHeader(MarketInternalTokenFilter.COMPANY_HEADER, "7");
        MockFilterChain chain = new MockFilterChain();
        MockHttpServletResponse resp = run(filter(TOKEN), r, chain);
        assertEquals(403, resp.getStatus());
        assertTrue(resp.getContentAsString().contains("\"code\":\"FORBIDDEN\""));
        assertNull(chain.getRequest());
    }

    @Test
    void wrongTokenIs403() throws Exception {
        MockHttpServletRequest r = request(PATH);
        r.addHeader(MarketInternalTokenFilter.TOKEN_HEADER, TOKEN + "x");
        r.addHeader(MarketInternalTokenFilter.COMPANY_HEADER, "7");
        MockFilterChain chain = new MockFilterChain();
        assertEquals(403, run(filter(TOKEN), r, chain).getStatus());
        assertNull(chain.getRequest());
    }

    @Test
    void missingOrBadCompanyIs422() throws Exception {
        for (String bad : new String[] {null, "", "0", "-3", "abc", "1;2", "99999999999999999999"}) {
            MockHttpServletRequest r = request(PATH);
            r.addHeader(MarketInternalTokenFilter.TOKEN_HEADER, TOKEN);
            if (bad != null) {
                r.addHeader(MarketInternalTokenFilter.COMPANY_HEADER, bad);
            }
            r.setParameter("company_id", "7");
            MockFilterChain chain = new MockFilterChain();
            MockHttpServletResponse resp = run(filter(TOKEN), r, chain);
            assertEquals(422, resp.getStatus(), "company=" + bad);
            assertTrue(resp.getContentAsString().contains("VALIDATION_FAILED"));
            assertNull(chain.getRequest());
        }
    }

    @Test
    void proxiedRequestsAre404EvenWithValidToken() throws Exception {
        for (String header : MarketInternalTokenFilter.PROXY_HEADERS) {
            MockHttpServletRequest r = authorized(PATH);
            r.addHeader(header, "1.2.3.4");
            MockFilterChain chain = new MockFilterChain();
            assertEquals(404, run(filter(TOKEN), r, chain).getStatus(), header);
            assertNull(chain.getRequest());
        }
    }

    @Test
    void nonLoopbackIs404() throws Exception {
        MockHttpServletRequest r = authorized(PATH);
        r.setRemoteAddr("10.0.0.8");
        MockFilterChain chain = new MockFilterChain();
        assertEquals(404, run(filter(TOKEN), r, chain).getStatus());
    }

    @Test
    void uncleanPathsAre404() throws Exception {
        for (String uri : new String[] {
                "/internal/market/../api/v1/qr-configs",
                "/internal/market/%2e%2e/api/v1/qr-configs",
                "/internal/market/x;jsessionid=1",
                "/internal/market//x",
                "/internal/market/./x"}) {
            MockFilterChain chain = new MockFilterChain();
            assertEquals(404, run(filter(TOKEN), authorized(uri), chain).getStatus(), uri);
            assertNull(chain.getRequest());
        }
        // 原文不在前缀下、规范化后落进前缀：同样 404，不能让它溜去走别的鉴权分支
        MockHttpServletRequest sneaky = authorized("/api/../internal/market/ping");
        sneaky.setServletPath("/internal/market/ping");
        MockFilterChain chain = new MockFilterChain();
        assertEquals(404, run(filter(TOKEN), sneaky, chain).getStatus());
    }

    @Test
    void otherPathsAreNotTouched() throws Exception {
        MockFilterChain chain = new MockFilterChain();
        MockHttpServletResponse resp = run(filter(""), request("/api/v1/qr-configs"), chain);
        assertEquals(200, resp.getStatus());
        assertTrue(chain.getRequest() != null);
        MockFilterChain chain2 = new MockFilterChain();
        run(filter(""), request("/internal/marketing/x"), chain2);
        assertTrue(chain2.getRequest() != null);
    }

    @Test
    void validRequestPassesWithTrustedCompanyOnly() throws Exception {
        MockHttpServletRequest r = authorized(PATH + "?company_id=9");
        r.setParameter("company_id", "9");
        r.addHeader(MarketInternalTokenFilter.USER_HEADER, "55");
        AtomicReference<Long> seen = new AtomicReference<>();
        MockFilterChain chain = new MockFilterChain(new jakarta.servlet.http.HttpServlet() {
            @Override
            protected void service(jakarta.servlet.http.HttpServletRequest req, jakarta.servlet.http.HttpServletResponse res) {
                seen.set(TenantContext.getCompanyId());
            }
        });
        MockHttpServletResponse resp = run(filter(" " + TOKEN + " "), r, chain);
        assertEquals(200, resp.getStatus());
        assertEquals(7L, seen.get());
        assertEquals(7L, r.getAttribute(MarketInternalTokenFilter.ATTR_COMPANY_ID));
        assertEquals(55L, r.getAttribute(MarketInternalTokenFilter.ATTR_USER_ID));
        assertNull(TenantContext.getCompanyId(), "请求结束要清掉租户上下文");
    }

    @Test
    void authPathMatcherSkipsBearerOnlyForMarketPrefix() {
        assertTrue(AuthPathMatcher.isPublic("/internal/market/qr-configs/export?ids=1"));
        assertTrue(AuthPathMatcher.isPublic("/internal/market"));
        assertFalse(AuthPathMatcher.isPublic("/internal/marketing"));
        assertFalse(AuthPathMatcher.isPublic("/internal"));
        assertFalse(AuthPathMatcher.isPublic("/api/v1/qr-configs"));
        assertFalse(AuthPathMatcher.isPublic("/api/v1/internal/market/x"));
    }
}
