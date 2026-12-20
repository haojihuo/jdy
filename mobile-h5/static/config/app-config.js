/*
 * H5 运行时配置（只对 H5 生效；小程序不读这个文件，接口地址在构建时由 MP_API_ORIGIN 定）。
 * 部署在平台同域的 /m/ 下：接口、消息中心、二维码服务都走同源相对路径，地址类的键一律留空。
 * 部署后可以直接改服务器上 /opt/jdy2/mobile-h5/dist/static/config/app-config.js，刷新页面即生效（不用重新构建）；
 * 但重新构建会覆盖它，长期要改的值请改仓库里的这份。这里只放开关，不放任何口令 / 密钥。
 */
window.__APP_CONFIG__ = {
	// 留空 = 同源（/api/v1/...、/crontab/web、/qr）。只有前后端分开部署时才填 https://域名
	API_BASE_URL: '',
	CLOUD_API_URL: '',
	QRCODE_API_BASE_URL: '',
	CRONTAB_API_BASE_URL: '',
	// PC 管理端地址（消息里的相对链接补全、「去电脑端处理」）。留空 = 当前域名
	CLOUD_WEB_BASE_URL: '',

	// 微信里打开入口链接（带 ?cid=企业号）要不要自动登录，不在这里配：手机端会问后台 GET /api/v1/weixin/h5-entry（2 秒超时按「不自动」），
	// 由 PC 端「手机端入口」向导里的「自动登录」开关决定（旧的 WECHAT_OA_LOGIN 开关已取消，留着也不起作用）。

	// 短信验证码登录（接口 /api/v1/auth/sms/code|companies|login，见 product/mobile-handoff/SL.md）。
	// 服务器 users-service 打开 JDY2_SMS_LOGIN 且短信通道配好之后再改成 true；之前保持 false：登录页只显示「密码登录」。
	SMS_LOGIN: false,

	// 登录页「忘记密码？」（短信验证码重置密码，接口 /api/v1/auth/sms/code + /auth/sms/reset-password，见 SL.md）。
	// 服务器 users-service 打开 JDY2_SMS_RESET_PASSWORD 且短信通道配好之后再改成 true（与网关 AUTH_PUBLIC_SMS_FLOWS 无关，那个保持 off）。
	SMS_RESET_PASSWORD: false
}
