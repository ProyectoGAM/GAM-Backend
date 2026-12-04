FROM redis:8-alpine@sha256:5af80107c1eeecb484a2269b80a26d12bfa6521787da4663bd9f19f60a163483
RUN apk upgrade --no-cache \
    && apk add --no-cache 'busybox>=1.37.0-r31' 'libcrypto3>=3.5.10-r0' 'libssl3>=3.5.10-r0'
