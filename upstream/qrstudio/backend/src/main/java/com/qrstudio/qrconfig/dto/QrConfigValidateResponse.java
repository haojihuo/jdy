package com.qrstudio.qrconfig.dto;

import java.util.ArrayList;
import java.util.List;
import java.util.Map;

/**
 * 对齐 frontend VALIDATION_RULES 的校验返回结构。
 */
public class QrConfigValidateResponse {

    private Map<String, Object> duplicate;
    private Map<String, Object> sameName;
    private List<Map<String, String>> errors = new ArrayList<>();
    private List<Map<String, String>> warnings = new ArrayList<>();

    public Map<String, Object> getDuplicate() {
        return duplicate;
    }

    public void setDuplicate(Map<String, Object> duplicate) {
        this.duplicate = duplicate;
    }

    public Map<String, Object> getSameName() {
        return sameName;
    }

    public void setSameName(Map<String, Object> sameName) {
        this.sameName = sameName;
    }

    public List<Map<String, String>> getErrors() {
        return errors;
    }

    public void setErrors(List<Map<String, String>> errors) {
        this.errors = errors == null ? new ArrayList<>() : errors;
    }

    public List<Map<String, String>> getWarnings() {
        return warnings;
    }

    public void setWarnings(List<Map<String, String>> warnings) {
        this.warnings = warnings == null ? new ArrayList<>() : warnings;
    }
}
