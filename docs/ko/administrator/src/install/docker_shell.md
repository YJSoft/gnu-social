# 소스와 Docker로 설치

코드를 고치거나 서비스의 일부만 컨테이너로 쓸 때의 방법입니다. 그렇지 않다면 [모두 들어 있는 이미지](./docker_image.md)가 더
쉽습니다.

## Docker로 설치하기

이 방법에는 [Docker](https://docs.docker.com/engine/install/)와 [Docker Compose](https://docs.docker.com/compose/install/)가
필요합니다. `bin/configure`를 실행해, 필요한 서비스를 모두 컨테이너로 쓰려면 `docker`를, 컨테이너로 만들 서비스를 직접 고르려면
`mixed`를 고르세요. 이미 웹 서버가 있는 경우처럼 호스트의 서비스를 함께 쓸 때 편리합니다.

일부 서비스의 컨테이너를 쓰지 않는다면, 각 서비스의 설정 방법은 [Docker 없이 셸로 설치](./no_docker_shell.md)에 있습니다.

`configure` 스크립트가 Docker를 쓰려면 실행하는 사용자가 docker 그룹에 있어야 합니다.

## 준비물

GNU social 노드를 운영하려면 다음이 필요합니다.
 - 도메인
 - `compose` 플러그인이 있는 `docker`. 파일을 이해할 만큼 최신이라면 예전의 `docker-compose`도 됩니다

고정된 공인 IP가 없거나 NAT 뒤에 있다면, 도메인이 IP 주소를 따라가도록 동적 DNS 서비스를 쓰세요.

개발이나 실험용으로 내 컴퓨터에 설치한다면 설정할 때 `root domain`에 `localhost`를 쓸 수 있습니다. 하위 도메인도 정한다면
`/etc/hosts` 파일에 추가하는 것을 잊지 마세요.

{{#include dns.md}}

{{#include tls.md}}

{{#include no_tls.md}}

## 설정 {#configuration}

{{#include bin-configure.md}}

## 권한

할 일이 없습니다. 폴더는 계속 여러분의 것이고, 사용자와 그룹 82(`www-data`)를 쓰는 컨테이너는 `var`, `file`, `.env.local`,
`social.local.yaml`만 바꿀 권한을 얻습니다.

## 실행

프로젝트의 루트(`.git` 폴더가 있는 폴더)에서 모두 시작합니다.

```sh
docker compose up -d
```

처음에는 [Alpine Linux](https://alpinelinux.org)의 PHP로 이미지를 만들고(컴파일할 것은 없습니다), 의존성을 내려받고, 테이블을
만듭니다. 끝날 때까지 사이트는 오류로 응답합니다. 진행 상황은 `docker compose logs -f php`로 보고, 멈추려면
`docker compose down`을 실행하세요.

| 서비스 | 하는 일 |
| --- | --- |
| `nginx` | 웹 서버. 밖에서 접속할 수 있는 유일한 서비스입니다 |
| `certbot` | 인증서를 갱신합니다 |
| `php` | 요청에 응답합니다. 시작할 때 GNU social을 설치하거나 업그레이드합니다 |
| `worker` | [큐](../queue.md) |
| `streaming` | [새로고침 없이](../streaming.md) 새로운 것을 보여 줍니다 |
| `db` | PostgreSQL |
| `redis` | 캐시 |

`docker-compose.yaml`은 `bin/configure`가 덮어쓰므로, 바꿀 내용은 `docker-compose.override.yaml`에 쓰세요.

[명령](../configuration.md)은 `php` 서비스에서 그 서비스의 사용자로 실행합니다.

```sh
docker compose exec php social console app:user --password administrator
```

## 업그레이드 {#upgrading}

[백업](../backups.md)한 다음 실행합니다.

```sh
git pull
docker compose build --pull
docker compose up -d --force-recreate
```

`gsocial/php` 이미지를 쓰던 버전으로 설치했다면, 그 전에 `bin/configure`를 다시 실행하세요.
