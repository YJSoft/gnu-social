# Docker 이미지

[`ghcr.io/yjsoft/gnu-social`](https://github.com/YJSoft/gnu-social/pkgs/container/gnu-social)에는 GNU social에 필요한 것이 모두 들어
있으며, `amd64`와 `arm64`를 지원합니다. 코드를 내려받을 필요가 없습니다. 시험을 통과한 변경마다 갱신됩니다.

도메인, 80번과 443번 포트, 그리고 `compose` 플러그인이 있는 [Docker](https://docs.docker.com/engine/install/)가 필요합니다.

{{#include dns.md}}

## 설치

새 폴더에 [`compose.yaml`](https://github.com/YJSoft/gnu-social/blob/v3/docker/image/compose.yaml)을 내려받습니다.

```sh
mkdir gnu-social && cd gnu-social
curl -fsSLO https://raw.githubusercontent.com/YJSoft/gnu-social/v3/docker/image/compose.yaml
```

그 옆에 도메인을 적은 `.env`를 만듭니다. 다른 서버가 도메인으로 사용자를 알아보므로 **나중에 바꿀 수 없습니다**.

```sh
cat > .env <<EOF
DOMAIN=social.example.net
NAME="My node"
POSTGRES_PASSWORD=$(openssl rand -hex 32)
EOF
chmod 600 .env
```

| 변수 | 설명 |
| --- | --- |
| `DOMAIN` | 노드의 주소 |
| `NAME` | 노드의 이름. 처음에만 쓰이며, 그 뒤로는 사이트에서 바꿉니다 |
| `POSTGRES_PASSWORD` | 컨테이너끼리만 씁니다. URL에 들어가므로 영문자와 숫자로만 정하세요. 처음 실행한 뒤에는 바꾸지 마세요 |
| `MAILER_DSN` | `smtp://user:password@mail.example.net:587` 같은 메일 서버. 없으면 이메일을 보내지 않습니다 |
| `SOCIAL_VERSION` | 최신 이미지 대신 쓸 [버전](https://github.com/YJSoft/gnu-social/pkgs/container/gnu-social/versions). 예: `sha-0123abc` |

시작하면 데이터베이스를 만들고 Let's Encrypt에서 인증서를 받습니다. 그런 다음 관리자를 만드세요. 비밀번호를 묻습니다.

```sh
docker compose up -d --wait
docker compose exec php social console app:install --operator=administrator --email=admin@example.net
```

이것으로 끝입니다. `https://` 뒤에 도메인을 붙여 열어 보세요. 내 컴퓨터에서 시험하려면 도메인에 `localhost`를 쓰고, 브라우저가 모르는
인증서라고 하면 수락하세요.

무언가 실패하면 `docker compose ps`와 `docker compose logs`를 확인하세요.

## 서비스

| 서비스 | 하는 일 |
| --- | --- |
| `caddy` | 인증서를 받고 갱신하며, 요청을 `web`으로 보냅니다 |
| `web` | 웹 서버 |
| `php` | 요청에 응답합니다. 시작할 때 GNU social을 설치하거나 업그레이드합니다 |
| `worker` | [큐](../queue.md) |
| `streaming` | [새로고침 없이](../streaming.md) 새로운 것을 보여 줍니다 |
| `db` | PostgreSQL |
| `redis` | 캐시 |

보관해야 하는 것은 볼륨에 있습니다. `database`, 나머지가 든 `data`, 인증서가 든 `caddy`입니다. `data`에서 `social.local.yaml`은
[설정](../configuration.md), `env`는 다른 문서에서 `.env.local`이라고 부르는 것, `file`은 사용자가 올린 파일, `var`는 캐시와
로그입니다.

`social console`은 다른 문서에서 `bin/console`이라고 부르는 것입니다.

```sh
docker compose exec php social console app:user --password administrator
docker compose exec php social console app:config site name "Another name"
```

## 다른 웹 서버와 함께 쓰기

같은 컴퓨터의 nginx처럼 다른 프로그램이 이미 80번과 443번 포트를 쓴다면 `caddy`를 시작하지 마세요. 이미 실행 중이라면 먼저
`docker compose down`을 실행합니다. 그런 다음 `compose.override.yaml`을 만드세요.

```yaml
services:
    caddy:
        profiles: [disabled]
    web:
        ports:
            - "127.0.0.1:8080:80"
```

그리고 원래 주소와 프로토콜을 함께 담아 요청을 전달합니다. nginx에서는 다음과 같습니다.

```nginx
location / {
    proxy_pass http://127.0.0.1:8080;
    proxy_http_version 1.1;
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-For $remote_addr;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_read_timeout 90s;
    client_max_body_size 20M;
}
```

`web`은 요청이 어디서 왔는지 전달받은 내용을 그대로 믿으므로 `127.0.0.1`을 지우지 마세요.

## 백업

```sh
docker compose exec -T db pg_dump -U postgres --format=custom social > social.dump
docker compose exec -T php tar -C /data -cz --exclude=./var . > data.tar.gz
```

`.env`도 보관하세요. 각각이 필요한 이유는 [백업](../backups.md)에 있습니다.

## 업그레이드 {#upgrading}

백업한 다음 실행합니다.

```sh
docker compose pull
docker compose up -d --wait
```

`php`가 시작할 때 데이터베이스도 업그레이드됩니다.
[`compose.yaml`](https://github.com/YJSoft/gnu-social/commits/v3/docker/image/compose.yaml)이 바뀌었는지 가끔 확인하세요.

[소스로](./docker_shell.md) 설치했다면 이 이미지가 그 폴더를 바로 쓸 수는 없습니다. 바꿀 필요는 없으며, 그 방법도 계속 지원합니다.
