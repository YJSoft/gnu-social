로그
=======

`App\Core\Log`는 Symfony의 로거인 [Monolog](https://symfony.com/doc/current/logging.html)을 감싼 정적 래퍼입니다.

명령은 로그를 화면에도 보여 줍니다. 얼마나 보여 줄지는 `bin/console messenger:consume high low -vv`처럼 `v`의 개수나 환경 변수
`SHELL_VERBOSITY`로 정합니다.

| 옵션 | `SHELL_VERBOSITY` | 최소 로그 수준 |
| --- | --- | --- |
| `-q` | `-1` | `ERROR` |
| | `0` | `WARNING` |
| `-v` | `1` | `NOTICE` |
| `-vv` | `2` | `INFO` |
| `-vvv` | `3` | `DEBUG` |

로그 수준
----------

GNU social은 [RFC 5424](http://tools.ietf.org/html/rfc5424)의 로그 수준을 지원합니다.

- **DEBUG** (100): 자세한 디버그 정보.

- **INFO** (200): 관심을 둘 만한 일. 예: 사용자의 로그인, SQL 로그.

- **NOTICE** (250): 정상이지만 중요한 일.

- **WARNING** (300): 오류는 아니지만 예외적인 일. 예: 더는 권하지 않는 API의 사용, API의 잘못된 사용, 꼭 틀린 것은 아니지만 바람직하지
  않은 일.

- **ERROR** (400): 당장 조치할 필요는 없지만 보통 기록하고 지켜봐야 하는 실행 오류.

- **CRITICAL** (500): 심각한 상태. 예: 애플리케이션의 구성 요소를 쓸 수 없음, 예상하지 못한 예외.

- **ALERT** (550): 즉시 조치해야 하는 상태. 예: 웹사이트 전체가 멈춤, 데이터베이스를 쓸 수 없음. 자다가도 깨야 하는 일입니다.

- **EMERGENCY** (600): 비상. 시스템을 쓸 수 없음.

쓰기
-----

`Log::level(string $message, array $context = []);`에서 `level`은 위의 수준을 소문자로 쓴 것입니다.

* 메시지는 문자열이거나 __toString()을 구현한 객체여야 합니다(MUST).

* 메시지에는 {foo} 형식의 자리 표시자를 쓸 수 있으며(MAY), foo는 컨텍스트의 "foo" 키에 있는 값으로 바뀝니다.

* 컨텍스트 배열에는 아무 데이터나 담을 수 있습니다. 구현하는 쪽이 가정할 수 있는 것은 하나뿐입니다. 스택 추적을 만들려고 Exception
  인스턴스를 준다면 "exception"이라는 키에 있어야 합니다(MUST).

로그가 저장되는 곳
---------------------

| 환경 | 파일 | 내용 |
| --- | --- | --- |
| `dev` | `var/log/dev.log` | 모든 것 |
| `test` | `var/log/test.log` | `ERROR` 이상이 있을 때만, 그 전에 있었던 일과 함께 |
| `prod` | `var/log/prod-YYYY-MM-DD.log` | 위와 같지만 `INFO`부터. 최근 14일 치를 보관합니다 |

없는 페이지는 오류로 보지 않습니다. `config/packages/monolog.yaml`에서 설정합니다.

다른 사람이 읽을 수도 있으니 비밀번호, 토큰, 비공개 글의 내용은 기록하지 마세요.

사용 예
-------------

```php
Log::info('hello, world.');
// Using the logging context, allowing to pass an array of data along the record:
Log::info('Adding a new user', ['username' => 'Seldaek']);
```
