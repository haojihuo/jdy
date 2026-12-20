import App from './App'
import '@/styles/mobile-choice-picker.scss'

// #ifndef VUE3
import Vue from 'vue'
import './uni.promisify.adaptor'
Vue.config.productionTip = false
App.mpType = 'app'
const app = new Vue({
  ...App
})
app.$mount()
// #endif

// #ifdef VUE3
import { createSSRApp } from 'vue'
import AppImage from '@/components/app-image/app-image.vue'
import { openImagePreview, ensureH5PreviewMounted } from '@/utils/ui/imagePreview.js'
import { ensureAppLoadingMounted } from '@/utils/ui/app-loading.js'
import { preloadLoadingAssets } from '@/utils/ui/loading-assets.js'
// #ifdef H5
import { installH5Compat } from '@/utils/core/h5-env.js'
// #endif

export function createApp() {
  const app = createSSRApp(App)
  app.component('app-image', AppImage)
  app.config.globalProperties.$openImagePreview = openImagePreview
  // #ifdef H5
  if (typeof document !== 'undefined') {
    installH5Compat()
    preloadLoadingAssets()
    setTimeout(() => {
      ensureH5PreviewMounted()
      ensureAppLoadingMounted()
    }, 0)
  }
  // #endif
  return {
    app
  }
}
// #endif