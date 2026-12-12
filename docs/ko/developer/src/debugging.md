디버깅과 테스트
=====================

테스트
-------

GNU social은 지나치게 크거나 이해하기 어렵지 않지만, 이벤트는 비동기적이며 모든 처리기는 코어와 다른 플러그인의 정상 동작을 방해하지
않도록 주의해야 한다는 점을 기억하세요.

회귀와 예상하지 못한 동작을 막는 데 도움이 되므로
[테스트 주도 개발](https://en.wikipedia.org/wiki/Test-driven_development)을 권합니다.

Docker로 GNU social의 테스트를 실행하려면 다음과 같이 합니다.

```sh
make test
```

Docker 없이 실행하려면, 테스트에만 쓸 PostgreSQL 데이터베이스의 `DATABASE_URL`을 담은 `.env.test.local`을 만드세요. 데이터베이스가 없으면
만들어지고, 테스트가 한 일은 끝날 때 되돌려집니다. 엔티티를 바꾼 뒤에는 다시 만들어지도록 데이터베이스를 지우세요. 그런 다음 실행합니다.

```sh
vendor/bin/phpunit
vendor/bin/phpunit components/Posting/tests   # Only some of them
vendor/bin/phpunit --filter testSomething
```

테스트는 `tests`와 각 모듈의 `tests` 폴더에 있습니다. 앞의 테스트가 한 일에 의존하는 것도 있으니, 하나만 실행해서 실패하면 전부 실행해
보세요.

직접 쓰려면 `App\Util\GNUsocialTestCase`를 확장합니다.

```php
class SomethingTest extends GNUsocialTestCase
{
    public function testPage()
    {
        $client = static::createClient();
        $client->loginUser(DB::findOneBy(LocalUser::class, ['nickname' => 'some_user']));
        $client->request('GET', '/feed/home');
        static::assertResponseIsSuccessful();
        static::assertSelectorTextContains('h1', 'Home');
    }
}
```

`createClient()`는 요청을 보낼 때만 필요합니다. 요청 없이 서비스를 쓰려면 `parent::bootKernel()`을 부르세요. 있는 사용자는
`tests/fixtures`에 있습니다.

테스트 프레임워크로 PHPUnit을 씁니다. 쓸 수 있는 단언의 목록은
[PHPUnit 설명서](https://docs.phpunit.de/en/11.5/assertions.html)에 있습니다.

지속적 통합
----------------------

어느 브랜치든 푸시한 커밋은 모두 [GitHub Actions](https://github.com/YJSoft/gnu-social/actions)가 검사합니다.

| 워크플로 | 하는 일 |
| --- | --- |
| `tests.yml` | 정적 분석: 문법, PHPStan, 코딩 스타일, 템플릿, 설정, 셸 스크립트, 의존성의 알려진 취약점. 그리고 PHP의 가장 오래된 버전과 최신 버전, PostgreSQL의 여러 버전, Redis가 있을 때와 없을 때의 테스트 |
| `docker.yml` | `bin/configure`처럼 Docker로 설치하고, 쓰고, 업그레이드합니다. 모두 들어 있는 이미지도 똑같이 시험한 다음 `v3`에서만 [GitHub Packages](https://github.com/YJSoft/gnu-social/pkgs/container/gnu-social)에 올립니다. 개발용 컨테이너에서 테스트도 실행합니다 |
| `packages.yml` | Debian 12, Debian 13, Arch Linux 패키지를 만들어 설치하고, 쓰고, 업그레이드하고, 지웁니다. 임시 키로 `apt` 저장소를 만들어 거기서 설치도 해 봅니다 |
| `pages.yml` | `packages.yml`이 끝나면 `v3`에서만 이 문서와 `apt` 저장소를 공개합니다 |

저장소는 `github-pages` 환경의 비밀 값 `APT_SIGNING_KEY`에 있는 키로 서명합니다. 키를 바꾸면 저장소를 쓰는 모두가 새 키를 내려받아야
합니다.

설치는 `tests/smoke.py`로 확인합니다. 로그인하고, 사진을 넣은 글을 올리고, 다른 서버가 요청하는 것을 요청해 봅니다. 여러분의 서버에서
해 보려면 테스트에만 쓰는 서버를 쓰세요.

```sh
tests/smoke.py https://localhost --user admin --password something
```

디버깅
---------

`.env.local`에 `APP_ENV=dev`를 두면 오류가 발생한 위치와 함께 보이고, 코드와 템플릿의 변경이 바로 적용되며, 페이지마다 질의, 이벤트,
로그를 보여 주는 막대가 나옵니다. 다른 사람이 접속할 수 있는 노드에서는 절대로 쓰지 마세요.

Symfony를 쓰므로 [Symfony의 VarDumper 컴포넌트](https://symfony.com/doc/current/components/var_dumper.html)도 디버깅에 유용합니다.
PHP의 `var_dump`와 `print_r`보다 보기 편합니다. `dd($variable)`은 변수를 보여 주고 멈춥니다.

어느 환경에서든 [로그](./log.md)를 확인하세요.
