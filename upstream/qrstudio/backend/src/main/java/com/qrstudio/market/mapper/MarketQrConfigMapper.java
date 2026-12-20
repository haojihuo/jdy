package com.qrstudio.market.mapper;

import org.apache.ibatis.annotations.Mapper;
import org.apache.ibatis.annotations.Param;
import org.apache.ibatis.annotations.Select;

/**
 * jdy2-market: MG —— 绕过 MyBatis-Plus 逻辑删除的只读查询。
 * <p>qr_config.client_request_id 是全表唯一（含已软删行）；BaseMapper 的查询会自动加 deleted_at IS NULL，
 * 看不到已删的那行，重复导入就会撞唯一索引。所以幂等回查必须连已删行一起看。</p>
 */
@Mapper
public interface MarketQrConfigMapper {

    /** 未删除返回 id，已软删返回 -id，没有返回 null。 */
    @Select("""
            SELECT CASE WHEN deleted_at IS NULL THEN id ELSE -id END
              FROM qr_config
             WHERE client_request_id = #{clientRequestId}
             LIMIT 1
            """)
    Long findSignedIdByClientRequestId(@Param("clientRequestId") String clientRequestId);
}
