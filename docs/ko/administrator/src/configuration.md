# 설정

노드의 설정은 세 곳에 있습니다.

| 위치 | 내용 |
| --- | --- |
| 운영자 메뉴의 *사이트 설정* | 가장 자주 바꾸는 설정. 셸이 필요 없습니다 |
| `social.local.yaml` | 모든 설정. 위 페이지도 여기에 씁니다 |
| `.env.local` | 다른 무엇보다 먼저 필요한 것: 데이터베이스, 메일 서버, 큐, 비밀 값 |

`social.yaml`과 각 모듈의 `config.yaml`에는 기본값이 있습니다. 업그레이드하면 덮어쓰이므로 고치지 마세요.

## `social.local.yaml`

기본값과 다른 것만 적으면 됩니다.

```yaml
parameters:
  locals:
    gnusocial:
      site:
        name: My node
        text_limit: 2000
      attachments:
        file_quota: 16777216
```

`nickname: blacklisted` 같은 목록은 기본값에 더해지지 않고 통째로 바뀝니다. 나머지 설정은 합쳐집니다.

직접 고친 뒤에는 파일의 소유자로 다음을 실행합니다.

```sh
php bin/console cache:clear
```

그리고 [큐](./queue.md)와, 쓰고 있다면 [실시간 갱신](./streaming.md) 서비스를 다시 시작하세요. 설정 페이지는 첫 번째 일을 알아서
하고, 이전 파일을 `social.local.yaml.orig`로 남깁니다.

## 설정 항목

설정 페이지에 있는 것은 ✓로 표시했습니다. 파일에서 크기의 단위는 바이트입니다.

### `site`

| 설정 | 기본값 | | 설명 |
| --- | --- | --- | --- |
| `name` | `GNU social` | ✓ | 노드의 이름 |
| `server` | `CONFIG_DOMAIN` | | 도메인. 다른 서버가 도메인으로 사용자를 알아보므로 **노드를 쓰기 시작한 뒤에는 바꿀 수 없습니다** |
| `ssl` | `always` | | `never`로 두면 이메일과 다른 서버로 보내는 내용의 주소가 `http://`로 시작합니다 |
| `language` | `en` | ✓ | 방문자와, 언어를 고르지 않은 사용자에게 쓸 언어 |
| `detect_language` | `true` | ✓ | 가능하면 방문자 브라우저의 언어를 씁니다 |
| `use_email` | `false` | ✓ | 이메일을 보냅니다. 주소 확인, 비밀번호 재설정, 이메일 알림에 필요합니다. [아래](#envlocal)를 참고하세요 |
| `email` | | ✓ | 이메일의 보낸 사람. 기본값은 `noreply@` 뒤에 도메인을 붙인 주소입니다 |
| `closed` | `false` | ✓ | 아무도 가입할 수 없습니다. `bin/console app:user --create`로는 만들 수 있습니다 |
| `register_type` | `public` | | 다른 값을 쓰면 가입이 닫힙니다 |
| `private` | `false` | ✓ | 로그인한 사용자만 노드를 볼 수 있습니다. [비공개 노드](./private.md)를 참고하세요 |
| `recovery_disclose` | `false` | ✓ | 비밀번호 재설정에 입력한 이메일의 계정이 없으면 그렇다고 알려 줍니다 |
| `text_limit` | `1000` | ✓ | 글의 최대 글자 수 |
| `x_static_delivery` | `false` | | `X-Sendfile`이나 `X-Accel-Redirect`로 웹 서버가 파일을 보내게 합니다. 웹 서버도 그렇게 설정해야 합니다 |

### `new_users`, `nickname`, `password`

| 설정 | 기본값 | | 설명 |
| --- | --- | --- | --- |
| `new_users: can_participate` | `true` | ✓ | 끄면 새 사용자는 `bin/console app:user --approve nickname`으로 승인할 때까지 읽기만 할 수 있습니다 |
| `new_users: remote_can_participate` | `true` | ✓ | 이 서버가 처음 보는 다른 서버의 사람에게 적용되는 같은 설정 |
| `nickname: blacklisted` | 여러 개 | ✓ | 쓸 수 없는 아이디 |
| `password: min_length` | `6` | ✓ | 최소 길이 |
| `password: max_length` | `60` | ✓ | 최대 길이. `bcrypt`는 72자 이후를 무시합니다 |
| `security: algorithm` | `bcrypt` | | PHP가 지원하면 `argon2i`나 `argon2id`도 쓸 수 있습니다. 비밀번호는 로그인할 때 변환됩니다 |
| `security: options` | `cost: 12` | | [`password_hash`](https://www.php.net/manual/en/function.password-hash.php)를 참고하세요 |

### `attachments`

| 설정 | 기본값 | | 설명 |
| --- | --- | --- | --- |
| `file_quota` | 2 MB | ✓ | 파일의 최대 크기. PHP의 `upload_max_filesize`와 `post_max_size`, 웹 서버의 제한도 받습니다 |
| `user_quota` | 200 MB | ✓ | 사용자마다 쓸 수 있는 전체 용량. 비우면 제한이 없습니다 |
| `monthly_quota` | 20 MB | ✓ | 위와 같지만 한 달 기준 |
| `supported` | 여러 개 | | 올릴 수 있는 형식과 확장자 |
| `ext_blacklist` | | ✓ | 형식이 위에 있어도 올릴 수 없는 확장자 |
| `process_links` | `true` | ✓ | 링크 미리보기와 원격 파일 저장에 필요합니다 |
| `sanitize` | `false` | ✓ | 올린 이미지를 다시 변환해 위치 같은 메타데이터를 없앱니다 |
| `memory_limit` | `1024M` | | 이미지를 처리하는 동안 PHP가 쓸 메모리 |
| `dir` | `file/media/attachments/` | | 저장하는 곳. `/`로 끝나야 합니다 |

### `thumbnail` {#thumbnail}

| 설정 | 기본값 | | 설명 |
| --- | --- | --- | --- |
| `small`, `medium`, `big` | `32`, `256`, `1200` | ✓ | 크기(픽셀) |
| `default_size` | `medium` | ✓ | 피드에서 쓰는 크기 |
| `maximum_pixels` | `256000` | ✓ | 픽셀 수가 이보다 적은 이미지는 줄이지 않습니다 |
| `minimum_width`, `minimum_height` | `16` | | 이보다 작은 이미지는 그대로 보여 줍니다 |
| `smart_crop` | `false` | ✓ | 가운데가 아니라 가장 눈에 띄는 부분을 중심으로 자릅니다 |
| `mimetype`, `extension` | `image/webp`, `webp` | | 형식 |
| `dir` | `file/media/thumbnails/` | | 저장하는 곳 |

### 원격 파일과 링크 미리보기

| 설정 | 기본값 | | 설명 |
| --- | --- | --- | --- |
| `plugin_store_remote_media: allowed_mimetypes` | `[image, video, audio]` | ✓ | 다른 서버에서 내려받을 형식. 전체 이름이나 앞부분만 적습니다 |
| `plugin_store_remote_media: max_file_size` | 4 MB | ✓ | 내려받을 파일의 최대 크기. `attachments: file_quota`도 적용됩니다 |
| `plugin_store_remote_media: store_original` | `false` | ✓ | 끄면 섬네일만 보관합니다 |
| `plugin_store_remote_media: smart_crop` | `false` | ✓ | `thumbnail`과 같습니다 |
| `plugin_embed: store_thumbnails` | `true` | ✓ | 미리보기의 이미지를 내려받습니다 |
| `plugin_embed: max_file_size` | 4 MB | ✓ | 그 이미지의 최대 크기 |
| 둘 다: `allowed_domains` | | ✓ | `(^\|\.)example\.org$`처럼 서버 이름에 대한 정규 표현식. 비우면 모두 허용합니다 |
| 둘 다: `blocked_domains` | | ✓ | 반대로 막을 서버. 이쪽이 우선합니다 |

### `feeds`와 `plugin_tree_notes`

| 설정 | 기본값 | | 설명 |
| --- | --- | --- | --- |
| `feeds: entries_per_page` | `32` | ✓ | 한 페이지의 글 수 |
| `feeds: cached_replies` | `8` | ✓ | 글마다 캐시에 둘 답글 수 |
| `plugin_tree_notes: feed_replies` | `3` | ✓ | 그중 피드에서 글 아래에 보여 줄 수 |

### `linkify`와 `nofollow`

| 설정 | 기본값 | | 설명 |
| --- | --- | --- | --- |
| `linkify: bare_domains` | `false` | ✓ | `example.org` 같은 주소를 링크로 만듭니다 |
| `linkify: ipv4`, `linkify: ipv6` | `false` | ✓ | IP 주소도 마찬가지로 링크로 만듭니다 |
| `linkify: schemes` | 여러 개 | | 무엇을 링크로 볼지, 스킴 이름 뒤에 오는 것에 따라 정합니다 |
| `nofollow: external` | `sometimes` | ✓ | `never`로 두면 검색 엔진에 다른 사이트로 가는 링크를 따라가지 말라고 하지 않습니다 |

### `cache` {#cache}

| 설정 | 기본값 | 설명 |
| --- | --- | --- |
| `adapters: default` | `filesystem` | `redis://host:port/database`, `redis:///path/to/socket?database=number`, `memcached://host:port`, `apcu`, `filesystem` 중 하나 |
| `early_recompute` | `false` | 만료될 값을 조금 먼저 계산해, 모두가 동시에 기다리지 않게 합니다 |

### 그 밖의 설정

| 설정 | 기본값 | | 설명 |
| --- | --- | --- | --- |
| `posting: use_short_language_display` | `true` | ✓ | 글쓰기 양식에 `English` 대신 `en`으로 표시합니다 |
| `discovery: cors` | `true` | ✓ | 다른 사이트의 스크립트가 WebFinger로 우리 사용자를 찾을 수 있게 합니다 |
| `webfinger: owner` | | | 노드에 관해 연락할 사람. `user@example.org` 형식. 기본값은 첫 번째 운영자입니다 |
| `fix: legacy_http` | `false` | | 노드가 전에 `http://`를 썼는지 여부. 그렇게 알고 있는 서버도 계속 알아보게 합니다 |
| `plugin_webhooks: method` | `post` | ✓ | `put`도 쓸 수 있습니다 |
| `plugin_pinboard: token_length` | `64` | ✓ | 새 토큰의 길이 |
| `oauth2: private_key`, `public_key` | `file/oauth` 안 | | 애플리케이션용 키. `bin/install_plugins.sh`가 만듭니다 |
| `oauth2: private_key_password`, `encryption_key` | | | 뒤의 값은 기본으로 `APP_SECRET`에서 파생됩니다 |
| `streaming` | | | [실시간 갱신](./streaming.md#configuration)을 참고하세요 |

`social.yaml`에는 `profile`, `invite`, `url_shortener`, `robots_txt`처럼 이전 버전에서 온 설정도 있습니다. 아직 쓰이지 않으므로
바꿔도 달라지는 것이 없습니다.

## `.env.local` {#envlocal}

| 변수 | 설명 |
| --- | --- |
| `APP_ENV` | 코드를 고치는 것이 아니라면 `prod` |
| `APP_SECRET` | 무작위이며 비밀이어야 합니다. 바꾸면 이메일로 보낸 링크와 애플리케이션의 세션이 무효가 됩니다 |
| `CONFIG_DOMAIN`, `CONFIG_NODE_NAME` | `social.local.yaml`이 없을 때 만드는 데만 씁니다 |
| `DATABASE_URL` | `postgresql://user:password@host:5432/name?serverVersion=17&charset=utf8` |
| `MAILER_DSN` | `smtp://user:password@host:587`이나 `sendmail://default` 같은 [메일 서버](https://symfony.com/doc/current/mailer.html#transport-setup) |
| `MESSENGER_TRANSPORT_DSN_HIGH`, `MESSENGER_TRANSPORT_DSN_LOW` | [큐](./queue.md#storage)를 저장하는 곳. 기본값은 데이터베이스입니다 |
| `TRUSTED_PROXIES` | 웹 서버 앞에 있어 `X-Forwarded-*` 헤더를 믿을 프록시의 주소. 쉼표로 구분합니다 |
| `TRUSTED_HOSTS` | 노드에 접속할 수 있는 이름의 정규 표현식 |

이것도 바꾼 뒤에는 `php bin/console cache:clear`를 실행하고 큐를 다시 시작해야 합니다.

## 사용자 {#users}

```sh
php bin/console app:user --create=someone@example.org nickname   # 만들기. 비밀번호를 묻습니다
php bin/console app:user --password nickname                     # 비밀번호 바꾸기
php bin/console app:user --approve nickname                      # 글을 쓸 수 있게 하기. 반대는 --silence
php bin/console app:user --operator nickname                     # 설정을 바꿀 수 있게 하기. 반대는 --no-operator
```

`--approve`와 `--silence`에는 다른 서버의 사람을 가리키는 번호도 쓸 수 있습니다.
