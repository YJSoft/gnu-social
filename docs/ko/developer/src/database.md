데이터베이스
========

GNU social은 많은 데이터를 저장하고 빠르게 찾아야 합니다.

데이터베이스는 PostgreSQL입니다. 코드가 엔티티를 저장하기 전에 시퀀스에서 식별자를 얻는 방식에 기대고 있어, 다른 데이터베이스는
지원하지 않습니다.

저장소와는 [객체 관계 매퍼(ORM)](https://en.wikipedia.org/wiki/Object%E2%80%93relational_mapping) 방식으로 소통합니다. ORM이라는 말에서
알 수 있듯, 데이터베이스의 행과 PHP 객체 모델 사이의 변환이 간단해집니다.


트랜잭션
------------
`EntityManager`와 그 아래의 `UnitOfWork`는
[트랜잭션 지연 쓰기(transactional write-behind)](https://www.doctrine-project.org/projects/doctrine-orm/en/current/reference/architecture.html#transactional-write-behind)라는
전략을 씁니다. SQL 문의 실행을 트랜잭션 끝까지 미뤄 가장 효율적인 방법으로 실행하고, 쓰기 잠금을 빨리 풉니다. Doctrine은 메모리에
있는 객체를 잘 정의된 [작업 단위](https://www.doctrine-project.org/projects/doctrine-orm/en/current/reference/architecture.html#the-unit-of-work)로
데이터베이스와 동기화하는 도구라고 생각하세요. 객체를 평소처럼 다루고 바꾸면 됩니다. 대부분의 경우
[트랜잭션의 경계](https://www.doctrine-project.org/projects/doctrine-orm/en/current/reference/transactions-and-concurrency.html#transaction-demarcation)는
Doctrine ORM이 알아서 처리합니다. 모든 쓰기 작업(INSERT/UPDATE/DELETE)은 `EntityManager#flush()`를 부를 때까지 대기하고, 그때 모든
변경이 트랜잭션 하나로 묶입니다.

엔티티 선언하기
-------------------

각 테이블은 코어나 모듈의 `Entity` 폴더에 있는, `App\Core\Entity`를 확장한 클래스입니다. `schemaDef`가 테이블을 설명합니다.

```php
<?php

namespace Plugin\Favourite\Entity;

use App\Core\Entity;

class NoteFavourite extends Entity
{
    // {{{ Autocode
    // }}} Autocode

    public static function schemaDef(): array
    {
        return [
            'name'   => 'note_favourite',
            'fields' => [
                'note_id'  => ['type' => 'int', 'foreign key' => true, 'target' => 'App\Entity\Note.id', 'multiplicity' => 'one to one', 'not null' => true, 'description' => 'note that is the favorite of'],
                'actor_id' => ['type' => 'int', 'foreign key' => true, 'target' => 'App\Entity\Actor.id', 'multiplicity' => 'one to one', 'not null' => true, 'description' => 'actor who favourited this note'],
                'created'  => ['type' => 'datetime', 'not null' => true, 'description' => 'date this record was created'],
                'modified' => ['type' => 'timestamp', 'not null' => true, 'description' => 'date this record was modified'],
            ],
            'primary key' => ['note_id', 'actor_id'],
            'indexes'     => [
                'fave_note_id_idx' => ['note_id'],
            ],
        ];
    }
}
```

`bin/update_autocode`는 두 `Autocode` 줄 사이에 속성과 getter, setter를 씁니다. 필드를 바꾼 뒤에는 다시 실행하고, 그 안의 내용은 직접
고치지 마세요.

그런 다음 `migrations`에 마이그레이션을 만드세요. 그래야 이전 데이터베이스를 쓰는 사람도 업그레이드할 때 변경 사항을 받습니다.

```sh
bin/console doctrine:migrations:diff
bin/console doctrine:migrations:migrate
```

관련 없는 차이가 섞일 수 있으니 커밋하기 전에 확인하세요.

엔티티 가져오기
--------------------

`App\Core\DB`에는 엔티티 매니저의 함수와 그 밖의 함수가 있습니다. 테이블은 클래스로도, 이름으로도 지정할 수 있습니다.

```php
use App\Core\DB;
use App\Util\Exception\DuplicateFoundException;
use App\Util\Exception\NotFoundException;

// By primary key, or null
$favourite = NoteFavourite::getByPK(['note_id' => $note->getId(), 'actor_id' => $actor->getId()]);

// Exactly one
try {
    $user = DB::findOneBy(LocalUser::class, ['nickname' => $nickname]);
} catch (NotFoundException) {
    // Not found. With `return_null: true`, it'd be null instead
} catch (DuplicateFoundException) {
    // Integrity compromised
}

// Any number of them
$favourites = DB::findBy(NoteFavourite::class, ['actor_id' => $actor->getId()], order_by: ['created' => 'DESC'], limit: 10);
$count      = DB::count(NoteFavourite::class, ['note_id' => $note->getId()]);
```

엔티티 만들기
------------------

```php
DB::persist(NoteFavourite::create(['note_id' => $note->getId(), 'actor_id' => $actor->getId()]));
DB::flush();
```

`created`와 `modified`는 알아서 채워집니다. `DB::flush()`를 부르기 전에는 아무것도 쓰이지 않습니다. 컨트롤러는 이것을 직접 불러야
하고, 이벤트 처리기는 이벤트 문서에 다른 말이 없다면 이벤트를 내보낸 쪽에 맡겨야 합니다.

쓰는 중에 무언가 실패하면 그 요청에서는 엔티티 매니저를 더 쓸 수 없습니다. 여러 가지를 함께 써야 한다면
`DB::wrapInTransaction(fn () => …)`을 쓰세요.

엔티티 지우기
------------------

```php
DB::remove($favourite);
DB::flush();

DB::removeBy(NoteFavourite::class, ['note_id' => $note->getId()]);
```

데이터베이스에 질의하기
---------------------

이것으로 부족하다면
[Doctrine 질의 언어](https://www.doctrine-project.org/projects/doctrine-orm/en/current/reference/dql-doctrine-query-language.html)를
쓸 수 있습니다. 클래스 이름 대신 테이블 이름을 쓸 수 있도록 확장되어 있습니다.

```php
$notes = DB::dql('select n from note n join note_favourite f with n.id = f.note_id where f.actor_id = :actor_id', ['actor_id' => $actor->getId()], ['limit' => 10]);
```

`DB::createQueryBuilder()`로
[QueryBuilder](https://www.doctrine-project.org/projects/doctrine-orm/en/current/reference/query-builder.html#the-querybuilder)를 쓸 수도
있습니다. 마지막 수단은 SQL을 직접 쓰는 `DB::sql()`입니다.

**값은 언제나 매개변수로 전달하세요.** 질의문 안에 직접 넣으면 안 됩니다.

글 목록을 보여 주려면 `Component\Collection\Util\Controller\FeedController`를 쓰세요. 페이지를 나누는 일과, 보면 안 되는 사람에게
보여 주지 않는 일을 맡아 줍니다.
