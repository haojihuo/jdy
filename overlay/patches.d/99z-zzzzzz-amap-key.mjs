/**
 * 分文件补丁 · 高德安全密钥不进网页（2026-12-24）
 *   vueweb/src/typings/vite-env.d.ts   去掉两个高德变量的声明
 *   vueweb/vite.config.ts              就算 .env 里又带回来，也不让这两个变量进产物（同 MQTT 口令的做法）
 *   vueweb/.env、.env.development      删掉这两行（上游的 .env 里带着）。只按名字删，不读出、不打印内容；没有这个文件就跳过
 * Key 和安全密钥改在平台管理里填，存服务端：网关 Jdy2AmapController。map-sdk.ts、amap-loader.ts、amap-address-picker.vue 由 overlay 整份覆盖。
 * 跑几遍结果一样。
 */
const NAMES = /^\s*(?:export\s+)?VITE_AMAP_(?:KEY|SECURITY_CODE)\s*=/;

export default function amapKeyPatches({ vueweb, path, fs, patch, patchReplaceAll, checkOnly }) {
  if (!vueweb) return;
  patchReplaceAll({
    file: path.join(vueweb, 'src/typings/vite-env.d.ts'),
    marker: 'jdy2-amap: 高德的 Key',
    search:
      '    /** 高德地图 Web 端 (JS API) Key */\n    readonly VITE_AMAP_KEY?: string;\n' +
      '    /** 高德地图安全密钥 securityJsCode（JS API 2.0 必填） */\n    readonly VITE_AMAP_SECURITY_CODE?: string;\n',
    replacement: '    // jdy2-amap: 高德的 Key 和安全密钥不放环境变量，在平台管理里填，见 utils/amap-loader.ts\n',
    expect: 1,
  });
  patch({
    file: path.join(vueweb, 'vite.config.ts'),
    marker: 'jdy2-amap: define',
    anchor: "      'import.meta.env.VITE_MQTT_PASSWORD': '\"\"',\n",
    insert:
      "      // jdy2-amap: define —— 高德的 Key 和安全密钥不许进产物\n" +
      "      'import.meta.env.VITE_AMAP_KEY': '\"\"',\n" +
      "      'import.meta.env.VITE_AMAP_SECURITY_CODE': '\"\"',\n",
  });
  for (const name of ['.env', '.env.development']) {
    const file = path.join(vueweb, name);
    if (!fs.existsSync(file)) continue;
    const lines = fs.readFileSync(file, 'utf8').split('\n');
    const kept = lines.filter((l) => !NAMES.test(l));
    if (kept.length === lines.length) {
      console.log(`  = 没有高德变量  ${file}`);
      continue;
    }
    if (!checkOnly) fs.writeFileSync(file, kept.join('\n'));
    console.log(`  + 删掉 ${lines.length - kept.length} 行高德变量  ${file}`);
  }
}
