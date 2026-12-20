package com.qrstudio.auth;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertNotEquals;
import static org.junit.jupiter.api.Assertions.assertThrows;

import org.junit.jupiter.api.Test;

class AuthTokenFingerprintTest {

    @Test
    void stripsBearerPrefix() {
        String fromBare = AuthTokenFingerprint.fromAuthorization("abc123");
        String fromHeader = AuthTokenFingerprint.fromAuthorization("Bearer abc123");
        assertEquals(fromBare, fromHeader);
    }

    @Test
    void differentTokensDiffer() {
        assertNotEquals(
                AuthTokenFingerprint.fromAuthorization("token-a"),
                AuthTokenFingerprint.fromAuthorization("token-b"));
    }

    @Test
    void rejectsBlank() {
        assertThrows(IllegalArgumentException.class, () -> AuthTokenFingerprint.fromAuthorization(""));
        assertThrows(IllegalArgumentException.class, () -> AuthTokenFingerprint.fromAuthorization("Bearer"));
        assertThrows(IllegalArgumentException.class, () -> AuthTokenFingerprint.fromAuthorization("Bearer   "));
    }
}

