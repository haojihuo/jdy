package com.qrstudio.market;

import com.qrstudio.common.ApiException;
import java.util.List;
import java.util.Map;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import org.springframework.core.Ordered;
import org.springframework.core.annotation.Order;
import org.springframework.dao.DuplicateKeyException;
import org.springframework.http.HttpStatus;
import org.springframework.http.ResponseEntity;
import org.springframework.http.converter.HttpMessageNotReadableException;
import org.springframework.web.bind.MissingServletRequestParameterException;
import org.springframework.web.bind.annotation.ExceptionHandler;
import org.springframework.web.bind.annotation.RestControllerAdvice;
import org.springframework.web.method.annotation.MethodArgumentTypeMismatchException;

/**
 * jdy2-market: MG —— 只作用于 {@link MarketQrController} 的异常出口，把一切错误都变成 {@code {code, message, data}}。
 * <p>排在上游 GlobalExceptionHandler 之前；不影响管理端接口原有的 {@code {message, code, traceId}} 错误体。</p>
 */
@RestControllerAdvice(assignableTypes = MarketQrController.class)
@Order(Ordered.HIGHEST_PRECEDENCE)
public class MarketExceptionAdvice {

    private static final Logger log = LoggerFactory.getLogger(MarketExceptionAdvice.class);

    @ExceptionHandler(MarketApiException.class)
    public ResponseEntity<MarketResponse> market(MarketApiException ex) {
        return ResponseEntity.status(ex.getStatus())
                .body(MarketResponse.error(ex.getCode(), ex.getMessage(), ex.getData()));
    }

    /** 上游抛的业务异常（如 TENANT_DATABASE_MISSING、DATA_SOURCE_MISSING）原样透传 code。 */
    @ExceptionHandler(ApiException.class)
    public ResponseEntity<MarketResponse> upstream(ApiException ex) {
        HttpStatus status = ex.getStatus() == null ? HttpStatus.INTERNAL_SERVER_ERROR : ex.getStatus();
        return ResponseEntity.status(status).body(MarketResponse.error(ex.getCode(), ex.getMessage(), null));
    }

    @ExceptionHandler({HttpMessageNotReadableException.class, MethodArgumentTypeMismatchException.class,
            MissingServletRequestParameterException.class})
    public ResponseEntity<MarketResponse> badInput(Exception ex) {
        return ResponseEntity.status(HttpStatus.UNPROCESSABLE_ENTITY).body(MarketResponse.error(
                "VALIDATION_FAILED", "请求格式无效", Map.of("errors", Map.of("body", List.of("JSON 或参数格式无效")))));
    }

    @ExceptionHandler(DuplicateKeyException.class)
    public ResponseEntity<MarketResponse> duplicate(DuplicateKeyException ex) {
        return ResponseEntity.status(HttpStatus.CONFLICT)
                .body(MarketResponse.error("DUPLICATE", "唯一约束冲突", null));
    }

    @ExceptionHandler(Exception.class)
    public ResponseEntity<MarketResponse> other(Exception ex) {
        log.error("market internal api error", ex);
        return ResponseEntity.status(HttpStatus.INTERNAL_SERVER_ERROR)
                .body(MarketResponse.error("INTERNAL_ERROR", "服务器内部错误", null));
    }
}
