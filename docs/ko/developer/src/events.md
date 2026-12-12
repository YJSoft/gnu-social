이벤트와 이벤트 처리기
======================

정의 (PSR-14에서 가져와 고침)
-----------

* 이벤트(Event): 이미터가 만든 메시지입니다. 보통 [상태](https://en.wikipedia.org/wiki/State_(computer_science))의 변화를 나타냅니다.
* 리스너(Listener): 이벤트를 전달받을 것으로 기대하는 [PHP 콜러블](https://www.php.net/manual/en/language.types.callable.php)입니다.
  같은 이벤트를 받는 리스너가 없을 수도, 여럿일 수도 있습니다. 리스너는 원한다면 다른 비동기 동작을 큐에 넣을 수 있습니다(MAY).
* 이미터(Emitter): 이벤트를 전달하려는 임의의 코드입니다. "부르는 쪽 코드"라고도 합니다.
* 디스패처(Dispatcher): 이미터에게서 이벤트를 받습니다. 관련된 모든 리스너에 이벤트가 전달되게 하는 책임을 집니다.

패턴
-------

[중재자 패턴](https://en.wikipedia.org/wiki/Mediator_pattern)을 써서
[관찰자 패턴](https://en.wikipedia.org/wiki/Observer_pattern)을 구현합니다.

핵심은 이미터가 자기 이벤트를 누가 듣는지 몰라야 한다는 것입니다. 디스패처는 모듈이 서로 직접 소통하지 않고 중재자를 거치게 합니다.
소통만 맡는 클래스에 소통을 넘기므로
[단일 책임 원칙](https://en.wikipedia.org/wiki/Single-responsibility_principle)을 지키는 데 도움이 됩니다.

어떻게 동작할까요? 이벤트 디스패처 시스템의 중심 객체인 *디스패처*가, 자신에게 전달된 *이벤트*를 *리스너*에게 알립니다. 다르게
말하면, 코드가 디스패처에 이벤트를 보내면 디스패처는 그 이벤트에 등록된 모든 리스너에게 알리고, 각 리스너는 그 이벤트로 하고 싶은
일을 합니다.

모든 모듈은 이벤트를 내보낼 수 있고, `on` 뒤에 이벤트 이름을 붙인 공개 메서드로 이벤트를 처리할 수 있습니다. 메서드는 `EventResult`를
돌려준다고 선언해야 합니다. 그러지 않으면 애플리케이션이 시작되지 않습니다.

| 값 | 의미 |
| --- | --- |
| `Event::next` | 다른 처리기로 계속 진행하고, 그다음 이미터의 기본 동작을 합니다 |
| `Event::stop` | 처리가 끝났습니다. 더는 아무에게도 묻지 않습니다 |

인자는 이미터에 있는 것과 같고 순서도 같습니다. 처리기가 바꿀 것으로 기대하는 인자는 참조로 전달됩니다.

`bin/console app:events`는 이벤트와 그 처리기의 목록을 보여 줍니다.

예 1: 코어 화면에 요소 추가하기
-------

> 코어 twig 템플릿의 이미터

```html
{% for block in handle_event('ViewAttachment', {'attachment': attachment, 'note': note, 'title': title}) %}
    {{ block | raw }}
{% endfor %}
```

> 리스너

```php
/**
 * Generates the view for attachments of type Image
 *
 * @param array $vars Input from the caller/emitter
 * @param array $res I/O parameter used to accumulate or return values from the listener to the emitter
 */
public function onViewAttachment(array $vars, array &$res): EventResult
{
    if ($vars['attachment']->getMimetypeMajor() !== 'image') {
        return Event::next;
    }
    $res[] = Formatting::twigRenderFile('imageEncoder/imageEncoderView.html.twig', ['attachment' => $vars['attachment'], 'note' => $vars['note'], 'title' => $vars['title']]);
    return Event::stop;
}
```

`handle_event`에서 마지막 인자는 항상 보여 줄 것의 목록이며, 처음에는 비어 있습니다.

글의 본문이나 사람의 이름을 보여 줄 때는 모듈이 커스텀 이모지 같은 것을 더할 수 있도록 `format_text`를 쓰세요. 이미 안전한 HTML과,
그 내용이 속한 글이나 액터를 담아 `FormatText`를 내보냅니다.

```html
{{ format_text(note.getRendered(), note) }}
{{ format_text(actor.getBestName() | e, actor) }}
```

예 2: 처리기가 있다고 코어에 알리기
-------

> Attachment 컴포넌트가 내보내는 이벤트

```php
Event::handle('FileResizerAvailable', [&$event_map, $mimetype]);
```

> 플러그인의 이벤트 리스너

```php
/**
 * @param array<string, callable[]> $event_map output, by type
 */
public function onFileResizerAvailable(array &$event_map, string $mimetype): EventResult
{
    if (GSFile::mimetypeMajor($mimetype) === 'image') {
        $event_map['image'][] = [$this, 'resizeImagePath'];
    }
    return Event::next;
}
```

예 3: 기본 동작
-----

이벤트로 동작을 맡기되, 다음과 같이 대신할 동작을 둘 수도 있습니다.

```php
if (Event::handle('EventName', $args) !== Event::stop) {
    // Do default action, as no-one claimed authority on handling this event
}
```

다른 문서
-----

 - [`plugins/ActivityPub/EVENTS.md`](https://github.com/YJSoft/gnu-social/blob/v3/plugins/ActivityPub/EVENTS.md)
 - [`components/FreeNetwork/EVENTS.md`](https://github.com/YJSoft/gnu-social/blob/v3/components/FreeNetwork/EVENTS.md)
 - [큐](./queue.md): 다른 프로세스가 처리하는 이벤트입니다
