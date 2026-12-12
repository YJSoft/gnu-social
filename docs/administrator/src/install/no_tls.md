## Without TLS/SSL

This is not recommended unless you know what you're doing. One
exception is if you want your node to be used with the Tor network.

The `nginx` container always uses TLS, so pick `mixed` and uncheck `nginx` and `certbot`, or
`external` if not using docker, and configure your own web server. Then set `site: ssl` to
`never`, see [Configuration](../configuration.md).
