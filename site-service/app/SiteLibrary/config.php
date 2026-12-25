<?php

/*
 * 平台素材库（契约 product/50）。由 SiteLibraryServiceProvider 合并为 config('site_library.*')；改 .env 后要按服务用户重建 config:cache。
 */
return [
    // 新建官网向导 / AI 起稿：首屏一张图都没有时，按行业自动配一套平台轮播。默认关。
    'autofill' => filter_var(env('SITE_LIBRARY_AUTOFILL', false), FILTER_VALIDATE_BOOL),

    // 图片目录名（在发布根 site.publish_root 下）与对外地址前缀（nginx 的 /site-library/ → 该目录）
    'dir' => '_library',
    'url_prefix' => '/site-library',

    // 图片规格（契约 §2）：宽、高、体积上限
    'images' => [
        'pc' => ['w' => 1920, 'h' => 800, 'max' => 350 * 1024],
        'm' => ['w' => 1080, 'h' => 1200, 'max' => 300 * 1024],
        'thumb' => ['w' => 480, 'h' => 200, 'max' => 30 * 1024],
    ],

    'industries' => ['通用', '制造', '建筑', '安全', '环保', '能源', '软件', '咨询', '物流', '医疗', '教育', '餐饮', '农业', '政务', '金融', '零售'],
];
