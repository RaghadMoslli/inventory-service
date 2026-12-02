package com.shop.inventory.grpc;

import io.grpc.ServerInterceptor;
import net.devh.boot.grpc.server.interceptor.GrpcGlobalServerInterceptor;
import org.springframework.context.annotation.Bean;
import org.springframework.context.annotation.Configuration;

@Configuration
public class GrpcInterceptorConfig {

    @Bean
    @GrpcGlobalServerInterceptor
    public ServerInterceptor correlationIdInterceptor() {
        return new CorrelationIdInterceptor();
    }
}
