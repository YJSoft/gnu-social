# 모듈 개발하기

여기까지 읽었다면 GNU social의 내부와 상호작용하는 방법을 알게 되었을 것입니다.

이제 직접 만든 기능을 넣을 차례입니다. 플러그인을 만들거나 컴포넌트를 바꾸면 됩니다.

## 위치

플러그인은 `plugins`에, 컴포넌트는 `components`에 각각 자기 이름의 폴더로 둡니다. 거기 있는 것은 모두 켜지므로, 플러그인을 끄려면
폴더를 지우세요. 직접 만든 것도 여기에 둘 수 있습니다. `git`에는 추적하지 않는 파일로 보일 뿐입니다.

추가하거나 지운 뒤에는 `bin/console cache:clear`를 실행하세요.

## 구조

```
plugins/Name
├── Name.php       : GNU social 시스템과 상호작용하는 주 클래스. 모든 플러그인에 필요합니다
├── config.yaml    : 모듈의 기본 설정
├── composer.json  : 모듈에 필요한 라이브러리. 코어의 것과 함께 설치됩니다
├── README.md      : 좋은 플러그인에는 문서가 있습니다 :)
├── bin
│   └── install.sh : 설치할 때 한 번 할 일. bin/install_plugins.sh가 부릅니다
├── Controller
├── Entity
├── Util
│   └── Exception  : 복잡한 플러그인에는 내부 예외가 필요할 수 있습니다. GNU social의 예외를 확장하세요
├── templates
│   └── name       : 플러그인이 화면에 무언가를 추가할 때
└── tests          : 플러그인이라고 해서 테스트를 소홀히 할 이유는 없습니다!
```

첫 번째 파일만 필수입니다. 다만 코어가 코드를 자동으로 불러오게 하려면 이 구조를 따라야 합니다. `Plugin\Name\Controller\Something`
클래스는 `plugins/Name/Controller/Something.php`에, `Component\Name\…`은 `components`에 있습니다.

브라우저는 다른 곳에 접근할 수 없으므로 스타일시트와 이미지는 `public/plugins/Name`에 두어야 합니다.

플러그인을 만들려면 `Name.php`의 클래스가 `App\Core\Modules\Plugin`을 확장해야 합니다.

컴포넌트를 만들려면 `App\Core\Modules\Component`를 확장해야 합니다.

일부 플러그인은 특정 기능을 제대로 제공하려면 컴포넌트처럼 정해진 API를 따라야 합니다. `src/Core/Modules`에 그것을 구현할 때 확장할
추상 클래스가 있습니다.

## 주 클래스

플러그인의 주 클래스는 `onEventName`으로 [이벤트](./events.md)를 처리하며, 현재 버전을 알려 주는 `version` 함수를 구현해야 합니다.

```php
<?php

declare(strict_types = 1);

namespace Plugin\Name;

use App\Core\Event;
use App\Core\Modules\Plugin;
use App\Core\Router;
use EventResult;

class Name extends Plugin
{
    public static function version(): string
    {
        return '0.1.0';
    }

    public function onAddRoute(Router $r): EventResult
    {
        $r->connect('name_hello', '/name/hello', [Controller\Hello::class, 'hello']);
        return Event::next;
    }
}
```

클래스의 인스턴스는 캐시에 저장되므로, 요청에 관한 내용을 속성에 두지 마세요.
