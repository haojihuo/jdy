<script setup lang="ts">
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useDebounceFn } from '@vueuse/core';
import { ElMessage } from 'element-plus';
import { amapConfig, isAmapConfigured } from '@/constants/map-sdk';
import { formatCoordinates, parseCoordinates } from '@/service/api/weixin';
import { createGeocoder, loadAmap } from '@/utils/amap-loader';

defineOptions({ name: 'AmapAddressPicker' });

const props = withDefaults(
  defineProps<{
    address: string;
    coordinates: string;
    disabled?: boolean;
  }>(),
  {
    disabled: false,
  },
);

const emit = defineEmits<{
  'update:address': [value: string];
  'update:coordinates': [value: string];
}>();

const t = {
  address: '\u5730\u5740',
  mapUnconfigured:
    '\u9AD8\u5FB7\u5730\u56FE\u672A\u914D\u7F6E\uFF1A\u8BF7\u5728 .env \u586B\u5199 VITE_AMAP_KEY \u4E0E VITE_AMAP_SECURITY_CODE',
  mapLoadFailed: '\u9AD8\u5FB7\u5730\u56FE\u52A0\u8F7D\u5931\u8D25',
  geocodeFailed: '\u672A\u89E3\u6790\u5230\u8BE5\u5730\u5740\u7684\u5750\u6807',
  coordsInvalid: '\u5750\u6807\u683C\u5F0F\u65E0\u6548',
};

const mapEl = ref<HTMLElement | null>(null);
const mapLoading = ref(false);
const configured = isAmapConfigured();
const statusText = ref(configured ? '' : t.mapUnconfigured);

let map: AMap.Map | null = null;
let marker: AMap.Marker | null = null;
let AMapNS: typeof AMap | null = null;
/** Avoid feedback loop when geocode writes coordinates */
let syncingFromGeocode = false;

function tryParseCoords(raw: string): [number, number] | null {
  try {
    const { lng, lat } = parseCoordinates(raw);
    if (lng === null || lat === null) return null;
    return [lng, lat];
  } catch {
    return null;
  }
}

function createOfficialMarkerIcon(): AMap.Icon {
  const [w, h] = amapConfig.markerIconSize;
  return new AMapNS!.Icon({
    image: amapConfig.markerIconUrl,
    size: new AMapNS!.Size(w, h),
    imageSize: new AMapNS!.Size(w, h),
    imageOffset: new AMapNS!.Pixel(0, 0),
  });
}

function ensureMarker(position: [number, number]) {
  if (!map || !AMapNS) return;
  const [w, h] = amapConfig.markerIconSize;
  if (!marker) {
    marker = new AMapNS.Marker({
      position,
      map,
      icon: createOfficialMarkerIcon(),
      // Anchor at pin tip so the tip sits on the coordinate
      offset: new AMapNS.Pixel(-Math.round(w / 2), -h),
    });
  } else {
    marker.setPosition(position);
    if (!marker.getMap()) {
      marker.setMap(map);
    }
  }
  map.setZoomAndCenter(amapConfig.defaultZoom, position);
}

function clearMarker() {
  if (marker) {
    marker.setMap(null);
    marker = null;
  }
}

async function geocodeAddress(address: string) {
  if (!configured || !address.trim()) return;
  if (!map || !AMapNS) return;

  try {
    const geocoder = await createGeocoder();
    await new Promise<void>((resolve) => {
      geocoder.getLocation(address.trim(), (status, result) => {
        if (status !== 'complete' || !result?.geocodes?.length) {
          ElMessage.warning(t.geocodeFailed);
          resolve();
          return;
        }
        const loc = result.geocodes[0].location as AMap.LngLat & {
          lng?: number;
          lat?: number;
          getLng?: () => number;
          getLat?: () => number;
        };
        const lng = typeof loc.getLng === 'function' ? loc.getLng() : Number(loc.lng);
        const lat = typeof loc.getLat === 'function' ? loc.getLat() : Number(loc.lat);
        if (!Number.isFinite(lng) || !Number.isFinite(lat)) {
          ElMessage.warning(t.geocodeFailed);
          resolve();
          return;
        }
        syncingFromGeocode = true;
        emit('update:coordinates', formatCoordinates(lng, lat));
        ensureMarker([lng, lat]);
        syncingFromGeocode = false;
        resolve();
      });
    });
  } catch (error) {
    ElMessage.error(error instanceof Error ? error.message : t.mapLoadFailed);
  }
}

const debouncedGeocode = useDebounceFn((address: string) => {
  geocodeAddress(address);
}, amapConfig.geocodeDebounceMs);

async function initMap() {
  if (!configured || !mapEl.value || map) return;

  mapLoading.value = true;
  statusText.value = '';
  try {
    AMapNS = await loadAmap();
    const initial = tryParseCoords(props.coordinates);
    map = new AMapNS.Map(mapEl.value, {
      zoom: amapConfig.defaultZoom,
      center: initial ?? amapConfig.fallbackCenter,
      viewMode: '2D',
    });
    if (initial) {
      ensureMarker(initial);
    } else if (props.address.trim()) {
      await geocodeAddress(props.address);
    }
    await nextTick();
    map.resize();
  } catch (error) {
    statusText.value = error instanceof Error ? error.message : t.mapLoadFailed;
    ElMessage.error(statusText.value);
  } finally {
    mapLoading.value = false;
  }
}

function onAddressInput(value: string) {
  emit('update:address', value);
  const trimmed = value.trim();
  if (trimmed) {
    debouncedGeocode(trimmed);
  }
}

function onCoordsInput(value: string) {
  emit('update:coordinates', value);
}

function onCoordsBlur() {
  const raw = props.coordinates.trim();
  if (!raw) {
    clearMarker();
    return;
  }
  const parsed = tryParseCoords(raw);
  if (!parsed) {
    ElMessage.warning(t.coordsInvalid);
    return;
  }
  ensureMarker(parsed);
}

watch(
  () => props.coordinates,
  (coords) => {
    if (syncingFromGeocode) return;
    const parsed = tryParseCoords(coords);
    if (!parsed) return;
    if (map) {
      ensureMarker(parsed);
    }
  },
);

onMounted(() => {
  initMap();
});

onBeforeUnmount(() => {
  clearMarker();
  if (map) {
    map.destroy();
    map = null;
  }
  AMapNS = null;
});
</script>

<template>
  <div class="amap-address-picker">
    <div class="amap-address-picker__inline">
      <ElInput
        :model-value="address"
        :placeholder="t.address"
        :disabled="disabled"
        @update:model-value="onAddressInput"
      />
      <ElInput
        :model-value="coordinates"
        placeholder="lng,lat"
        :disabled="disabled"
        @update:model-value="onCoordsInput"
        @blur="onCoordsBlur"
      />
    </div>
    <div v-loading="mapLoading" class="amap-address-picker__map">
      <div ref="mapEl" class="amap-address-picker__map-canvas" />
      <div v-if="statusText" class="amap-address-picker__map-status">{{ statusText }}</div>
    </div>
  </div>
</template>

<style scoped lang="scss">
.amap-address-picker {
  width: 100%;
}

.amap-address-picker__inline {
  display: flex;
  align-items: center;
  gap: 12px;
  width: 100%;
  margin-bottom: 18px;

  :deep(.el-input:first-child) {
    flex: 1;
    width: auto;
    min-width: 0;
  }

  :deep(.el-input:last-child) {
    flex-shrink: 0;
    width: 200px;
  }
}

.amap-address-picker__map {
  position: relative;
  width: 100%;
  min-height: 300px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: var(--el-border-radius-base);
  background: var(--el-fill-color-light);
  overflow: hidden;
}

.amap-address-picker__map-canvas {
  width: 100%;
  height: 300px;
}

.amap-address-picker__map-status {
  position: absolute;
  inset: 0;
  z-index: 2;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 16px;
  background: var(--el-fill-color-light);
  color: var(--el-text-color-secondary);
  font-size: var(--el-font-size-base);
  text-align: center;
  pointer-events: none;
}
</style>
