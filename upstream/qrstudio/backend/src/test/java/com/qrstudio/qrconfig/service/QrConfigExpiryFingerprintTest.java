package com.qrstudio.qrconfig.service;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertNotEquals;
import static org.junit.jupiter.api.Assertions.assertNull;

import java.util.LinkedHashMap;
import java.util.Map;
import org.junit.jupiter.api.Test;

class QrConfigExpiryFingerprintTest {

    @Test
    void daysChangeAltersFingerprint() {
        Map<String, Object> before = new LinkedHashMap<>();
        Map<String, Object> after = new LinkedHashMap<>();
        QrConfigService.putExpiryFingerprint(before, "days", 30, "2026-08-01");
        QrConfigService.putExpiryFingerprint(after, "days", 60, "2026-09-01");

        assertEquals(30, before.get("validDays"));
        assertEquals(60, after.get("validDays"));
        assertNull(before.get("expiresAt"));
        assertNull(after.get("expiresAt"));
        assertNotEquals(before, after);
    }

    @Test
    void daysPolicyIgnoresExpiresAtDrift() {
        Map<String, Object> a = new LinkedHashMap<>();
        Map<String, Object> b = new LinkedHashMap<>();
        QrConfigService.putExpiryFingerprint(a, "days", 30, "2026-08-01");
        QrConfigService.putExpiryFingerprint(b, "days", 30, "2026-12-31");

        assertEquals(a, b);
    }

    @Test
    void datePolicyUsesExpiresAtNotValidDays() {
        Map<String, Object> a = new LinkedHashMap<>();
        Map<String, Object> b = new LinkedHashMap<>();
        QrConfigService.putExpiryFingerprint(a, "date", 30, "2026-08-01");
        QrConfigService.putExpiryFingerprint(b, "date", 90, "2026-08-01");

        assertEquals(a, b);
        assertEquals("2026-08-01", a.get("expiresAt"));
        assertNull(a.get("validDays"));
    }

    @Test
    void normalizeValidDaysDefaultsToThirty() {
        assertEquals(30, QrConfigService.normalizeValidDays(null));
        assertEquals(30, QrConfigService.normalizeValidDays(0));
        assertEquals(7, QrConfigService.normalizeValidDays(7));
    }
}
