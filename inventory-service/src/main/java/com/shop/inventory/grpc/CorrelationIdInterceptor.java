package com.shop.inventory.grpc;

import io.grpc.*;
import io.grpc.ForwardingServerCallListener;
import net.devh.boot.grpc.server.interceptor.GrpcGlobalServerInterceptor;
import org.slf4j.MDC;

import java.util.UUID;
import java.util.function.Supplier;

public class CorrelationIdInterceptor implements ServerInterceptor {

    private static final Metadata.Key<String> CORRELATION_ID_KEY =
            Metadata.Key.of("x-correlation-id", Metadata.ASCII_STRING_MARSHALLER);

    private static final String MDC_KEY = "correlation_id";

    @Override
    public <ReqT, RespT> ServerCall.Listener<ReqT> interceptCall(
            ServerCall<ReqT, RespT> call,
            Metadata headers,
            ServerCallHandler<ReqT, RespT> next) {

        String correlationId = headers.get(CORRELATION_ID_KEY);

        if (correlationId == null || !isValidUuid(correlationId)) {
            correlationId = UUID.randomUUID().toString();
        }

        final String requestId = correlationId;

        ServerCall.Listener<ReqT> listener = withCorrelationId(
                requestId,
                () -> next.startCall(call, headers)
        );

        return new ForwardingServerCallListener.SimpleForwardingServerCallListener<>(listener) {

            @Override
            public void onMessage(ReqT message) {
                withCorrelationId(requestId, () -> super.onMessage(message));
            }

            @Override
            public void onHalfClose() {
                withCorrelationId(requestId, () -> super.onHalfClose());
            }

            @Override
            public void onCancel() {
                withCorrelationId(requestId, () -> super.onCancel());
            }

            @Override
            public void onComplete() {
                withCorrelationId(requestId, () -> super.onComplete());
            }

            @Override
            public void onReady() {
                withCorrelationId(requestId, () -> super.onReady());
            }
        };
    }

    private static boolean isValidUuid(String value) {
        try {
            UUID.fromString(value);
            return true;
        } catch (IllegalArgumentException ex) {
            return false;
        }
    }

    private static <T> T withCorrelationId(
            String correlationId,
            Supplier<T> action) {

        String previous = MDC.get(MDC_KEY);
        MDC.put(MDC_KEY, correlationId);

        try {
            return action.get();
        } finally {
            if (previous == null) {
                MDC.remove(MDC_KEY);
            } else {
                MDC.put(MDC_KEY, previous);
            }
        }
    }

    private static void withCorrelationId(
            String correlationId,
            Runnable action) {

        withCorrelationId(correlationId, () -> {
            action.run();
            return null;
        });
    }
}
