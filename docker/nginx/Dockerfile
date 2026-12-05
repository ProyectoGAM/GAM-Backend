FROM nginxinc/nginx-unprivileged:1.31.7-alpine@sha256:b5047b9b76845eac124358373c6852377c52e4b05834a47647e955dd91cb8f1e
USER root
RUN apk upgrade --no-cache \
    && apk add --no-cache 'busybox>=1.37.0-r32' 'libcrypto3>=3.5.10-r0' 'libssl3>=3.5.10-r0' 'libxml2>=2.13.9-r5'
USER nginx
