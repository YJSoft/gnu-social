# 큐

ActivityPub으로 다른 서버에 글을 보내는 일, 이메일, XMPP 메시지처럼 오래 걸리거나 다른 곳에 달린 일은 큐에 넣어 다른 프로세스가
처리합니다. 그래서 사용자가 기다릴 필요가 없습니다.

## 큐 실행하기

```sh
php bin/console messenger:consume high low -vv
```

노드에서 [계속 실행하는 방법](../administrator/queue.html)도 참고하세요. 시작할 때 코드를 불러오므로, 무언가를 바꾼 뒤에는 멈췄다가 다시
시작해야 합니다. GNU social은 Symfony를 쓰므로 [큐에 관한 문서](https://symfony.com/doc/current/messenger.html)가 도움이 될 수
있습니다.

## 정의

* 메시지(Message): 처리할 데이터(변수)와 큐 이름(문자열)을 담습니다.
* 큐 처리기(QueueHandler): 큐에서 데이터를 받을 것으로 기대하는 이벤트 리스너입니다.
* 인큐어(Enqueuer): 큐에 데이터를 보내려는 임의의 코드입니다.
* 트랜스포터(Transporter): 인큐어에게서 메시지를 받습니다. 관련된 모든 큐 처리기에 메시지가 전달되게 하는 책임을 집니다.

## 큐 쓰기

큐는 이벤트와 비슷합니다.

플러그인에서 `App\Core\Queue::enqueue`를 불러 큐가 처리할 메시지를 보냅니다.

```php
Queue::enqueue(payload: [$actor, $note], queue: 'MyFirstQueue', priority: false);
```

그리고 워커에서 `onQueue` 뒤에 큐 이름을 붙인 메서드로 받습니다. 페이로드의 요소가 인자가 되고, 그 뒤에 `$retry_args`가 옵니다.

```php
public function onQueueMyFirstQueue(Actor $actor, Note $note, array &$retry_args): EventResult
{
    // Do something
    return Event::stop;
}
```

끝났으면 `Event::stop`을 돌려주세요. 아무도 처리하지 않았다는 뜻인 `Event::next`를 돌려주거나 예외가 나면 나중에 다시 시도합니다.
`$retry_args`는 시도 사이에 유지됩니다.

GNU social에는 다음 큐가 있습니다.

| 큐 | 페이로드 | 용도 |
| --- | --- | --- |
| `NotificationLocal` | `Actor $sender, Activity $activity, Actor $target, ?string $reason` | 이 서버의 액터에게, 고른 방법마다 알림 |
| `NotificationRemote` | `Actor $sender, Activity $activity, Actor[] $targets, ?string $reason` | ActivityPub처럼 쓰고 있는 프로토콜에 활동을 배포하라고 알림 |
| `ActivitypubPostman` | `Actor $sender, Activity $activity, string $inbox, Actor[] $to_actors` | 활동을 inbox로 전달 |
| `ActivitypubInbox` | `ActivitypubActor $ap_actor, Actor $actor, AbstractObject $type` | 받은 활동을 처리 |
| `ActivitypubAccept` | `Actor $sender, string $accept, string $inbox` | 구독을 수락 |
| `ActivitypubQuote` | `int $note_id, int $depth` | 글이 인용한 글을 가져옴 |
| `ActivitypubRefreshActor` | `int $actor_id` | 액터에 관해 아는 내용을 갱신 |
| `ActivitypubRelay` | `Actor $sender, Activity $activity, string $inbox` | 활동을 릴레이로 전달 |
| `Webhook` | `string $type, string $hook_target, Actor $actor, array $args` | 액터의 웹훅을 호출 |
