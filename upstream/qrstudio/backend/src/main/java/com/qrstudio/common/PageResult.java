package com.qrstudio.common;

import java.util.Collections;
import java.util.List;

/**
 * 列表接口通用返回：{ items, total }。
 */
public record PageResult<T>(List<T> items, long total) {

    public static <T> PageResult<T> empty() {
        return new PageResult<>(Collections.emptyList(), 0);
    }
}
