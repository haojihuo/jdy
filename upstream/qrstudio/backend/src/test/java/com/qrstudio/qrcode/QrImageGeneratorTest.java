package com.qrstudio.qrcode;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertTrue;

import org.junit.jupiter.api.Test;

class QrImageGeneratorTest {

    @Test
    void toPngProducesPngMagicBytes() {
        QrImageGenerator generator = new QrImageGenerator();
        byte[] png = generator.toPng("http://127.0.0.1:18080/q/Abc12345", 200);

        assertTrue(png.length > 100);
        assertEquals((byte) 0x89, png[0]);
        assertEquals((byte) 0x50, png[1]); // P
        assertEquals((byte) 0x4E, png[2]); // N
        assertEquals((byte) 0x47, png[3]); // G
    }
}
