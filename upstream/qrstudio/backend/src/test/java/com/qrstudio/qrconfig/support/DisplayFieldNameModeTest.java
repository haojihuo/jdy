package com.qrstudio.qrconfig.support;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertNull;

import org.junit.jupiter.api.Test;

class DisplayFieldNameModeTest {

    @Test
    void classifiesLegacyFieldWithoutCaseFolding() {
        assertEquals(DisplayFieldNameMode.FIELD_NAME, DisplayFieldNameMode.classifyLegacyField("姓名", "姓名"));
        assertEquals(DisplayFieldNameMode.CUSTOM, DisplayFieldNameMode.classifyLegacyField("姓名", "Name"));
        assertEquals(DisplayFieldNameMode.CUSTOM, DisplayFieldNameMode.classifyLegacyField("姓名", "  "));
        assertEquals(DisplayFieldNameMode.FIELD_NAME, DisplayFieldNameMode.classifyLegacyField("  ", null));
    }

    @Test
    void responseKeepsExplicitModeAndLeavesFixedUntouched() {
        assertEquals("custom", DisplayFieldNameMode.responseMode("custom", "姓名", "姓名"));
        assertEquals("field_name", DisplayFieldNameMode.responseMode("field", "编号", "编号"));
        assertEquals("fixed", DisplayFieldNameMode.responseMode("fixed", "说明", null));
    }

    @Test
    void fingerprintIgnoresNameMode() {
        assertEquals(
                DisplayFieldNameMode.fingerprintItem("f1", "姓名", 0),
                DisplayFieldNameMode.fingerprintItem("f1", "姓名", 0));
        assertNull(DisplayFieldNameMode.storedMode("fixed"));
        assertNull(DisplayFieldNameMode.storedMode("表单字段"));
        assertEquals(DisplayFieldNameMode.CUSTOM, DisplayFieldNameMode.storedMode("自定义名称"));
        assertEquals(DisplayFieldNameMode.FIELD_NAME, DisplayFieldNameMode.storedMode("field_name"));
    }
}
