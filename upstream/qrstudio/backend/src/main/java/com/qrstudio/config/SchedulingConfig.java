package com.qrstudio.config;

import org.springframework.context.annotation.Configuration;
import org.springframework.scheduling.annotation.EnableScheduling;

/** 开启 Spring 定时任务支持；具体任务由各自 {@code @ConditionalOnProperty} 控制是否注册。 */
@Configuration
@EnableScheduling
public class SchedulingConfig {
}
