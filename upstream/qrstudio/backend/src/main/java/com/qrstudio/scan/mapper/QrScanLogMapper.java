package com.qrstudio.scan.mapper;

import com.baomidou.mybatisplus.core.mapper.BaseMapper;
import com.qrstudio.scan.entity.QrScanLog;
import com.qrstudio.scan.dto.QrCodeScanStats;
import com.qrstudio.scan.dto.QrConfigScanStats;
import java.util.Collection;
import java.util.List;
import org.apache.ibatis.annotations.Mapper;
import org.apache.ibatis.annotations.Param;
import org.apache.ibatis.annotations.Select;

@Mapper
public interface QrScanLogMapper extends BaseMapper<QrScanLog> {

    @Select("""
            <script>
            SELECT config_id AS configId,
                   SUM(CASE WHEN result_code = 'SUCCESS' THEN 1 ELSE 0 END) AS successScanCount,
                   SUM(CASE WHEN result_code IN
                       <foreach collection="abnormalResultCodes" item="resultCode" open="(" separator="," close=")">
                           #{resultCode}
                       </foreach>
                       THEN 1 ELSE 0 END) AS abnormalScanCount,
                   COUNT(*) AS totalScanCount
              FROM qr_scan_log
             WHERE config_id IN
               <foreach collection="configIds" item="configId" open="(" separator="," close=")">
                   #{configId}
               </foreach>
             GROUP BY config_id
            </script>
            """)
    List<QrConfigScanStats> aggregateByConfigIds(
            @Param("configIds") Collection<Long> configIds,
            @Param("abnormalResultCodes") Collection<String> abnormalResultCodes);

    @Select("""
            <script>
            SELECT qr_code_id AS qrCodeId,
                   SUM(CASE WHEN result_code = 'SUCCESS' THEN 1 ELSE 0 END) AS successScanCount,
                   SUM(CASE WHEN result_code IN
                       <foreach collection="abnormalResultCodes" item="resultCode" open="(" separator="," close=")">
                           #{resultCode}
                       </foreach>
                       THEN 1 ELSE 0 END) AS abnormalScanCount,
                   COUNT(*) AS totalScanCount
              FROM qr_scan_log
             WHERE qr_code_id IN
               <foreach collection="qrCodeIds" item="qrCodeId" open="(" separator="," close=")">
                   #{qrCodeId}
               </foreach>
             GROUP BY qr_code_id
            </script>
            """)
    List<QrCodeScanStats> aggregateByQrCodeIds(
            @Param("qrCodeIds") Collection<Long> qrCodeIds,
            @Param("abnormalResultCodes") Collection<String> abnormalResultCodes);
}
