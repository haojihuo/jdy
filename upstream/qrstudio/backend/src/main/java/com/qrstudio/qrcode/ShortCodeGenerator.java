package com.qrstudio.qrcode;

import java.security.SecureRandom;
import org.springframework.stereotype.Component;

/**
 * 生成不可预测的随机短码，避免使用连续数据库 ID。
 */
@Component
public class ShortCodeGenerator {

    private static final char[] ALPHABET =
            "ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789".toCharArray();
    private static final int DEFAULT_LENGTH = 8;
    private static final int MAX_ATTEMPTS = 16;

    private final SecureRandom random = new SecureRandom();

    public String next() {
        return next(DEFAULT_LENGTH);
    }

    public String next(int length) {
        if (length < 6 || length > 32) {
            throw new IllegalArgumentException("短码长度必须在 6~32 之间");
        }
        char[] chars = new char[length];
        for (int i = 0; i < length; i++) {
            chars[i] = ALPHABET[random.nextInt(ALPHABET.length)];
        }
        return new String(chars);
    }

    public int maxAttempts() {
        return MAX_ATTEMPTS;
    }
}
