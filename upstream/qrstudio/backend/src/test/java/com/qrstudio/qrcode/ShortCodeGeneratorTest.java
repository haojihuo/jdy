package com.qrstudio.qrcode;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertTrue;

import org.junit.jupiter.api.Test;

class ShortCodeGeneratorTest {

    @Test
    void nextGeneratesExpectedLengthAndAlphabet() {
        ShortCodeGenerator generator = new ShortCodeGenerator();
        String code = generator.next();
        assertEquals(8, code.length());
        assertTrue(code.chars().allMatch(ch ->
                (ch >= 'A' && ch <= 'Z')
                        || (ch >= 'a' && ch <= 'z')
                        || (ch >= '2' && ch <= '9')));
        assertTrue(code.indexOf('0') < 0);
        assertTrue(code.indexOf('O') < 0);
        assertTrue(code.indexOf('I') < 0);
        assertTrue(code.indexOf('l') < 0);
        assertTrue(code.indexOf('1') < 0);
    }
}
