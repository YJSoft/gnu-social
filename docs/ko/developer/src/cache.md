캐시
=====

데이터베이스 장에서 GNU social이 데이터를 데이터베이스에 저장하는 방법을 보았습니다. 서버의 사양에 따라서는 데이터베이스가 병목이 될
수 있습니다. 이를 줄이려면 메모리에 있는 데이터 저장소로 이전의 데이터베이스 요청을
[캐시](https://en.wikipedia.org/wiki/Cache_(computing))할 수 있습니다. GNU social을 더 빠르게 만드는 좋은 방법이며, 여러 저장소용
어댑터를 지원합니다.

무엇을 쓸지는 노드를 운영하는 사람이 정합니다. [설정](../administrator/configuration.html#cache)을 참고하세요. Redis의 기능이 가장
많지만 모든 것이 어느 저장소에서나 동작해야 하므로, 직접 접근하지 말고 항상 `App\Core\Cache`를 쓰세요.

저장
-----

`Cache::get`은 캐시에 있는 값을 돌려주고, 없으면 함수를 불러 그 결과를 저장합니다.

```php
$favourites = Cache::get(
    "note-favourites-{$note->getId()}",
    fn () => DB::findBy(NoteFavourite::class, ['note_id' => $note->getId()]),
);
```

키는 모두가 함께 쓰므로, 여러분의 모듈에만 있는 말로 시작하세요. 결과가 누가 보고 있는지 같은 것에 따라 달라진다면 그것도 키에
들어가야 합니다.

`Cache::set($key, $value, ttl: 3600)`은 값을 바로 저장합니다. `ttl`의 단위는 초이며, 없으면 만료되지 않습니다.

지우기
------

저장한 값은 원래 값이 바뀌면 지워야 합니다. 반드시 `DB::flush()` 뒤에 지우세요. 그러지 않으면 누군가 이전 값을 다시 저장할 수 있습니다.

```php
DB::flush();
Cache::delete("note-favourites-{$note->getId()}");
```

글과 사람도 지워질 수 있으니, 그에 관한 것을 저장한다면 `NoteDeleteRelated`를 처리하세요.

목록, 맵, 카운터
------------------------

Redis에서는 값 전체를 읽고 쓰지 않아도 됩니다. 다른 저장소에서도 동작하지만 더 느립니다.

| 함수 | 용도 |
| --- | --- |
| `getList`, `setList`, `deleteList` | 목록. `getList`는 일부만 돌려줄 수 있고, `max_count`로 보관할 수를 제한합니다 |
| `listPushLeft`, `listPushRight` | 목록이 있으면 양 끝에 추가합니다 |
| `getListPartialCache` | 피드처럼 앞부분만 저장하는 목록 |
| `getHashMap`, `setHashMap`, `getHashMapKey` | 키별 값 |
| `incr` | 카운터에 1을 더합니다. 시도 횟수를 제한할 때 등에 씁니다 |
