# 테마

테마는 하나이며, 방문자의 시스템 설정에 따라 밝은 모양과 어두운 모양이 바뀝니다. `public/assets/default_theme`의 스타일시트로
이루어지고, 거의 모든 것이 `root.css`의 변수에서 나옵니다.

각 사용자는 Oomox 플러그인의 *설정 › 색상*에서 자기에게 보이는 색을 바꿀 수 있습니다.

## 모두에게 적용하기

테마의 파일을 직접 고치면 업그레이드할 때 충돌합니다. 대신 그 뒤에 스타일시트를 추가하는 플러그인을 만드세요.
`plugins/MyTheme/MyTheme.php`:

```php
<?php

declare(strict_types = 1);

namespace Plugin\MyTheme;

use App\Core\Event;
use App\Core\Modules\Plugin;
use EventResult;

class MyTheme extends Plugin
{
    public function onEndShowStyles(array &$styles, string $route): EventResult
    {
        $styles[] = 'plugins/MyTheme/theme.css';
        return Event::next;
    }
}
```

`public/plugins/MyTheme/theme.css`:

```css
@media (prefers-color-scheme: light) {
    :root {
        --accent: #1d5fa8;
    }
}

@media (prefers-color-scheme: dark) {
    :root {
        --accent: #8cc2f5;
    }
}
```

그런 다음 `php bin/console cache:clear`를 실행하세요. 변수의 목록과 페이지의 배치는 [디자이너 안내서](../designer/)에 있습니다.

플러그인은 `OverrideTemplate` 이벤트를 처리해 템플릿을 바꾸거나 페이지에 무언가를 추가할 수도 있습니다.
[개발자 안내서](../developer/templates.html)를 참고하세요.

## 이미지

 - `public/assets/icons/logo.svg.twig`: 페이지 위쪽의 로고
 - `public/favicon.ico`: 브라우저에 보이는 아이콘
 - `public/assets/default-avatar.svg`: 아바타가 없는 사람의 아바타

이것들은 파일을 직접 고쳐야만 바꿀 수 있으니, 내 파일의 사본을 보관하세요.
