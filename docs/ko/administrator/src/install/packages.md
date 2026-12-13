# Debian·Arch Linux 패키지

GNU social에 필요한 것이 모두 들어 있습니다. 전용 PHP-FPM, systemd 서비스로 된 [큐](../queue.md)와 [실시간 갱신](../streaming.md),
설정용 명령입니다. 변경할 때마다 Debian 12, Debian 13, Arch Linux에서 설치하고 쓰고 업그레이드하며 시험합니다.

## 받기

### Debian 12와 13

시험을 통과한 변경마다 갱신되는 `apt` 저장소가 있습니다. root로 실행하세요.

```sh
apt install ca-certificates curl
curl -fsSL -o /etc/apt/keyrings/gnu-social.gpg https://yjsoft.github.io/gnu-social/apt/gnu-social.gpg
. /etc/os-release
cat > /etc/apt/sources.list.d/gnu-social.sources <<EOF
Types: deb
URIs: https://yjsoft.github.io/gnu-social/apt
Suites: ${VERSION_CODENAME}
Components: main
Signed-By: /etc/apt/keyrings/gnu-social.gpg
EOF
apt update
apt install gnu-social
```

저장소에는 최신 버전만 있습니다. 패키지를 직접 만들려면 다음과 같이 하세요.

```sh
apt install build-essential composer debhelper git unzip
git clone -b v3 https://github.com/YJSoft/gnu-social.git && cd gnu-social
dist/debian/build.sh
apt install ./gnu-social_*.deb
```

### Arch Linux

```sh
git clone -b v3 https://github.com/YJSoft/gnu-social.git && cd gnu-social/dist/arch
makepkg --syncdeps --install
pacman -S --needed postgresql nginx
```

{{#include dns.md}}

## 설정 {#configuration}

root로 실행하세요.

```sh
gnu-social-setup --domain social.example.net --name "My node" --operator administrator --email admin@example.net
```

관리자의 비밀번호를 묻고, 이 컴퓨터의 PostgreSQL에 데이터베이스를 만들고, 서비스를 시작합니다. 다른 데이터베이스나 메일 서버를 쓰는
옵션은 `gnu-social-setup --help`에 있습니다. 다른 서버가 도메인으로 사용자를 알아보므로 **도메인은 나중에 바꿀 수 없습니다**.

남은 것은 웹 서버입니다. [certbot](https://certbot.eff.org/) 등으로 인증서를 받고, `/etc/gnu-social/nginx.conf`에서 인증서의 경로를
확인한 다음, 그 파일을 nginx 설정에 포함하세요.

```sh
ln -s /etc/gnu-social/nginx.conf /etc/nginx/sites-enabled/gnu-social # Debian
```

Arch Linux에서는 `/etc/nginx/nginx.conf`의 `http { }` 안에 `include /etc/gnu-social/nginx.conf;`를 추가합니다. Apache용 예시는
`/usr/share/doc/gnu-social/README.md`에 있습니다.

## 파일의 위치

| 경로 | 내용 |
| --- | --- |
| `/etc/gnu-social/env` | 다른 문서에서 `.env.local`이라고 부르는 것 |
| `/etc/gnu-social/social.local.yaml` | [설정](../configuration.md). 대부분 사이트에서 바꿀 수 있습니다 |
| `/etc/gnu-social/php.d`, `/etc/gnu-social/php-fpm.conf` | GNU social만 쓰는 PHP 설정. 이미지에 필요한 `ffi`를 여기서 켭니다 |
| `/var/lib/gnu-social/file` | 사용자가 올린 파일과 애플리케이션용 키 |
| `/var/lib/gnu-social/var` | 캐시와 [로그](../configuration.md) |
| `gnu-social` | 다른 문서에서 `bin/console`이라고 부르는 명령 |
| `gnu-social.service`, `gnu-social-worker.service`, `gnu-social-streaming.service` | 사이트, 큐, 실시간 갱신 |

`env`나 `php.d`를 직접 고친 뒤에는 `gnu-social-setup --upgrade`를 실행하세요.

## 업그레이드 {#upgrading}

[백업](../backups.md)한 다음, Debian에서는 `apt update && apt upgrade`를 실행합니다. Arch Linux에서는 패키지를 다시 만들어
설치하세요. 데이터베이스 업그레이드와 서비스 재시작은 자동으로 됩니다. 그때 데이터베이스에 접속할 수 없었다면 나중에
`gnu-social-setup --upgrade`를 실행하세요.
