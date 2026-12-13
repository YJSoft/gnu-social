# GNU social

[English](README.md) · 한국어

[GNU social](https://www.gnu.org/software/social/)은 누구나 직접 운영할 수 있는 자유 소프트웨어 소셜 네트워크입니다. 서버(노드)마다
사용자와 규칙이 따로 있고, [ActivityPub](https://www.w3.org/TR/activitypub/)으로 다른 노드는 물론 마스토돈 같은 다른
소프트웨어와도 소통합니다. 중앙에서 통제하는 회사도, 추천 알고리즘도, 광고도 없습니다.

2008년 Laconica로 시작해 StatusNet을 거쳤고, 2013년부터 [GNU 프로젝트](https://www.gnu.org/)의 일부입니다. 글을 쓰고 답글을 달고
재게시하고 좋아요를 누르고 다른 사람을 구독할 수 있으며, 그룹·서클·태그·모음으로 정리할 수 있습니다. 기능 대부분이
[컴포넌트](components)와 [플러그인](plugins)으로 나뉘어 있어 핵심 코드를 건드리지 않고 바꿀 수 있습니다.

이 저장소는 Symfony로 새로 작성되다가 완성되지 않은 **버전 3**을 실제 서버에서 쓸 수 있도록 고친 포크입니다.
[social.yumeka.xyz](https://social.yumeka.xyz)가 이 코드로 운영됩니다.

## 이 포크에서 바꾼 점

### 최신 환경 지원

- PHP 8.2 이상, Symfony 7.4 LTS, Doctrine ORM 3, DBAL 4를 지원합니다. 관리가 중단된 의존성은 포크하거나 교체했습니다
- `prod` 환경에서 실행할 수 있고, 깨져 있던 테스트를 되살려 범위를 크게 늘렸습니다

### 연합

- 마스토돈 등과의 구독, 답글, 멘션, 삭제, 인용, 프로필 갱신을 고쳤습니다. 보안 모드(authorized fetch)를 쓰는 서버도 지원합니다
- 관리자가 설정에서 [릴레이](https://joinrelay.club/)를 추가할 수 있습니다
- 다른 서버의 [커스텀 이모지](docs/ko/administrator/src/emojis.md)를 보여 주고, 이 서버의 이모지도 등록해 쓸 수 있습니다
- 다른 서버의 사람과 글을 주소로 검색할 수 있습니다
- 전송에 실패하면 버리지 않고 몇 시간 동안 다시 시도합니다

### 앱 연동

- 마스토돈 앱을 쓸 수 있도록 마스토돈 호환 API를 추가했습니다. 타임라인, 글쓰기, 투표, 첨부 파일, 알림, 검색, 실시간 스트리밍을
  지원하며, 리스트와 다이렉트 메시지는 지원하지 않습니다
- OAuth 2 연결 전에 동의를 받고, 사용자가 직접 앱을 만들거나 연결된 앱을 확인하고 해제할 수 있습니다

### 화면

- 휴대폰과 컴퓨터에 모두 맞고 밝은 색과 어두운 색을 지원하는 새 기본 테마
- 새로고침 없이 새 글이 나타나고 메뉴에 알림 수가 표시됩니다. 새 글을 바로 표시할지 버튼으로 알릴지는 각자 설정할 수 있습니다
- 한국어 번역
- 분야별로 정리한 사이트 설정 화면
- 공개 주소에 일련번호 대신 UUID 사용

### 보안과 개인정보

- 권한이 있는 주체가 보낸 활동만 받아들입니다
- 다른 서버로 보내는 요청이 내부 네트워크에 닿지 못합니다
- 비공개 글은 받는 사람에게만 보내고 보여 줍니다
- 구현되어 있지 않던 비밀번호 찾기, 이메일 확인, 가입 승인, 비공개 사이트를 구현했습니다

투표, 커버, 서클, 모음, 웹훅, 이메일 알림처럼 있지만 동작하지 않던 기능도 다수 고쳤습니다. 전체 내역은
[변경 기록](https://github.com/YJSoft/gnu-social/commits/v3)에 있습니다.

## 의존성

| 항목 | 요구 사항 |
| --- | --- |
| PHP | 8.2 이상과 FPM, 모듈 `ctype`, `curl`, `dom`, `ffi`, `fileinfo`, `iconv`, `intl`, `mbstring`, `openssl`, `pdo_pgsql`, `simplexml`, `sodium`, `xml` |
| 이미지 | libvips 8.7 이상. FFI로 직접 쓰므로 PHP `vips` 모듈은 필요 없습니다 |
| 데이터베이스 | PostgreSQL 10 이상. MariaDB와 MySQL은 지원하지 않습니다 |
| 캐시 | 파일, 또는 더 빠른 Redis(PHP `redis` 모듈 필요) |
| 웹 서버 | HTTPS를 설정한 Apache 2.4.47 이상, nginx 등 |
| 선택 | `opcache`(훨씬 빨라짐), `pcntl`(실시간 갱신), `ffmpeg`(동영상과 오디오), 메일 서버 |

PHP 라이브러리는 [Composer](https://getcomposer.org)가 설치합니다. 목록은 [`composer.json`](composer.json)과 각 플러그인의
`composer.json`에 있습니다. 다음은 직접 포크한 것을 사용합니다:
[activitypub](https://github.com/YJSoft/activitypub), [XRD](https://github.com/YJSoft/XRD),
[php-doc-check](https://github.com/YJSoft/php-doc-check).

## 설치

[Debian apt 저장소·Arch Linux 패키지](docs/ko/administrator/src/install/packages.md)나
[Docker 이미지](docs/ko/administrator/src/install/docker_image.md)로 설치하는 것이 가장 쉽습니다. 직접 설치하려면, 데이터베이스를 만들고 [`.env.local`과 `social.local.yaml`](docs/ko/administrator/src/install/bin-configure.md)을 작성했다면 요약은
다음과 같습니다.

```sh
git clone -b v3 https://github.com/YJSoft/gnu-social.git /var/www/social && cd /var/www/social
composer install --no-dev
php bin/console app:install --operator=administrator --email=admin@example.net
```

다른 서버가 도메인으로 사용자를 식별하므로 도메인은 나중에 바꿀 수 없습니다. 단계별 설명은 아래 문서에 있습니다(영어).
[yjsoft.github.io/gnu-social/ko](https://yjsoft.github.io/gnu-social/ko/)에서도 볼 수 있습니다.

| 문서 | 내용 |
| --- | --- |
| [Docker 없이 설치](docs/ko/administrator/src/install/no_docker_shell.md) | 패키지, PHP-FPM, 데이터베이스, 설정 |
| [패키지로 설치](docs/ko/administrator/src/install/packages.md) | Debian(apt 저장소)과 Arch Linux |
| [Docker 이미지로 설치](docs/ko/administrator/src/install/docker_image.md) | 파일 두 개와 `docker compose`만 사용 |
| [소스와 Docker로 설치](docs/ko/administrator/src/install/docker_shell.md) | `bin/configure` 사용. 코드를 고치거나 일부만 컨테이너로 쓸 때 |
| [웹 서버](docs/ko/administrator/src/install/no_docker_shell.md#web-server) | Apache와 nginx 설정 예시 |
| [큐](docs/ko/administrator/src/queue.md) | **필수**: 실행하지 않으면 연합도 알림도 동작하지 않습니다 |
| [실시간 갱신](docs/ko/administrator/src/streaming.md) | 선택: 새로고침 없이 새 글 표시 |
| [업그레이드](docs/ko/administrator/src/upgrading.md), [백업](docs/ko/administrator/src/backups.md) | |

### 웹 서버 구성

필요한 것은 세 가지이며, 전체 예시는 위 문서에 있습니다.

1. `public` 폴더만 공개합니다. 상위 폴더에는 비밀번호와 비공개 파일이 있습니다
2. 존재하지 않는 파일에 대한 요청은 `public/index.php`가 처리하게 합니다
3. 실시간 갱신을 쓴다면 `/api/v1/streaming`을 WebSocket을 지원하도록 `127.0.0.1:4040`으로 전달합니다

## 개발

구조와 이벤트, 플러그인 작성법은 [`docs/ko/developer`](docs/ko/developer/src/SUMMARY.md)에 있습니다. 테스트는 `bin/phpunit`으로
실행합니다. 문제나 제안은 [이슈](https://github.com/YJSoft/gnu-social/issues)에 남겨 주세요.

## 라이선스

[GNU Affero 일반 공중 사용 허가서](https://www.gnu.org/licenses/agpl-3.0.html) 버전 3 이상입니다. 코드를 고쳐 네트워크로 서비스한다면
이용자에게 그 소스 코드를 제공해야 합니다. GNU social을 만든 사람들은 [CREDITS.md](CREDITS.md)에 있습니다.
