package com.qrstudio.config;

import java.util.concurrent.ThreadPoolExecutor;
import org.springframework.context.annotation.Bean;
import org.springframework.context.annotation.Configuration;
import org.springframework.core.task.TaskExecutor;
import org.springframework.scheduling.annotation.EnableAsync;
import org.springframework.scheduling.concurrent.ThreadPoolTaskExecutor;

/** 开启异步任务；二维码回填使用独立单线程队列。 */
@Configuration
@EnableAsync
public class AsyncConfig {

    /**
     * 单线程串行签发，避免压垮企业库或 CUBE。
     * 队列满时由调用线程跑完本次任务，避免丢掉预热；关闭时等待队列消化。
     */
    @Bean("qrCodeBackfillExecutor")
    public TaskExecutor qrCodeBackfillExecutor() {
        ThreadPoolTaskExecutor executor = new ThreadPoolTaskExecutor();
        executor.setCorePoolSize(1);
        executor.setMaxPoolSize(1);
        executor.setQueueCapacity(200);
        executor.setThreadNamePrefix("qr-code-backfill-");
        executor.setRejectedExecutionHandler(new ThreadPoolExecutor.CallerRunsPolicy());
        executor.setWaitForTasksToCompleteOnShutdown(true);
        executor.setAwaitTerminationSeconds(60);
        return executor;
    }
}
