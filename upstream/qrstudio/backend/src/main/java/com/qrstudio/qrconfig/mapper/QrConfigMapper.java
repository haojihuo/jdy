package com.qrstudio.qrconfig.mapper;

import com.baomidou.mybatisplus.core.mapper.BaseMapper;
import com.qrstudio.qrconfig.entity.QrConfig;
import java.time.LocalDateTime;
import org.apache.ibatis.annotations.Mapper;
import org.apache.ibatis.annotations.Param;
import org.apache.ibatis.annotations.Select;
import org.apache.ibatis.annotations.Update;

@Mapper
public interface QrConfigMapper extends BaseMapper<QrConfig> {

    @Select("""
            SELECT COUNT(*) FROM qr_config WHERE deleted_at IS NULL AND status = 'enabled'
            """)
    long countEnabled();

    @Update("""
            UPDATE qr_config
               SET scan_count = COALESCE(scan_count, 0) + 1,
                   updated_at = #{scannedAt}
             WHERE id = #{id}
               AND deleted_at IS NULL
            """)
    int incrementScanCount(@Param("id") Long id, @Param("scannedAt") LocalDateTime scannedAt);

    /** 同一业务判重范围串行创建。1 获得，0 超时，null 出错。 */
    @Select("SELECT GET_LOCK(#{name}, #{timeoutSeconds})")
    Integer acquireBusinessLock(@Param("name") String name, @Param("timeoutSeconds") int timeoutSeconds);

    @Select("SELECT RELEASE_LOCK(#{name})")
    Integer releaseBusinessLock(@Param("name") String name);
}
