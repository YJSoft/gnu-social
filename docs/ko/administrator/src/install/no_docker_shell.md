# Docker 없이 셸로 설치

Debian과 Arch Linux에서는 [패키지](./packages.md)가 이 모든 일을 대신합니다.

예시는 Debian과 그 파생 배포판 기준이며, 노드는 `/var/www/social`에 있고 전용 사용자 `social`로 실행합니다.

## 준비물

 - PHP 8.2 이상과 PHP-FPM. 변경할 때마다 8.2, 8.4, 8.5에서 시험합니다
 - PostgreSQL 10 이상. MariaDB와 MySQL은 지원하지 않습니다
 - 이미지용 libvips 8.7 이상
 - 선택: Redis. [캐시](#configuration)를 파일에 두는 것보다 빠릅니다
 - [Composer](https://getcomposer.org) 2와 `git`
 - Apache나 nginx 같은 웹 서버
 - systemd처럼 [큐](#queues-and-daemons)를 계속 실행해 줄 것
 - 선택: 비밀번호 재설정과 알림에 쓸 메일 서버, 동영상과 음성에 쓸 `ffmpeg`

### PHP 모듈 {#php-modules}

| 모듈 | 쓰는 곳 |
| --- | --- |
| `ctype`, `curl`, `dom`, `fileinfo`, `iconv`, `intl`, `mbstring`, `openssl`, `simplexml`, `sodium`, `xml` | 필수 |
| `pdo_pgsql` | 데이터베이스 |
| `ffi` | 이미지. ImageEncoder 플러그인이 이것으로 libvips를 씁니다 |
| `pcntl` | [실시간 갱신](../streaming.md). 명령줄에서만 필요합니다 |
| `redis` | Redis를 쓸 때의 캐시 |
| `opcache` | 성능. 차이가 큽니다 |

Debian 12와 13:

```sh
apt install git unzip composer postgresql redis-server ffmpeg libvips42 \
    php-{fpm,cli,curl,intl,mbstring,pgsql,redis,xml}
```

Debian 13에서 libvips의 이름은 `libvips42t64`이며, 위 명령으로도 설치됩니다. `ffi`와 `sodium`은 PHP에 들어 있습니다.

이전 버전에 필요했던 PHP의 `vips` 모듈은 이제 쓰지 않으므로 지워도 됩니다. 대신 `ffi`를 켜야 합니다. 기본으로는 명령줄에서만 켜져
있으니, [아래의 풀](#getting-the-code)처럼 PHP-FPM에서 `ffi.enable`을 `true`로 두세요. 켜져 있지 않으면 이미지를 올릴 때
`Unable to open library 'libvips.so.42'` 오류가 납니다.

올리는 파일에는 PHP의 제한도 적용되므로, `upload_max_filesize`와 `post_max_size`를 허용하려는 파일의 크기보다 크게 정하세요.

{{#include dns.md}}

{{#include tls.md}}

{{#include no_tls.md}}

## 코드 받기 {#getting-the-code}

```sh
adduser --system --group --home /var/www/social social
sudo -u social git clone -b v3 https://github.com/YJSoft/gnu-social.git /var/www/social
cd /var/www/social
```

웹 서버가 읽어야 하는 폴더는 `public`뿐입니다. PHP와 큐는 `var`와 `file`에 쓰므로, 파일의 소유자로 실행하는 것이 편합니다. 전용
PHP-FPM 풀을 `/etc/php/8.4/fpm/pool.d/social.conf`에 만드세요(PHP 버전에 맞게 바꾸세요).

```ini
[social]
user = social
group = social
listen = /run/php/social.sock
listen.owner = www-data
listen.group = www-data
pm = dynamic
pm.max_children = 12
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 4
php_admin_value[memory_limit] = 512M
php_admin_value[upload_max_filesize] = 16M
php_admin_value[post_max_size] = 20M
php_admin_value[ffi.enable] = true
```

## 데이터베이스 만들기

```sh
sudo -u postgres createuser --pwprompt social
sudo -u postgres createdb --owner=social --encoding=UTF8 --template=template0 social
```

## 설정 {#configuration}

{{#include bin-configure.md}}

## 웹 서버 {#web-server}

존재하지 않는 파일에 대한 요청은 모두 `public/index.php`가 처리해야 합니다. `public` 폴더만 공개하고, 그 위의 폴더는 절대로 공개하지
마세요. 비밀번호와 비공개 파일이 있습니다.

Apache에서는 PHP-FPM과 `rewrite`, `proxy_fcgi`, `setenvif` 모듈을 켜고 다음과 같이 씁니다.

```apache
<VirtualHost *:443>
    ServerName social.example.net
    DocumentRoot /var/www/social/public

    SSLEngine on
    SSLCertificateFile    /etc/letsencrypt/live/social.example.net/fullchain.pem
    SSLCertificateKeyFile /etc/letsencrypt/live/social.example.net/privkey.pem

    <Directory /var/www/social/public>
        Require all granted
        AllowOverride None
        FallbackResource /index.php
    </Directory>

    SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1
    <FilesMatch "^index\.php$">
        SetHandler "proxy:unix:/run/php/social.sock|fcgi://localhost"
    </FilesMatch>
</VirtualHost>
```

nginx에서는 다음과 같습니다.

```nginx
server {
    listen 443 ssl http2;
    server_name social.example.net;
    root /var/www/social/public;

    ssl_certificate     /etc/letsencrypt/live/social.example.net/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/social.example.net/privkey.pem;

    client_max_body_size 15M;

    location / {
        try_files $uri /index.php$is_args$args;
    }

    location = /index.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/social.sock;
    }

    location ~ \.php$ {
        return 404;
    }
}
```

새로고침 없이 새로운 것을 보여 주려면 `/api/v1/streaming`도 해당 서비스로 전달하세요.
[실시간 갱신](../streaming.md#web-server)을 참고하세요.

웹 서버 앞에 프록시가 있다면, 프록시가 `Host` 헤더를 유지하는지, 그리고 웹 서버가 방문자의 실제 주소와 HTTPS를 쓴다는 사실을 아는지
확인하세요.

{{#include ../queue.md}}
