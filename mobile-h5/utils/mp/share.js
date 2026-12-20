/**
 * 分享的跨端封装。小程序靠右上角菜单 / open-type="share"；H5 没有「转发给好友」，改成：
 *   - 浏览器支持系统分享面板（navigator.share，多数手机浏览器有，微信内置浏览器没有）→ 调起系统分享；
 *   - 否则复制链接，提示用户粘贴发送（微信内置浏览器还可以用右上角「…」分享当前页）。
 *
 *   copyText(text, tip?)                 复制文本并 toast
 *   shareLink({ title, url, text? })      上面的分享 / 复制逻辑；url 不传时用当前页地址
 *   currentPageUrl()                      当前页的完整 H5 地址（含 #/pages/...）；小程序返回 ''
 */

export function copyText(text, tip = '链接已复制，可粘贴发送给同事') {
	return new Promise((resolve) => {
		uni.setClipboardData({
			data: String(text || ''),
			success: () => {
				// uni 的 setClipboardData 在 H5 自带一个「内容已复制」的 toast，这里统一换成说明文字
				uni.showToast({ title: tip, icon: 'none' })
				resolve(true)
			},
			fail: () => {
				uni.showModal({ title: '请手动复制', content: String(text || ''), showCancel: false })
				resolve(false)
			}
		})
	})
}

export function currentPageUrl() {
	// #ifdef H5
	if (typeof window !== 'undefined' && window.location) return window.location.href
	// #endif
	return ''
}

export async function shareLink({ title = '', url = '', text = '' } = {}) {
	const link = url || currentPageUrl()
	// #ifdef H5
	if (typeof navigator !== 'undefined' && typeof navigator.share === 'function' && !/MicroMessenger/i.test(navigator.userAgent || '')) {
		try {
			await navigator.share({ title: title || document.title, text: text || title || '', url: link })
			return true
		} catch (e) {
			if (e && e.name === 'AbortError') return false
			// 其它错误（不支持该类型等）退回复制
		}
	}
	// #endif
	return copyText(link)
}
