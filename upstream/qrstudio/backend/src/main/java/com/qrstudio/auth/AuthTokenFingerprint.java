package com.qrstudio.auth;

import java.nio.charset.StandardCharsets;
import java.security.MessageDigest;
import java.security.NoSuchAlgorithmException;
import java.util.HexFormat;
import org.springframework.util.StringUtils;

/**
 * Cube Token 指纹：只存摘要，不存完整 Token。
 */
public final class AuthTokenFingerprint {

    private AuthTokenFingerprint() {
    }

    /**
     * @param authorizationHeaderOrToken 完整 {@code Bearer xxx} 或裸 token
     */
    public static String fromAuthorization(String authorizationHeaderOrToken) {
        if (!StringUtils.hasText(authorizationHeaderOrToken)) {
            throw new IllegalArgumentException("token 不能为空");
        }
        String raw = authorizationHeaderOrToken.trim();
        if (raw.length() >= 7 && raw.regionMatches(true, 0, "Bearer ", 0, 7)) {
            raw = raw.substring(7).trim();
        } else if (raw.equalsIgnoreCase("Bearer")) {
            raw = "";
        }
        if (!StringUtils.hasText(raw)) {
            throw new IllegalArgumentException("token 不能为空");
        }
        try {
            MessageDigest digest = MessageDigest.getInstance("SHA-256");
            byte[] hash = digest.digest(raw.getBytes(StandardCharsets.UTF_8));
            return HexFormat.of().formatHex(hash);
        } catch (NoSuchAlgorithmException ex) {
            throw new IllegalStateException("SHA-256 不可用", ex);
        }
    }
}
