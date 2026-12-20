package com.qrstudio.integration.cube.dto;

import com.fasterxml.jackson.annotation.JsonIgnoreProperties;
import com.fasterxml.jackson.annotation.JsonProperty;
import java.util.ArrayList;
import java.util.List;

/**
 * 津点云 GET /api/v1/forms/instances 响应。
 */
@JsonIgnoreProperties(ignoreUnknown = true)
public class CubeFormInstancesResponse {

    private List<CubeFormInstanceDto> items = new ArrayList<>();
    private Pagination pagination = new Pagination();

    public List<CubeFormInstanceDto> getItems() {
        return items;
    }

    public void setItems(List<CubeFormInstanceDto> items) {
        this.items = items == null ? new ArrayList<>() : items;
    }

    public Pagination getPagination() {
        return pagination;
    }

    public void setPagination(Pagination pagination) {
        this.pagination = pagination == null ? new Pagination() : pagination;
    }

    @JsonIgnoreProperties(ignoreUnknown = true)
    public static class Pagination {
        private long total;
        private int page;
        @JsonProperty("per_page")
        private int perPage;
        @JsonProperty("last_page")
        private int lastPage;

        public long getTotal() {
            return total;
        }

        public void setTotal(long total) {
            this.total = total;
        }

        public int getPage() {
            return page;
        }

        public void setPage(int page) {
            this.page = page;
        }

        public int getPerPage() {
            return perPage;
        }

        public void setPerPage(int perPage) {
            this.perPage = perPage;
        }

        public int getLastPage() {
            return lastPage;
        }

        public void setLastPage(int lastPage) {
            this.lastPage = lastPage;
        }
    }
}
