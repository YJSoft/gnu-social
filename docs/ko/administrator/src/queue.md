## 큐와 데몬 {#queues-and-daemons}

ActivityPub으로 다른 서버에 글을 전달하거나 알림을 보내는 것처럼 오래 걸리는 일은 큐에 넣고 워커가 뒤에서 처리합니다. 그래서
사용자가 기다릴 필요가 없습니다.

**워커가 돌고 있지 않으면 연합도 알림도 동작하지 않습니다.**

워커는 다음 명령입니다. `high`와 `low`가 두 큐이며, 앞의 것이 우선합니다.

```sh
php bin/console messenger:consume high low --limit=200 --memory-limit=256M --time-limit=3600
```

제한 중 하나에 이르거나 데이터베이스 연결이 끊기면 끝나므로, 무언가가 다시 시작해 줘야 합니다. Docker 구성에는 그 일을 하는
`worker` 서비스가, 패키지에는 `gnu-social-worker`가 있습니다.

### systemd로 실행하기

`/etc/systemd/system/social-worker.service`를 만듭니다. 사용자는 GNU social 파일의 소유자로 적으세요.

```ini
[Unit]
Description=GNU social queue worker
After=network-online.target postgresql.service redis-server.service

[Service]
User=social
WorkingDirectory=/var/www/social
ExecStart=/usr/bin/php bin/console messenger:consume high low --limit=200 --memory-limit=256M --time-limit=3600
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
```

그리고 `systemctl enable --now social-worker`로 켭니다.

업그레이드하거나 설정을 바꿔도 워커는 이전 코드를 계속 실행하므로, 그 뒤에는 다시 시작하세요.

### 저장 위치 {#storage}

메시지를 저장하는 곳은 `.env.local`의 `MESSENGER_TRANSPORT_DSN_HIGH`와 `MESSENGER_TRANSPORT_DSN_LOW`로 정합니다. 쓸 수 있는 값은
[Symfony 문서](https://symfony.com/doc/current/messenger.html#transport-configuration)를 참고하세요.

### 실패

계속 실패하는 메시지는 `failed` 큐로 옮겨집니다.

```sh
php bin/console messenger:failed:show    # 목록 보기
php bin/console messenger:failed:retry   # 다시 시도
php bin/console messenger:failed:remove  # 지우기
```
