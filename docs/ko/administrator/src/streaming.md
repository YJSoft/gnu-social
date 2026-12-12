# 실시간 갱신

사이트와, 마스토돈 API를 쓰는 애플리케이션에서 새로고침하지 않고도 새로운 것을 볼 수 있습니다. 선택 사항입니다. 없어도 모두 똑같이
동작하지만 새로고침해야 합니다.

사이트에서는 새 글이 피드에 바로 추가되며, 읽고 있던 글은 움직이지 않습니다. 각자 *설정 › 타임라인*에서 새 글 수를 알리는 버튼이
대신 나오게 할 수 있습니다.

Docker나 패키지로 설치했다면 이미 실행 중입니다.

PHP로는 열려 있는 페이지마다 워커가 하나씩 필요하므로, 명령 하나가 모든 연결을 맡습니다.

```sh
bin/console streaming:serve
```

항상 실행 중이어야 하고, 끝나면 다시 시작해야 합니다. 무언가 실패하거나 메모리를 너무 많이 쓰면 끝납니다. 예를 들어 systemd에서는
`/etc/systemd/system/social-streaming.service`에 다음과 같이 적습니다.

```ini
[Unit]
Description=GNU social streaming
After=postgresql.service redis-server.service network.target

[Service]
User=social
Group=social
WorkingDirectory=/var/www/social
ExecStart=/usr/bin/php -d memory_limit=512M bin/console --env=prod streaming:serve
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
```

사이트, 큐와 같은 사용자로 실행해야 하고, 업그레이드한 뒤에는 다시 시작해야 합니다.

## 웹 서버 {#web-server}

`/api/v1/streaming`만 이 서비스로 전달하세요. `X-Forwarded-For`의 마지막 주소를 믿으므로, 다른 곳에서는 접속할 수 없어야 합니다.

Apache(2.4.47 이상)에서는 `proxy_http`를 켭니다. `prefork` MPM에서는 연결마다 프로세스를 하나씩 차지하므로 `event`를 쓰세요.

```apache
ProxyPass "/api/v1/streaming" "http://127.0.0.1:4040/api/v1/streaming" upgrade=websocket flushpackets=on timeout=90 disablereuse=on
```

nginx에서는 다음과 같습니다.

```nginx
location /api/v1/streaming {
    proxy_pass http://127.0.0.1:4040;
    proxy_http_version 1.1;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_set_header X-Forwarded-For $remote_addr;
    proxy_buffering off;
    proxy_read_timeout 90s;
}
```

동작하면 `https://your.site/api/v1/streaming/health`가 `OK`라고 답합니다.

## 설정 {#configuration}

`social.local.yaml`에 적습니다. 기본값은 다음과 같습니다.

```yaml
parameters:
  locals:
    streaming:
      enabled: true
      address: 127.0.0.1:4040
      socket: '%kernel.project_dir%/var/streaming.sock'
      max_connections: 400
      max_connections_per_address: 30
```
