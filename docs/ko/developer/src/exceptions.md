# 예외 처리

[예외는 제어 흐름을 다루는 장치입니다](https://en.wikipedia.org/wiki/Exception_handling). 오류를 처리하는 코드와 그렇지 않은 코드를
분리하려고 만들어졌습니다. 오류 처리는 대개 매우 반복적이고 주된 로직과는 별로 관련이 없기 때문입니다.

GNU social이 택한 [예외 안전성](https://en.wikipedia.org/wiki/Exception_safety) 수준은 *강함*(Strong)입니다. 커밋 또는 롤백의 의미를
따릅니다. 작업은 실패할 수 있지만, 실패한 작업은 부작용을 남기지 않고 원래 값을 그대로 둡니다.

GNU social에서 함수가 던지는 예외는 그 선언의 일부여야 합니다. 인터페이스가 정의하는
[계약](https://en.wikipedia.org/wiki/Design_by_contract)의 일부이기 때문입니다. 이 함수는 A를 하거나, B나 C 때문에 실패합니다.

> 주의: 오류나 예외는 함수가 알려진 목적을 이루지 못한다는 뜻입니다. 함수의 예외 동작을 중심으로 로직을 짜서는 안 됩니다.

PHP에서는 여러 값을 돌려주는 함수(배열과 목록)와 입출력 매개변수를 간결하게 쓸 수 있으니, 그런 목적으로 예외를 쓰지 마세요. 예외는
정상 흐름이 아니라 예외적인 경우를 위한 것입니다.

또한 [오류 코드](https://en.wikipedia.org/wiki/Error_code)를 쓰지 마세요. GNU social은 오류를 그렇게 다루지 않습니다. 예를 들어
`NoSuchFileException`을 던지는 대신 42, 1337, 31337 같은 값을 돌려주면 그 함수를 이해하기 어렵습니다.

## 왜 예외를 나누나요?

예외를 받은 쪽은 무엇을 할 수 있을까요? 예외 클래스를 나누면, 부르는 쪽이 같은 호출을 다시 시도할지, 다른 방법을 쓸지(예: 대체 소스),
그만둘지 정할 수 있습니다.

## 계층

GNU social에는 두 가지 예외 계층이 있습니다.

- 서버 예외: 이 클래스 아래의 계층은 대체로 깊지 않고 넓어야 합니다. 보통 자세히 기록해 두는 것이 좋습니다.
- 클라이언트 예외: 사용자에게 입력의 문제를 알릴 때 씁니다. 사용자가 이해하기 쉬운 메시지를 만들어야 합니다. 기록할 필요는 거의
  없습니다.

PHP의 Exception 클래스를 직접 확장하지 말고, 항상 이 두 뿌리 예외 클래스 중 하나의 파생 클래스를 확장하세요.

* [Exception (PHP의 것)](https://www.php.net/manual/en/language.exceptions.php)
    - ClientException (요청에 어떤 오류가 있음. 따로 정하지 않으면 HTTP 코드 400)
        * AuthenticationException
        * EmailException
            - EmailNotFoundException
            - EmailTakenException
        * InvalidFormException (제출한 양식이 올바르지 않음)
        * InvalidRequestException
        * NicknameException
            - NicknameInvalidException
                + NicknameEmptyException
                + NicknameTooLongException
            - NicknameNotAllowedException
            - NicknameNotFoundException
            - NicknameTakenException
        * NoSuchActorException

    - ServerException (HTTP 코드 500)
        * BugFoundException (절대로 일어나면 안 되는 일)
        * ConfigurationException
        * DuplicateFoundException (데이터베이스에서 예상하지 못한 중복 값을 찾음)
        * NotFoundException (404 페이지로 보임)
            - NoSuchFileException
                + NotStoredLocallyException
            - NoSuchNoteException
        * NotImplementedException

    - RedirectException (오류가 아님. 아래 참고)
        * NoLoggedInUser (로그인 페이지로 이동)

`App\Util\Exception`에 있으며, 모듈도 자신의 예외를 가질 수 있습니다. 잡지 않은 예외는 오류 페이지로 보이고, JSON을 요청했다면 JSON으로
보입니다. 클라이언트 예외의 메시지는 그대로 보이므로, 번역하고 비공개 내용은 넣지 마세요.

### 이동시키기

어디서나 `RedirectException`을 던져 사용자를 다른 페이지로 보낼 수 있습니다. 인자가 없으면 같은 페이지이며, 새로고침할 때 양식이 다시
제출되는 것을 막아 줍니다.

```php
throw new RedirectException('note_view', ['note_id' => $note->getId()]);
```


## 일반적인 권장 사항

* 예외는 대체로 넓게 두되, 지나치게 넓지는 않게 하세요. 부르는 쪽에 쓸모가 있을 때만 깊게 나눕니다. 예를 들어 클라이언트에서 서버로
  보내는 메시지가 실패할 이유가 다섯 가지라면, ServerMessageFault 예외를 정의하고 그 아래에 다섯 오류의 예외 클래스를 정의할 수
  있습니다. 그러면 부르는 쪽은 필요할 때 상위 클래스만 잡을 수 있습니다. 구체적이고 합리적인 경우로 제한하세요.
* 오류와 예외는 알맞은 수준에서 다루세요. 호출 스택의 아래쪽이라면 아주 좋습니다. 하지만 훨씬 높은 수준이 가장 알맞은 경우가 꽤
  많습니다.
* 예외로 로직을 관리하지 마세요. if-else로 명확히 할 수 있는 제어라면 예외를 쓰지 마세요. 가독성과 성능이 떨어집니다(예: null 확인,
  0으로 나누기 확인).
* 예외의 이름은 명확하고 의미가 있어야 하며, 원인을 말해야 합니다.
* 최상위 Exception 클래스 대신 구체적인 예외를 잡으세요. 성능과 가독성이 좋아지고 더 구체적으로 처리할 수 있습니다.
* 비용이 있으니 예외를 다시 던지지 않도록 하세요. 꼭 다시 던져야 한다면 새로 만들지 말고 같은 예외를 던지세요. 각 계층에서 그 예외에
  정보를 더할 수는 있습니다.
* 열어 둔 파일 같은 자원은 항상 정리하고, ["finally" 블록](https://www.php.net/manual/en/language.exceptions.php#language.exceptions.finally)에서
  하세요.
* 기록이나 처리 없이 예외를 삼키지 마세요. 당장은 넘어가지만 나중에 유지 보수가 엉망이 됩니다.
* 반복문 안에서 예외를 처리하는 것은 대부분 권하지 않습니다. 대신 반복문을 예외 블록으로 감싸세요.
* 단위가 매우 중요합니다. 기본 작업 하나에 try 블록 하나가 있어야 합니다. try-catch 하나에 수백 줄을 넣지 마세요.
* 정의한 예외에는 충분한 문서를 쓰세요.
* 실제로 쓰기 전에 모든 예외 클래스를 정의하려 하지 마세요. 대부분 다시 하게 됩니다. 코드를 쓰다가 오류 상황을 만나면 그때 가장 잘
  설명할 방법을 정하세요. 부르는 쪽이 하려는 일의 맥락에서 표현하는 것이 이상적입니다.
