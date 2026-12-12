FROM alpine:3.24

RUN apk add --no-cache busybox-extras certbot openssl

COPY bootstrap.sh /usr/local/bin/bootstrap
CMD ["bootstrap"]
