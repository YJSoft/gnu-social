GNU social 코딩 스타일
===========================

GNU social에 보낸 패치가 받아들여지고 모듈이 지원되는 릴리스에 포함되기를 바란다면
[PSR-12](https://www.php-fig.org/psr/psr-12/)와 다음 표준을 따라 주세요.

대부분은 `vendor/bin/php-cs-fixer fix`가 처리합니다. [도구](./tools.md)를 참고하세요.

프로그래밍 패러다임
-------------------------------------------------------------------------------

GNU social은 곳에 따라 [여러 프로그래밍 패러다임](https://en.wikipedia.org/wiki/Programming_paradigm#Multi-paradigm)으로 쓰여 있습니다.

GNU social 코드의 대부분은 이름이 `on`으로 시작하는 함수에 든
[_절차적 프로그래밍_](https://en.wikipedia.org/wiki/Procedural_programming)입니다. "on"으로 시작한다는 것은
[이벤트](https://en.wikipedia.org/wiki/Event-driven_programming) 디스패처를 쓴다는 뜻입니다(`onEventName`). 덕분에
[_선언적인_](https://en.wikipedia.org/wiki/Declarative_programming) 구조가 됩니다.

따라서 가장 흔한 함수의 구조는 다음 예와 같습니다.

```php
public function onRainStart(array &$args): EventResult
{
    Util::openUmbrella();
    return Event::next;
}
```

여기서 눈여겨볼 점은 다음과 같습니다.
* 이 함수는 "RainStart" 이벤트가 전달될 때 불리므로 선언적입니다. 자세한 내용은 [이벤트](./events.md) 장에 있습니다.
* `Util` 클래스의 정적 함수를 부릅니다. GNU social에서는 클래스를 흔히 이렇게 씁니다. 눈에 띄는 예외는 엔티티입니다. 자세한 내용은
  [데이터베이스](./database.md) 장에 있습니다.

전체적으로 명령형인 블록 한가운데에 [함수형 코드](https://en.wikipedia.org/wiki/Functional_programming) 조각이 있는 것도 흔합니다(예: 목록을
다룰 때). 이를 위해 [Functional PHP](https://github.com/lstrojny/functional-php/) 라이브러리를 자주 씁니다.

코어에서는 [리플렉션](https://en.wikipedia.org/wiki/Reflective_programming#PHP),
[가변 함수](https://www.php.net/manual/en/functions.variable-functions.php),
[매직 메서드](https://www.php.net/manual/en/language.oop5.magic.php)를 쓰기도 합니다. 이것은 코어 밖(컴포넌트, 플러그인 등)에서 택하고 권하는
원칙에 어긋납니다. 코어는 이런 수단을 조심스럽게 활용하는, GNU social의 저수준 부분입니다. 코어에 기여하는 것이 아니라면 쓰지 _않는_ 것이
좋습니다.

PHP로는 코드를 매우 다양하게 표현할 수 있습니다. GNU social에는 어떤 프로그래밍 스타일을 언제 쓸지, 흔한 작업을 어떻게 다룰지에 대한
관례가 있습니다. 문자열 분석이 그 예입니다. `substring` 호출을 여러 번 잇지 않고, [정규 표현식](https://en.wikipedia.org/wiki/Regular_expression)을
써서 `preg_match`를 부릅니다. 이런 일관성 덕분에 코드를 읽고 유지하기가 훨씬 쉽습니다.

문자열
-------------------------------------------------------------------------------
치환이 필요 없는 문자열에는 `"` 대신 `'`를 쓰세요. 성능 때문이기도 하고, 제각각인 코딩 스타일을 막아 줍니다. 치환할 때는 다음과 같이
변수를 중괄호로 감싸세요.

```php
$var = "my_var: {$my_var}";
```


주석과 문서
-------------------------------------------------------------------------------
주석은 아주 짧은 경우가 아니면 코드의 오른쪽이 아니라 바로 윗줄에 씁니다. 모든 함수와 메서드는 PhpDocumentor 형식으로 문서화해야 합니다.
https://docs.phpdoc.org/guides/

파일 머리글
-------------------------------------------------------------------------------
파일 머리글은 다음과 같이 일관된 형식을 따릅니다.

```php
 // This file is part of GNU social - https://www.gnu.org/software/social
 //
 // GNU social is free software: you can redistribute it and/or modify
 // it under the terms of the GNU Affero General Public License as published by
 // the Free Software Foundation, either version 3 of the License, or
 // (at your option) any later version.
 //
 // GNU social is distributed in the hope that it will be useful,
 // but WITHOUT ANY WARRANTY; without even the implied warranty of
 // MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 // GNU Affero General Public License for more details.
 //
 // You should have received a copy of the GNU Affero General Public License
 // along with GNU social.  If not, see <http://www.gnu.org/licenses/>.

 /**
  * Description of this file.
  *
  * @package   samples
  * @author    Diogo Cordeiro <diogo@fc.up.pt>
  * @copyright 2019 Free Software Foundation, Inc http://www.fsf.org
  * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
  */
```

이것을 써 주세요.

몇 가지 덧붙입니다.

*  파일의 설명이 자세할 필요는 없습니다. 파일에 무엇이 있고 무엇을 하는지 짧게 요약하면 됩니다. 1~5줄 정도로 쓰세요. 자세한 내용은 각
   함수를 문서화할 때 쓰면 됩니다!

*  저자가 여럿인 파일도 있을 텐데 의도한 것입니다. 많은 사람이 GNU social과 그 전신에 기여했습니다! 기존 파일을 고친다면 저자 줄을
   추가하고, 필요하면 저작권 연도를 갱신하세요. 기존 줄을 바꾸지는 마세요.

문단 간격
-------------------------------------------------------------------------------
가능하면 한 줄을 80자 안으로 유지하세요. 하지만 그 때문에 가독성을 희생하지는 마세요. 한 줄로 길게 쓰는 편이 자연스럽고 읽기 쉽다면
괜찮습니다.

대입문은 열거와 배열이 아니라면 꼭 필요하지 않은 한 여러 줄로 나누지 마세요.


'if' 문의 형식
-------------------------------------------------------------------------------
else if가 많아진다면 switch 문을 쓰세요. switch/case가 더 빠릅니다.

```php
 if ($var === 'example') {
     echo 'This is only an example';
 } else {
     echo 'This is not a test.  This is the real thing';
 }
```

if 문을 다음과 같이 쓰지 마세요.

```php
 if ($var === 'example'){ echo 'An example'; }
```

이것도 안 됩니다.

```php
 if ($var === 'example')
         echo "An {$var}";
```

연관 배열
-------------------------------------------------------------------------------
항상 `array()` 대신 `[]`를 쓰세요. 연관 배열은 다음과 같이 써야 합니다.

```php
 $array = [
     'var' => 'value',
     'var2' => 'value2'
 ];
```

'=>' 양쪽에는 공백을 두는 것이 좋습니다.


줄임 표기에 관해
-------------------------------------------------------------------------------
나쁜 줄임 표기도 있습니다.

- `<?php`는 긴 형식으로 쓰세요. `<?`를 쓰지 마세요.
- 출력할 때도 긴 형식의 `<?php` echo를 쓰세요. `<?=`를 쓰지 마세요.


이름 짓기
-------------------------------------------------------------------------------
먼저 PSR-12를 지키세요.

- 클래스는 PascalCase (예: `MyClass`)
- 함수와 메서드는 camelCase (예: `myFunction`)
- 변수는 snake_case (예: `my_variable`)

변수 이름 등에 대해 덧붙이면, 맥락을 보지 않아도 무슨 뜻인지 알 수 있어야 합니다. 무언가를 부르는 코드만으로는 뜻이 분명하지 않을 때가
있기 때문입니다.

예를 들어 다음과 같은 코드가 있다면,

```php
 $note->post($contents);
```

이름이 직관적이고 명확해서 무엇을 하는지 쉽게 알 수 있습니다.

반면 다음과 같은 코드는,

```php
 $foo->bar();
```

훨씬 불분명합니다.

또한 가능하면 모호한 말을 피하세요. 예를 들어 변수 이름으로 text를 쓰지 마세요. 위의 "contents"를 떠올려 보세요.


배열
-------------------------------------------------------------------------------
PSR-12에 배열 형식의 규칙이 따로 있지는 않지만, 요소가 둘 이상이면 함수와 클래스 메서드의 인자나 조건식처럼 요소마다 줄을 바꾸는 것이 그
정신에 맞습니다. 이때 나중에 요소를 추가하기 쉽도록 마지막 요소 뒤에도 쉼표를 붙이세요.

```php
 $foo = ['first' => 'unu'];
 $bar = [
     'first'  => 'once',
     'second' => 'twice',
     'third'  => 'thrice',
 ];
 ```


비교
-------------------------------------------------------------------------------
"if" 절에서는 글자로 된 연산자(and, or) 대신 항상 기호 연산자(&&, ||)를 쓰세요. 평가되는 순서와 속도가 다르기 때문입니다. 혼란과 이상한
결과를 막아 줍니다.

가능하면 `==`보다 `===`를 쓰세요. 버전 3은 PHP 8에서 시작했으니 가능한 한 엄격한 타입을 쓰세요. 엄격한 비교는 그 장점을 잘 살립니다.


영어 쓰기
-------------------------------------------------------------------------------
모든 변수, 클래스, 메서드, 함수, 주석은 영어로 써야 합니다. 서툰 영어라도, 코드를 이해하려고 번역기를 돌리는 것보다는 다루기 쉽습니다.


인코딩
-------------------------------------------------------------------------------
파일은 UTF-8 인코딩에 UNIX 줄바꿈을 써야 합니다.


닫는 태그 쓰지 않기
-------------------------------------------------------------------------------
파일 끝에 php 닫는 태그 "?>"를 쓰지 마세요. 닫는 태그 뒤의 공백이 브라우저로 전송되어 오류를 일으키므로 넣지 않습니다.


함수 중첩
-------------------------------------------------------------------------------
될 수 있으면 피하세요. 피할 수 없다면 왜 중첩하는지 아주 자세히 문서화하세요. 항상 피할 수는 없지만, PHP에서는 중첩 함수를 쓰면 알기 어려운
문제가 많이 생깁니다.

꼭 써야 한다면 오류 처리를 튼튼하게 하세요. 반드시 지켜야 하며, 중첩 함수가 있는데 오류 처리가 부실한 기여는 거절되고 추가해 달라는
요청을 받게 됩니다.


범위
-------------------------------------------------------------------------------
함수의 범위를 제대로 지키는 일은 많은 PHP 프로그래머가 하지 않지만 해야 하는 일입니다.

일반적으로 다음과 같습니다.
*  클래스에만 속하는 변수는 protected로 두고, 인터페이스를 통해 바꾸게 하세요. 그러면 입력을 검증하고 주입을 막을 수 있습니다. 특히 아무
   프로그램이나 쓸 수 있는 API에 드러난 경우에 중요합니다. 그 모두가 안전하고 믿을 만하지는 않기 때문입니다.

*  클래스에만 속하지 않는 변수는 부를 때마다 먼저 검증해야 합니다. 그래서 성능상 큰 이득이 없다면 클래스 사이에서 재사용하는 것은 대체로
   좋지 않습니다.

*  클래스는 재정의되기를 바라지 않는 함수를 보호해야 하지만, 생성자와 소멸자, 관련된 보조 함수를 보호하면 제대로 상속할 수 없으므로
   피해야 합니다.


타입 변환
-------------------------------------------------------------------------------
PHP는 타입이 느슨한 언어이므로, 알맞은 입력을 쓰고 있는지 확인하는 일은 개발자의 몫입니다. 가능하면 명시적으로 타입을 변환하세요. 그럴 수
없다면 입력을 전달하기 전에 모두 확인해야 합니다.

모든 입력은 명시적인 PHP 타입으로 변환해야 합니다.

타입을 제대로 변환하지 않는 것은 중대한 잘못입니다. 느슨한 타입 덕분에 게으른 코드로도 넘어갈 수 있지만, 게으른 코드는 버그가 있는
코드이고, 솔직히 GNU social에 버그가 있는 코드를 넣고 싶지 않습니다.


일관된 예외 처리
-------------------------------------------------------------------------------
좋은 코드에는 일관성이 핵심이지만, 오류를 다루는 방법에서는 특히 중요합니다. GNU social에는 여러 예외 클래스가 있습니다. 가능하고 알맞은
곳이라면 어디서나 쓰세요. 힘든 일을 대신해 줍니다.

또한 예외를 잡을 생각이 없더라도 try { } finally { }로 함수에서 정리해야 할 기록과 변수를 모두 정리하세요. (그런데 왜 잡지 않나요? 그건
말이 안 됩니다.)

예외 처리기를 부르지 않는다면, 적어도 `Log::level(message)`로 오류를 기록해야 합니다.

함수의 가능한 모든 제어 흐름에 알맞게 예외 처리와 정리가 있는지 확인하세요. 처리되지 않은 예외가 있는 엔드포인트를 남기지 마세요. 피할 수
있다면 무언가를 오류 상태로 남겨 두지 마세요.

NULL, VOID, 설정 여부
-------------------------------------------------------------------------------

PHP로 프로그래밍하다 보면 값이 없음을 나타내야 할 때가 많습니다. 아직 초기화하지 않은 변수나 값을 만들지 못한 함수가 그렇습니다. 뒤의 경우에
예외를 던지고 싶을 수도 있지만, 그런 실패가 늘 패닉이나 예외, 충돌에 해당하는 것은 아닙니다.

**`=== null`과 [`is_null()`](https://www.php.net/manual/en/function.is-null.php) 중 무엇을 쓸지**에 대해서는 온라인의 의견이 다양하고
갈립니다. 개발자끼리 투표한 결과 `is_null()`이 이겼습니다.

고려할 사실은 다음과 같습니다.
1. [null은 데이터 타입이면서 값입니다](https://www.php.net/manual/en/language.types.null.php).
2. PHP 문서에 나와 있듯, 상수 null은 변수를 null 타입으로 만듭니다.
3. 값이 null인 변수는 [isset()](https://www.php.net/manual/en/function.isset.php) 검사에서 false를 돌려줍니다. 그래도 변수에 NULL을 대입하는
   것은 [unset](https://www.php.net/manual/en/function.unset.php)하는 것과 _다릅니다_. 변수가 설정되어 있는지 실제로 검사하려면
   [맥락에 따라 다른 방법을 써야 합니다(https://stackoverflow.com/a/18646568)](https://web.archive.org/web/20161001180951/https://stackoverflow.com/questions/418066/best-way-to-test-for-a-variables-existence-in-php-isset-is-clearly-broken/18646568#answer-18646568).
4. [void 반환 타입](https://wiki.php.net/rfc/void_return_type)은 NULL을 돌려주지 않지만, 식으로 쓰면 null로 평가됩니다.

유니언 타입과 우리가 `null`로 나타내는 것을 생각하면, 우리가 쓰는 null은 항상
[옵션 타입](https://en.wikipedia.org/wiki/Option_type)과 비슷합니다. 예를 들면 다음과 같습니다.

```php
function sometimes_has_answer(): ?int
{
    return random_int(1, 100) < 50 ? 42 : null;
}

$answer = sometimes_has_answer();
if (!is_null($answer)) {
    echo "Hey, we've got an {$answer}!";
} else {
    echo 'Sorry, no value. Better luck next time!';
}
```

void가 아닌 함수는 정의상 값을 돌려줄 것으로 기대합니다. 예외적인 상황이 아닌데도 값을 돌려주지 못했다면, 보통의 엄격한 비교와는 다른
방식으로 검사해야 합니다. 변수가 null 타입인지 검사하는 것이므로 `is_null($var)`을 쓰세요. `is_int($var)`나 `is_countable($var)`을 쓰는 것과
같습니다.

[nullable 타입](https://www.php.net/manual/en/language.types.declarations.php#language.types.declarations.union.nullable)은 `T|null`보다
줄임 표기 `?T`를 _쓰는_ 것이 좋습니다. 변수에 값이 없을 가능성을 고려하고 있음을 드러내기 때문입니다. PHP 8.2 전에는 NULL이 단독 타입이 될 수
없었다는 사실도 이런 의도를 뒷받침합니다.
