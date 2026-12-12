도구
=====

Docker 없이
--------------

모든 일은 [Composer](https://getcomposer.org)와 `bin/console`, 그리고 `--no-dev` 없이 `composer install`을 실행하면 `vendor/bin`에 생기는
도구로 합니다.

| 명령 | 하는 일 |
| --- | --- |
| `bin/console list` | 쓸 수 있는 명령의 목록. [Symfony 콘솔 문서](https://symfony.com/doc/current/console.html)를 참고하세요 |
| `bin/console app:events` | 이벤트와 각 이벤트를 처리하는 것의 목록 |
| `bin/console app:user` | 사용자 만들기, 비밀번호 바꾸기 등 |
| `bin/console app:install` | 데이터베이스를 만들거나 업그레이드합니다. 다시 실행해도 됩니다 |
| `bin/console app:config` | 설정을 보거나 바꿉니다 |
| `bin/console debug:router` | 라우트의 목록 |
| `bin/console doctrine:migrations:diff` | 엔티티를 바꾼 뒤 마이그레이션을 만듭니다 |
| `bin/update_autocode` | 엔티티에 생성된 코드를 갱신합니다. `Entity`를 확장한 클래스의 `schemaDef`를 바꾼 뒤 실행해야 합니다 |
| `vendor/bin/phpunit` | [테스트](./debugging.md)를 실행합니다 |
| `vendor/bin/php-cs-fixer fix` | 코딩 스타일을 고칩니다 |
| `vendor/bin/phpstan analyse` | 코드를 실행하지 않고 오류를 찾습니다 |

Docker로
-----------

`Makefile`에는 위의 것들을 컨테이너에서 실행하는 단축 명령이 있습니다. 최신 목록은 파일을 확인하세요. 눈여겨볼 것은 다음과 같습니다.

 - `make up`, `make down`: 컨테이너를 시작하고 멈춥니다
 - `make php-shell`: PHP 컨테이너의 셸. 위의 명령을 실행할 수 있습니다
 - `make psql-shell`: PostgreSQL 셸. 데이터베이스의 내용을 직접 고쳐야 할 때 씁니다
 - `make database-force-schema-update`: 엔티티가 바뀌었을 때 빠진 필드를 추가하거나 지우거나 갱신합니다
 - `make update-autocode`: `bin/update_autocode`를 실행합니다
 - `make test`: 테스트를 실행합니다
 - `make cs-fixer`, `make doc-check`, `make phpstan`: 해당 도구를 실행합니다

마지막 네 가지는 별도의 컨테이너 묶음을 쓰며, 필요할 때 만들어집니다.

커밋 전 훅
----------------

`composer install`을 실행하면 `git`의 `pre-commit` 훅이 설치됩니다. Docker로 다음을 실행합니다.

 - PHP 코딩 스타일 교정
 - PHP 문서 검사
 - PHPStan

특정 커밋에서 끄려면 명령 앞에 `SKIP_CS_FIX`, `SKIP_DOC_CHECK`, `SKIP_PHPSTAN`, `SKIP_ALL` 중 하나를 붙여 해당 단계를 건너뛰세요. 예를
들면 다음과 같습니다.

```sh
SKIP_PHPSTAN=1 git commit
```

아껴 써야 하지만, 작업 중인 커밋이나 리베이스할 때, Docker를 쓰지 않을 때 유용합니다.

이 문서에 관해 {#this-documentation}
------------------

`docs`에서 `book.toml`이 있는 폴더는 각각 [mdBook](https://rust-lang.github.io/mdBook/)으로 만드는 책입니다. mdBook을 설치한 다음 아래
명령을 실행하면 모두 빌드하며, 없는 곳을 가리키는 링크가 있으면 실패합니다.

```sh
python3 docs/build.py /tmp/site/gnu-social
```

번역은 `docs/ko`처럼 언어 코드로 된 폴더에 있습니다. 책과 페이지의 파일 이름은 영어판과 같아야 합니다. 그래야 페이지 위쪽의 메뉴로 언어를
오갈 수 있습니다. 아직 번역되지 않은 페이지가 있으면 빌드할 때 알려 주고, 메뉴는 그 언어의 첫 페이지로 이어집니다. 제목을 번역하면 주소의
`#` 뒷부분도 달라지므로, 다른 페이지에서 가리키는 제목에는 `{#web-server}`처럼 영어판의 것을 붙이세요.

`v3` 브랜치에서 `docs`의 내용이 바뀌면 GitHub이 공개합니다.
