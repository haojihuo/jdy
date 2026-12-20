package com.qrstudio.integration.cube.dto;

/**
 * 津点云 system-apps 单条记录（网关/company-service 响应字段）。
 */
public class CubeSystemAppDto {

    private Long id;
    private String name;
    private String code;
    private String icon;

    public Long getId() {
        return id;
    }

    public void setId(Long id) {
        this.id = id;
    }

    public String getName() {
        return name;
    }

    public void setName(String name) {
        this.name = name;
    }

    public String getCode() {
        return code;
    }

    public void setCode(String code) {
        this.code = code;
    }

    public String getIcon() {
        return icon;
    }

    public void setIcon(String icon) {
        this.icon = icon;
    }
}
