/** 手机端产品首页（契约 product/79）：三个服务各注册一个 Provider。新类都在 overlay。 */
export default function mobileHome({ newcube, path, patch }) {
  if (!newcube) return;
  for (const [dir, tag] of [['backend', 'gateway'], ['services/company-service', 'company'], ['services/forms-service', 'forms']]) {
    patch({
      file: path.join(newcube, dir, 'bootstrap/providers.php'),
      marker: `jdy2-mobile-home: ${tag}`,
      anchor: 'App\\Providers\\AppServiceProvider::class,',
      insert: `\n    App\\Providers\\Jdy2MobileHomeServiceProvider::class, // jdy2-mobile-home: ${tag}`,
    });
  }
}
