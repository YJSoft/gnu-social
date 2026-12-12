# 디자인할 때 생각할 점

사람은 흔하고 예측할 수 있으며 반복되는 개념을 타고난 듯 이해합니다. 뇌가 그런 현상을 활용하도록 만들어져 있기 때문입니다. 서로
이어진 개념과 동작이 예측할 수 있는 결과를 낳을 때 패턴이 생깁니다. 사용자 인터페이스를 디자인할 때는 늘 이 기본 원리를 따라야
합니다. 그러면 쓰는 법을 저절로 이해하게 됩니다.

그러니 이것만 기억하세요. HTML 요소를 새로 발명하려 하지 말고, 알맞게 쓰세요.

디자이너 문서는 코어 컴포넌트와 플러그인을 개발할 때, 특히 프런트엔드 쪽에 도움을 주려고 썼습니다.

 - **JavaScript 없이도 동작해야 합니다.** JavaScript는 더 편하게 만드는 데만 쓰고, 없으면 안 되는 곳에는 쓰지 않습니다
 - **키보드와 화면 낭독기로도 쓸 수 있어야 합니다.** 원하는 동작을 이미 하는 요소를 쓰고, 아이콘만 있는 요소에는 이름을 붙이고,
   포커스의 테두리를 없애지 마세요
 - **휴대전화에서도 쓸 수 있어야 합니다.** 모든 크기에서 같은 페이지를 씁니다
 - **모든 글은 번역됩니다.** 글의 길이에 기대지 마세요. [국제화](../developer/i18n.html)를 참고하세요

## 기본 배치

_다음은 모두 **기본 테마**에 관한 내용입니다. 다른 테마에서는 다를 수 있습니다._

모든 페이지의 구조는 `templates/base.html.twig`에 있습니다.

```
┌─ .app-shell ─────────────────────────────────────────────────────┐
│ .page-header         │ .page-content-wrapper │ .section-panel-   │
│  .header-brand       │  .page-content        │         right     │
│  .section-panel-left │   .feed-header        │  .panel-content   │
│   .panel-content     │   .composer           │   search, trends… │
│    .feeds-navigation │   .notes              │   .footer         │
│    .compose-link     │    .note              │                   │
│    .account          │    .note …            │                   │
└──────────────────────┴───────────────────────┴───────────────────┘
  .bottom-bar (작은 화면에서만)
```

 - **왼쪽 패널**에는 피드와 계정이 있으며, LeftPanel 컴포넌트가 만듭니다
 - **본문**은 각 페이지의 템플릿이 `body` 블록에 넣은 것입니다
 - **오른쪽 패널**에는 모듈이 `AppendRightPanelBlock` 같은 이벤트로 추가한 것이 들어갑니다

화면 너비에 따라 달라집니다.

| 너비 | 보이는 것 |
| --- | --- |
| `73rem` 초과 | 세 열 모두 |
| `44rem`~`73rem` | 왼쪽 패널은 아이콘만 보이고, 오른쪽 패널은 버튼으로 엽니다 |
| `44rem` 이하 | 본문만 보입니다. 두 패널은 위쪽 버튼으로 열고, 아래쪽에 막대가 있습니다 |

패널은 JavaScript 없이 열립니다. 버튼은 체크박스 `#toggle-panel-left`와 `#toggle-panel-right`의 레이블이고, 스타일시트가 그 상태를
봅니다.

## 스타일시트

`public/assets/default_theme`에 있으며 다음 순서로 불러옵니다.

| 파일 | 내용 |
| --- | --- |
| `reset.css` | 브라우저 사이의 차이를 없앱니다 |
| `root.css` | 변수 |
| `widgets.css` | 양식, 버튼, 설정, 프로필 등 여러 곳에서 쓰는 것 |
| `base.css` | 배치 |
| `feeds.css` | 글, 글 쓰는 양식, 피드 페이지 |

그 뒤에 모듈이 `EndShowStyles`를 처리해 추가한 것이 옵니다. 이 파일들은 `public/plugins`와 `public/components`에 있습니다.

## 변수

고정된 값 대신 변수를 쓰세요. 그래야 모두 같은 모양이 되고 각자 고른 색을 따릅니다.

| 변수 | 쓰는 곳 |
| --- | --- |
| `--foreground`, `--muted` | 글자, 덜 중요한 글자 |
| `--background-hard`, `--background-card` | 페이지, 그 위에 도드라지는 것 |
| `--border`, `--border-field` | 선, 입력란의 테두리 |
| `--accent`, `--on-accent`, `--accent-strong`, `--accent-soft` | 주요 동작과 선택된 것, 그 위의 글자, 변형 |
| `--danger`, `--danger-soft` | 오류와 되돌릴 수 없는 것 |
| `--hover` | 포인터 아래에 있는 것의 배경 위에 덮는 색 |
| `--shadow`, `--scrim` | 메뉴, 열린 패널의 뒤 |
| `--focus` | 포커스가 있는 것의 테두리. `box-shadow`로 씁니다 |
| `--font-body`, `--font-mono` | 글꼴 |
| `--text-xs` … `--text-xl` | 글자 크기 |
| `--space-1` … `--space-8` | 간격 |
| `--radius-sm`, `--radius`, `--radius-full` | 둥근 모서리 |
| `--dur`, `--ease` | 전환 효과 |

색은 `prefers-color-scheme`의 `light`와 `dark`용으로 두 벌이 있으니, 새로 만든 것은 둘 다 확인하세요. 사용자는 Oomox 플러그인으로
`--foreground`, `--background-hard`, `--background-card`, `--border`, `--accent`를 바꿀 수 있습니다. 나머지는 `color-mix`로 여기서
파생되므로 따로 할 일이 없습니다.

## CSS 클래스

클래스는 원하는 대로 써도 되지만, 이미 있는 클래스를 쓰면 나머지와 모양이 같아집니다.

| 이름 | 쓰는 곳 |
| --- | --- |
| `feed-header` | `h1`이 들어가는 페이지 제목. 안쪽의 `feed-actions`에는 제목 옆의 버튼이 들어갑니다 |
| `page-section` | 글 목록이 아닌, 페이지의 한 부분 |
| `section-form`, `form-row` | 양식과 양식의 각 입력란. `{{ form(…) }}`은 두 번째를 알아서 붙입니다 |
| `button-primary`, `button-secondary` | 버튼처럼 보이는 링크. 양식의 버튼은 이미 그렇게 보입니다 |
| `section-panel`, `section-panel-left`, `section-panel-right` | 양옆의 패널 |
| `frame-section` | 오른쪽 패널의 블록 |
| `section-settings` | 설정 목록. `templates/cards/macros/settings.html.twig`의 매크로를 참고하세요 |
| `details-summary-title`, `details-summary-subtitle` | 열고 닫을 수 있는 것의 제목 |
| `alert` | 메시지와 오류 |
| `feed-empty` | 보여 줄 것이 없을 때 나오는 안내 |
| `note`, `note-compact` | 글. 직접 쓰지 말고 `cards/blocks/note.html.twig`를 포함하세요 |
| `avatar` | 아바타 |
| `anchor-hidden`, `accessibility-target` | 접근성 메뉴의 바로 가기가 이동하는 곳 |

## 아이콘

`public/assets/icons`에 있는 `search.svg.twig` 같은 Twig 템플릿이며, 글자의 색을 따릅니다.

```html
{{ icon('search', 'icon') | raw }}
```

옆에 글자가 없다면, 아이콘이 든 요소에 `title`과 `aria-label`이 있어야 합니다.
