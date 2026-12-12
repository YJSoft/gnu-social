`bin/configure`는 노드의 설정을 물어 `.env.local`과 `social.local.yaml`에 쓰고, Docker 서비스를 쓴다면 `docker-compose.yaml`과
`docker` 폴더에도 씁니다. 다시 실행해도 됩니다. 비밀번호는 유지되고, `social.local.yaml`이 이미 있으면 그대로 둡니다. 묻는 내용은
다음과 같습니다.

 - Docker로 처리할 서비스: 전부(`docker`), 일부(`mixed`), 없음(`external`)
 - 데이터베이스의 이름. Docker로 처리하지 않는다면 `postgresql://user:password@host:5432/name?serverVersion=17` 형식의 주소
 - 도메인과, 원한다면 하위 도메인. 다른 서버가 도메인으로 사용자를 알아보므로 **나중에 바꿀 수 없습니다**
 - Let's Encrypt에서 인증서를 받을지, 받는다면 등록할 이메일 주소. 받지 않으면 자체 서명 인증서를 만듭니다
 - 쓸 포트
 - 노드의 이름, 그리고 누가 볼 수 있고 가입할 수 있는지(사이트 프로필)
 - 메일 서버
 - 원한다면, 설치하면서 만들 관리자의 아이디와 비밀번호

키의 크기와 자체 서명 인증서의 유효 기간은 환경 변수 `RSA_KEY_SIZE`와 `SELF_SIGNED_CERTIFICATE_TTL`로 바꿀 수 있습니다.

`whiptail`이나 `dialog`가 필요합니다. 이것들이 없거나 Docker를 쓰지 않는다면 `.env.local`을 직접 써도 됩니다.

```sh
APP_ENV=prod
APP_SECRET=             # openssl rand -hex 32
CONFIG_DOMAIN=social.example.net
CONFIG_NODE_NAME="My node"
DATABASE_URL="postgresql://social:password@127.0.0.1:5432/social?serverVersion=17&charset=utf8"
MAILER_DSN=sendmail://default
```

나머지 설정은 `social.local.yaml`과 운영자 메뉴의 *사이트 설정*에 있습니다. [설정](../configuration.md)을 참고하세요.

`serverVersion`은 PostgreSQL의 버전입니다. 없으면 명령을 실행할 때마다 데이터베이스에 접속해 알아내야 합니다.

캐시는 파일에 저장됩니다. 더 빠른 Redis를 쓰려면 `social.local.yaml`에 주소를 적으세요. 다른 프로그램이 쓰지 않는 데이터베이스
번호를 쓰세요.

```yaml
parameters:
  locals:
    gnusocial:
      cache:
        adapters:
          default: redis://127.0.0.1/1 # 또는 redis:///run/redis/redis-server.sock?database=1
```

그런 다음 파일의 소유자로 의존성을 설치하고, 테이블과 첫 번째 운영자를 만듭니다. 운영자의 비밀번호를 묻습니다.

```sh
composer install --no-dev
php bin/console app:install --operator=administrator --email=admin@example.net
```

`.env.local`이나 `social.local.yaml`을 바꾼 뒤에는 `php bin/console cache:clear`를 실행하고 큐를 다시 시작하세요. 이전 내용이 잘못되어
이 명령마저 실패하면 `var/cache` 안의 파일을 지우세요. 명령으로 설정을 바꿀 수도 있습니다.

```sh
php bin/console app:config site name            # 보기
php bin/console app:config site name "My node"  # 바꾸기
```
