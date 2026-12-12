템플릿
=========

GNU social은 [Twig 템플릿 엔진](https://twig.symfony.com/)을 씁니다. 코어의 템플릿은 `templates`에, 각 모듈의 템플릿은 그 모듈의
`templates` 폴더에 있습니다. 이름을 함께 쓰므로, 모듈 이름으로 된 폴더 안에 두세요.

화면과 관련된 이벤트를 처리할 때는 `App\Util\Formatting::twigRenderFile`이나 `App\Util\Formatting::twigRenderString`으로 여러분의 twig
조각을 추가합니다.

예
-------

```php
public function onAppendRightPanelBlock(Request $request, array $vars, array &$res): EventResult
{
    if ($vars['path'] === 'note_attachment_show') {
        $related_notes = DB::dql(
            'select n from attachment_to_note an join note n with n.id = an.note_id where an.attachment_id = :attachment_id',
            ['attachment_id' => $vars['vars']['attachment_id']],
        );
        $res[] = Formatting::twigRenderFile('attachmentShowRelated/attachmentRelatedNotes.html.twig', ['related_notes' => $related_notes, 'have_user' => Common::user() !== null]);
    }
    return Event::next;
}
```

Twig 언어의 사용법은 [Twig 문서](https://twig.symfony.com/doc/3.x/templates.html)를 참고하세요.

페이지
-----

페이지 전체의 템플릿은 `stdgrid.html.twig`를 확장하고 다음 블록을 채웁니다.

```html
{% extends 'stdgrid.html.twig' %}

{% block title %}{% trans %}Title of the page{% endtrans %}{% endblock %}

{% block body %}
    <header class="feed-header"><h1>{% trans %}Title of the page{% endtrans %}</h1></header>
    <section class="page-section">…</section>
{% endblock body %}
```

쓸 클래스는 [디자이너 안내서](../designer/)에 있습니다.

함수
---------

Twig와 Symfony의 함수 말고도 다음이 있습니다.

| 함수 | 용도 |
| --- | --- |
| `config(section, setting)` | 설정 |
| `handle_event(name, …)` | 모듈이 추가하는 것. [이벤트](./events.md)를 참고하세요 |
| `icon(name, class)` | `public/assets/icons`의 아이콘 |
| `mention(actor)` | 사람의 주소 |
| `active(route)`, `is_route(route)` | 현재 페이지인지 여부. 앞의 것은 CSS 클래스로 돌려줍니다 |
| `trans(…)`, `trans_list(list)` | `_m`과 같습니다. [국제화](./i18n.md)를 참고하세요 |

변수는 이스케이프됩니다. `raw`는 `note.getRendered()`처럼 이미 HTML인 것에만 쓰고, 누군가 직접 쓴 내용에는 절대로 쓰지 마세요.

스타일시트
-----------

`EndShowStyles`를 처리해 추가합니다. 파일은 `public/plugins/Name`에 있어야 합니다.

```php
public function onEndShowStyles(array &$styles, string $route): EventResult
{
    $styles[] = 'plugins/Name/assets/css/name.css';
    return Event::next;
}
```
