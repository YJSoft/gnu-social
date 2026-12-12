초기화
------

모든 것이 준비된 뒤 컨트롤러가 불리기 전에, 요청이나 명령마다 무언가를 하려면 `onInitializePlugin`을 구현하세요. 컴포넌트에서는
`onInitializeComponent`입니다.

```php
public function onInitializePlugin(): EventResult
{
    // Do something
    return Event::next;
}
```

플러그인과 아무 관련 없는 요청에서도 불리므로 빨리 끝나야 합니다. 한 번만 하면 되는 일이라면 대신 `bin/install.sh`를 쓰세요.

정리
----

`onCleanupPlugin`(컴포넌트에서는 `onCleanupComponent`)은 컨트롤러가 끝나거나 실패했을 때 불립니다. 명령에서는 불리지 않고, 컨트롤러가
직접 `Response`를 돌려줄 때도 불리지 않으므로 중요한 일을 맡기지 마세요.
