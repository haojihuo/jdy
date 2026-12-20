package com.qrstudio.qrconfig.mapper;

import com.baomidou.mybatisplus.core.mapper.BaseMapper;
import com.qrstudio.qrconfig.entity.QrCode;
import java.time.LocalDateTime;
import org.apache.ibatis.annotations.Delete;
import org.apache.ibatis.annotations.Mapper;
import org.apache.ibatis.annotations.Param;
import org.apache.ibatis.annotations.Update;

@Mapper
public interface QrCodeMapper extends BaseMapper<QrCode> {

    /** 冲突回滚时物理删除，避免软删占用 short_code 唯一索引。 */
    @Delete("DELETE FROM qr_code WHERE id = #{id}")
    int physicalDeleteById(@Param("id") Long id);

    @Update("""
            UPDATE qr_code
               SET scan_count = COALESCE(scan_count, 0) + 1,
                   last_scanned_at = #{scannedAt},
                   updated_at = #{scannedAt}
             WHERE id = #{id}
               AND deleted_at IS NULL
            """)
    int incrementScanCount(@Param("id") Long id, @Param("scannedAt") LocalDateTime scannedAt);
}
