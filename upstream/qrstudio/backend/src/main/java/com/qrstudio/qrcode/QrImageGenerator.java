package com.qrstudio.qrcode;

import com.google.zxing.BarcodeFormat;
import com.google.zxing.EncodeHintType;
import com.google.zxing.WriterException;
import com.google.zxing.client.j2se.MatrixToImageConfig;
import com.google.zxing.client.j2se.MatrixToImageWriter;
import com.google.zxing.common.BitMatrix;
import com.google.zxing.qrcode.QRCodeWriter;
import com.google.zxing.qrcode.decoder.ErrorCorrectionLevel;
import com.qrstudio.common.ApiException;
import java.io.ByteArrayOutputStream;
import java.io.IOException;
import java.util.EnumMap;
import java.util.Map;
import org.springframework.http.HttpStatus;
import org.springframework.stereotype.Component;
import org.springframework.util.StringUtils;

/**
 * 使用 ZXing 将扫码地址生成本地 PNG 图片，不调用第三方出图服务。
 */
@Component
public class QrImageGenerator {

    public static final int DEFAULT_SIZE = 300;
    private static final int MIN_SIZE = 120;
    private static final int MAX_SIZE = 1024;

    public byte[] toPng(String content) {
        return toPng(content, DEFAULT_SIZE);
    }

    public byte[] toPng(String content, int size) {
        if (!StringUtils.hasText(content)) {
            throw new ApiException(HttpStatus.BAD_REQUEST, "EMPTY_QR_CONTENT", "二维码内容不能为空");
        }
        int safeSize = Math.min(MAX_SIZE, Math.max(MIN_SIZE, size));
        Map<EncodeHintType, Object> hints = new EnumMap<>(EncodeHintType.class);
        hints.put(EncodeHintType.CHARACTER_SET, "UTF-8");
        hints.put(EncodeHintType.ERROR_CORRECTION, ErrorCorrectionLevel.M);
        hints.put(EncodeHintType.MARGIN, 1);

        try {
            BitMatrix matrix = new QRCodeWriter()
                    .encode(content.trim(), BarcodeFormat.QR_CODE, safeSize, safeSize, hints);
            ByteArrayOutputStream output = new ByteArrayOutputStream();
            MatrixToImageWriter.writeToStream(matrix, "PNG", output, new MatrixToImageConfig());
            return output.toByteArray();
        } catch (WriterException | IOException ex) {
            throw new ApiException(HttpStatus.INTERNAL_SERVER_ERROR, "QR_IMAGE_FAILED", "二维码图片生成失败");
        }
    }
}
