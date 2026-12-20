package com.qrstudio.integration.cube.service;

import static org.junit.jupiter.api.Assertions.assertDoesNotThrow;
import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertThrows;
import static org.junit.jupiter.api.Assertions.assertTrue;
import static org.mockito.ArgumentMatchers.anyLong;
import static org.mockito.ArgumentMatchers.anyString;
import static org.mockito.ArgumentMatchers.eq;
import static org.mockito.Mockito.never;
import static org.mockito.Mockito.verify;
import static org.mockito.Mockito.when;

import com.fasterxml.jackson.databind.ObjectMapper;
import com.fasterxml.jackson.databind.node.ArrayNode;
import com.fasterxml.jackson.databind.node.ObjectNode;
import com.qrstudio.common.ApiException;
import com.qrstudio.config.QrStudioProperties;
import com.qrstudio.integration.cube.client.CubePermissionClient;
import com.qrstudio.integration.cube.dto.CubeAdminPermEffectiveDto;
import com.qrstudio.integration.cube.dto.CubeMemberMenuEffectiveDto;
import java.util.List;
import java.util.Optional;
import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;
import org.junit.jupiter.api.extension.ExtendWith;
import org.mockito.Mock;
import org.mockito.junit.jupiter.MockitoExtension;
import org.springframework.http.HttpStatus;

@ExtendWith(MockitoExtension.class)
class CubePermissionServiceTest {

    @Mock
    private CubePermissionClient permissionClient;

    private QrStudioProperties properties;
    private CubePermissionService service;
    private final ObjectMapper mapper = new ObjectMapper();

    @BeforeEach
    void setUp() {
        properties = new QrStudioProperties();
        service = new CubePermissionService(permissionClient, properties);
    }

    @Test
    void superAdminAllowed() {
        CubeAdminPermEffectiveDto dto = new CubeAdminPermEffectiveDto();
        dto.setPermissionLevel("super_admin");
        when(permissionClient.fetchAdminPermEffective("Bearer t", 1L, 2L)).thenReturn(Optional.of(dto));

        assertDoesNotThrow(() -> service.assertCanEnterQrStudio("Bearer t", 1L, 2L));
        verify(permissionClient, never()).fetchUsersMenu(anyString(), anyLong());
    }

    @Test
    void adminWithQrCodeSettingsAllowed() {
        CubeAdminPermEffectiveDto dto = new CubeAdminPermEffectiveDto();
        dto.setPermissionLevel("admin");
        dto.setPermKeys(List.of("other", "qrCodeSettings"));
        when(permissionClient.fetchAdminPermEffective("Bearer t", 1L, 2L)).thenReturn(Optional.of(dto));

        assertDoesNotThrow(() -> service.assertCanEnterQrStudio("Bearer t", 1L, 2L));
    }

    @Test
    void adminWithoutPermissionDenied() {
        CubeAdminPermEffectiveDto dto = new CubeAdminPermEffectiveDto();
        dto.setPermissionLevel("admin");
        dto.setPermKeys(List.of("cubeSettings"));
        when(permissionClient.fetchAdminPermEffective("Bearer t", 1L, 2L)).thenReturn(Optional.of(dto));

        ApiException ex = assertThrows(ApiException.class,
                () -> service.assertCanEnterQrStudio("Bearer t", 1L, 2L));
        assertEquals(HttpStatus.FORBIDDEN, ex.getStatus());
        assertEquals("NO_QR_PERMISSION", ex.getCode());
    }

    @Test
    void employeeWithoutRouteDenied() {
        CubeAdminPermEffectiveDto admin = new CubeAdminPermEffectiveDto();
        admin.setPermissionLevel("employee");
        when(permissionClient.fetchAdminPermEffective("Bearer t", 1L, 2L)).thenReturn(Optional.of(admin));

        CubeMemberMenuEffectiveDto member = new CubeMemberMenuEffectiveDto();
        member.setRouteKeys(List.of("basic-settings_cube"));
        when(permissionClient.fetchMemberMenuEffective("Bearer t", 1L, 2L)).thenReturn(Optional.of(member));

        ApiException ex = assertThrows(ApiException.class,
                () -> service.assertCanEnterQrStudio("Bearer t", 1L, 2L));
        assertEquals("NO_QR_PERMISSION", ex.getCode());
    }

    @Test
    void employeeWithRouteAllowed() {
        CubeAdminPermEffectiveDto admin = new CubeAdminPermEffectiveDto();
        admin.setPermissionLevel("employee");
        when(permissionClient.fetchAdminPermEffective("Bearer t", 1L, 2L)).thenReturn(Optional.of(admin));

        CubeMemberMenuEffectiveDto member = new CubeMemberMenuEffectiveDto();
        member.setRouteKeys(List.of("basic-settings_qr-code"));
        when(permissionClient.fetchMemberMenuEffective("Bearer t", 1L, 2L)).thenReturn(Optional.of(member));

        assertDoesNotThrow(() -> service.assertCanEnterQrStudio("Bearer t", 1L, 2L));
    }

    @Test
    void fallsBackToUsersMenuWhenEffectiveMissing() {
        when(permissionClient.fetchAdminPermEffective(anyString(), anyLong(), anyLong()))
                .thenReturn(Optional.empty());
        ObjectNode root = mapper.createObjectNode();
        ArrayNode menus = root.putArray("menus");
        ObjectNode child = menus.addObject();
        child.put("routeKey", "basic-settings_qr-code");
        when(permissionClient.fetchUsersMenu(eq("Bearer t"), eq(1L))).thenReturn(root);

        assertDoesNotThrow(() -> service.assertCanEnterQrStudio("Bearer t", 1L, 2L));
    }

    @Test
    void menuContainsRouteWalksChildren() {
        ObjectNode root = mapper.createObjectNode();
        ArrayNode menus = root.putArray("menus");
        ObjectNode parent = menus.addObject();
        parent.put("routeKey", "basic-settings");
        ArrayNode children = parent.putArray("children");
        children.addObject().put("routeKey", "basic-settings_qr-code");

        assertTrue(CubePermissionService.menuContainsRoute(root, "basic-settings_qr-code"));
    }
}
