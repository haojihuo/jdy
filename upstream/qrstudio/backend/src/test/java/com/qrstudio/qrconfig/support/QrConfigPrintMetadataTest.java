package com.qrstudio.qrconfig.support;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertFalse;
import static org.junit.jupiter.api.Assertions.assertNull;
import static org.junit.jupiter.api.Assertions.assertTrue;

import org.junit.jupiter.api.Test;

class QrConfigPrintMetadataTest {

    @Test
    void fieldCodeIsPrintTemplateAvailableWithoutScanAction() {
        QrConfigPrintMetadata.Values values = QrConfigPrintMetadata.from("field", "view_list");
        assertNull(values.scanAction());
        assertNull(values.viewMode());
        assertTrue(values.printTemplateAvailable());
    }

    @Test
    void entryCreateMapsToFormEdit() {
        QrConfigPrintMetadata.Values values = QrConfigPrintMetadata.from("entry", "create");
        assertEquals("form_edit", values.scanAction());
        assertNull(values.viewMode());
        assertTrue(values.printTemplateAvailable());
    }

    @Test
    void entryViewListMapsToViewDataList() {
        QrConfigPrintMetadata.Values values = QrConfigPrintMetadata.from("entry", "view_list");
        assertEquals("view_data", values.scanAction());
        assertEquals("list", values.viewMode());
        assertTrue(values.printTemplateAvailable());
    }

    @Test
    void legacyEntryViewTreatedAsViewList() {
        QrConfigPrintMetadata.Values values = QrConfigPrintMetadata.from("entry", "view");
        assertEquals("view_data", values.scanAction());
        assertEquals("list", values.viewMode());
        assertTrue(values.printTemplateAvailable());
        assertEquals("view_list", QrConfigPrintMetadata.normalizeEntryPurpose("view"));
    }

    @Test
    void systemEntryJumpAndViewSingleAreNotPrintTemplateAvailable() {
        QrConfigPrintMetadata.Values entrance = QrConfigPrintMetadata.from("entry", "system_entry");
        assertEquals("entrance", entrance.scanAction());
        assertFalse(entrance.printTemplateAvailable());

        QrConfigPrintMetadata.Values single = QrConfigPrintMetadata.from("entry", "view_single");
        assertEquals("view_data", single.scanAction());
        assertEquals("record", single.viewMode());
        assertFalse(single.printTemplateAvailable());

        QrConfigPrintMetadata.Values jump = QrConfigPrintMetadata.from("entry", "jump");
        assertEquals("redirect", jump.scanAction());
        assertFalse(jump.printTemplateAvailable());
    }
}
