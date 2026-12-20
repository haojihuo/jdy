package com.qrstudio;

import org.springframework.boot.SpringApplication;
import org.springframework.boot.autoconfigure.SpringBootApplication;

@SpringBootApplication
public class QrStudioApplication {

    public static void main(String[] args) {
        SpringApplication.run(QrStudioApplication.class, args);
        System.out.println("""
                
                ╔════════════════════════════════╗
                ║                                ║
                ║     [OK] QR Studio Started !   ║
                ║                                ║
                ╚════════════════════════════════╝
                """);
    }
}
