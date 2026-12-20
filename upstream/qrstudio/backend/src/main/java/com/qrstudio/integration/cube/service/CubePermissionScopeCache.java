package com.qrstudio.integration.cube.service;

import com.qrstudio.config.QrStudioProperties;
import java.time.Instant;
import java.util.Iterator;
import java.util.Map;
import java.util.Optional;
import java.util.Set;
import java.util.concurrent.ConcurrentHashMap;
import org.springframework.stereotype.Component;

/**
 * 缓存当前账号在 CUBE 中的系统、表单可见范围。
 *
 * <p>这里只保存 token 指纹对应的权限 ID 集合，不保存 Bearer Token 本身。缓存用于减少列表初始化时
 * 重复调用津点云；真正的业务数据查询和写操作仍由 {@link CubeSystemService} 重新校验。</p>
 */
@Component
public class CubePermissionScopeCache {

    private final QrStudioProperties properties;
    private final ConcurrentHashMap<String, Entry> entries = new ConcurrentHashMap<>();
    private final ConcurrentHashMap<String, ValueEntry> values = new ConcurrentHashMap<>();

    public CubePermissionScopeCache(QrStudioProperties properties) {
        this.properties = properties;
    }

    public Optional<Set<String>> get(String key) {
        if (key == null || ttlSeconds() <= 0) {
            return Optional.empty();
        }
        Entry entry = entries.get(key);
        if (entry == null) {
            return Optional.empty();
        }
        if (!entry.expiresAt().isAfter(Instant.now())) {
            entries.remove(key, entry);
            return Optional.empty();
        }
        return Optional.of(entry.ids());
    }

    public void put(String key, Set<String> ids) {
        if (key == null || ids == null || ttlSeconds() <= 0) {
            return;
        }
        evictIfNeeded();
        entries.put(key, new Entry(Set.copyOf(ids), Instant.now().plusSeconds(ttlSeconds())));
    }

    public Optional<Object> getValue(String key) {
        if (key == null || ttlSeconds() <= 0) {
            return Optional.empty();
        }
        ValueEntry entry = values.get(key);
        if (entry == null) {
            return Optional.empty();
        }
        if (!entry.expiresAt().isAfter(Instant.now())) {
            values.remove(key, entry);
            return Optional.empty();
        }
        return Optional.ofNullable(entry.value());
    }

    public void putValue(String key, Object value) {
        if (key == null || value == null || ttlSeconds() <= 0) {
            return;
        }
        evictValuesIfNeeded();
        values.put(key, new ValueEntry(value, Instant.now().plusSeconds(ttlSeconds())));
    }

    public void invalidate(String key) {
        if (key != null) {
            entries.remove(key);
            values.remove(key);
        }
    }

    private void evictIfNeeded() {
        int max = Math.max(properties.getAuth().getIdentityCacheMaxEntries(), 1);
        if (entries.size() < max) {
            return;
        }
        Instant now = Instant.now();
        entries.entrySet().removeIf(entry -> !entry.getValue().expiresAt().isAfter(now));
        while (entries.size() >= max) {
            Iterator<Map.Entry<String, Entry>> iterator = entries.entrySet().iterator();
            if (!iterator.hasNext()) {
                break;
            }
            iterator.next();
            iterator.remove();
        }
    }

    private void evictValuesIfNeeded() {
        int max = Math.max(properties.getAuth().getIdentityCacheMaxEntries(), 1);
        if (values.size() < max) {
            return;
        }
        Instant now = Instant.now();
        values.entrySet().removeIf(entry -> !entry.getValue().expiresAt().isAfter(now));
        while (values.size() >= max) {
            Iterator<Map.Entry<String, ValueEntry>> iterator = values.entrySet().iterator();
            if (!iterator.hasNext()) {
                break;
            }
            iterator.next();
            iterator.remove();
        }
    }

    private int ttlSeconds() {
        return properties.getAuth().getIdentityCacheTtlSeconds();
    }

    private record Entry(Set<String> ids, Instant expiresAt) {
    }

    private record ValueEntry(Object value, Instant expiresAt) {
    }
}
