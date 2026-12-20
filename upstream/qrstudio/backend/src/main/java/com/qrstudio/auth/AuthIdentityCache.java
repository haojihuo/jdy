package com.qrstudio.auth;

import com.qrstudio.config.QrStudioProperties;
import java.time.Instant;
import java.util.Iterator;
import java.util.Map;
import java.util.Optional;
import java.util.concurrent.ConcurrentHashMap;
import org.springframework.stereotype.Component;
import org.springframework.util.StringUtils;

/**
 * 已通过统一外部认证的短时身份缓存（按 Token 指纹）。
 * <p>有明确 TTL 与容量上限；津点云退出/换号后指纹变化或上游失败即失效。</p>
 */
@Component
public class AuthIdentityCache {

    private final QrStudioProperties properties;
    private final ConcurrentHashMap<String, Entry> cache = new ConcurrentHashMap<>();

    public AuthIdentityCache(QrStudioProperties properties) {
        this.properties = properties;
    }

    public Optional<AuthPrincipal> get(String tokenFingerprint) {
        if (!StringUtils.hasText(tokenFingerprint) || ttlSeconds() <= 0) {
            return Optional.empty();
        }
        Entry entry = cache.get(tokenFingerprint);
        if (entry == null) {
            return Optional.empty();
        }
        if (!entry.expiresAt.isAfter(Instant.now())) {
            cache.remove(tokenFingerprint, entry);
            return Optional.empty();
        }
        return Optional.of(entry.principal);
    }

    public void put(String tokenFingerprint, AuthPrincipal principal) {
        if (!StringUtils.hasText(tokenFingerprint) || principal == null || ttlSeconds() <= 0) {
            return;
        }
        evictIfNeeded();
        cache.put(tokenFingerprint, new Entry(principal, Instant.now().plusSeconds(ttlSeconds())));
    }

    public void invalidate(String tokenFingerprint) {
        if (StringUtils.hasText(tokenFingerprint)) {
            cache.remove(tokenFingerprint);
        }
    }

    int size() {
        return cache.size();
    }

    private void evictIfNeeded() {
        int max = Math.max(properties.getAuth().getIdentityCacheMaxEntries(), 1);
        if (cache.size() < max) {
            return;
        }
        Instant now = Instant.now();
        cache.entrySet().removeIf(e -> !e.getValue().expiresAt.isAfter(now));
        while (cache.size() >= max) {
            Iterator<Map.Entry<String, Entry>> it = cache.entrySet().iterator();
            if (!it.hasNext()) {
                break;
            }
            it.next();
            it.remove();
        }
    }

    private int ttlSeconds() {
        return properties.getAuth().getIdentityCacheTtlSeconds();
    }

    private record Entry(AuthPrincipal principal, Instant expiresAt) {
    }
}
