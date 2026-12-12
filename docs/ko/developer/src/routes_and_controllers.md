# 라우트와 컨트롤러

## 라우트

GNU social은 요청을 받으면 컨트롤러를 불러 응답을 만듭니다. 라우팅 설정은 들어오는 URL마다 어떤 동작을 실행할지 정합니다.

라우트는 `AddRoute` 이벤트를 처리해 만듭니다.

```php
public function onAddRoute(Router $r): EventResult
{
    $r->connect('avatar_default', '/avatar/default/{size<full|big|medium|small>?medium}', [Controller\Avatar::class, 'default_avatar_view']);
    $r->connect('avatar_settings', '/settings/avatar', [Controller\Avatar::class, 'settings_avatar']);
    return Event::next;
}
```

핵심은 `$r->connect(string $id, string $uri_path, $target, ?array $options = [], ?array $param_reqs = [])`입니다. `$r`은
`App\Core\Router`입니다. 인자는 다음과 같습니다.
* `id`: 라우트의 고유한 식별자. 나중에 URL을 만들 때 등에 이것으로 가리킵니다
* `uri_path`: 맞춰 볼 URL. 고정이거나 매개변수가 있을 수 있습니다. 바뀌는 부분은 `{...}`로 감싸며 이름이 서로 달라야 합니다
* `target`: _[클래스, 부를 메서드]_ 배열이거나 _클래스_. [아래](#http-method)를 참고하세요
* `param_reqs`: `['parameter_name' => 'regex']`로 쓰거나, 조건을 `{parameter_name<regex>}`처럼 안에 씁니다
* `options['accept']`: 이 라우트에 맞는 Accept 헤더의 값
* `options['format']`: 응답의 콘텐츠 형식
* `options['http-methods']`: 받아들일 HTTP 메서드. 기본은 전부입니다
* `options['condition']`: [Symfony 표현식](https://symfony.com/doc/current/routing.html#matching-expressions). `accept`가 있으면
  무시됩니다
* `options['template']`: 라우트에서 twig 템플릿을 바로 그립니다. 이때 target은 `App\Controller\TemplateController`입니다

`Router::url('avatar_settings')`는 주소를 돌려주고, `Router::url('avatar_default', ['size' => 'big'], Router::ABSOLUTE_URL)`은 도메인까지
포함합니다. 템플릿에서는 `path('avatar_settings')`를 쓰세요.

### 참고

* 특별한 매개변수 `_format`으로 Request 객체의 "요청 형식"을 정할 수 있습니다. 응답의 Content-Type을 정하는 데 쓰입니다(예를 들어 json
  형식은 application/json이 됩니다). `options['format']`이나 `HTTP Accept 헤더`의 정보를 덮어쓰지는 _않습니다_.

```php
$r->connect(id: 'article_show', uri_path: '/articles/search.{_format}',
    target: [ArticleController::class, 'search'],
    param_reqs: ['_format' => 'html|xml']
);
```

* 알맞은 accept 헤더 배열의 예는 다음과 같습니다.

```php
$r->connect('json_test', '/json_only', [C\JSON::class, 'test'], options: [
    'accept' => [
        'application/ld+json; profile="https://www.w3.org/ns/activitystreams"',
        'application/activity+json',
        'application/json',
        'application/ld+json'
    ]]);
```

### 주소 속의 글과 사람

데이터베이스에서 글과 사람을 식별하는 번호는 아무에게도 보이지 않습니다. 주소에는 무작위 식별자가 쓰이며, 매개변수의 이름이
`note_id`와 `actor_id`라면 변환은 알아서 됩니다.

```php
$r->connect('favourite_add', '/object/note/{note_id<' . Note::PUBLIC_ID_REGEX . '>}/favour', [Controller\Favourite::class, 'favouriteAddNote']);
```

컨트롤러는 번호를 받고, `Router::url`에도 번호를 줍니다.

## 컨트롤러

컨트롤러는 `App\Core\Controller`를 확장한 클래스이며, 라우트가 이어지는 메서드를 가집니다. 메서드는 Request 객체(`$this->request`에도
있습니다)에서 정보를 읽고 Response 객체나 배열을 돌려줍니다. 라우트의 매개변수가 인자가 됩니다.

배열을 돌려주면 응답은 요청받은 형식에 따라 달라집니다. `_template`의 템플릿에 나머지 요소를 변수로 넣어 만든 페이지이거나, 그 요소를
담은 JSON입니다. 페이지로만 쓸 것이라면 다른 형식은 신경 쓰지 않아도 되지만, 보이면 안 되는 것은 넣지 마세요. 다음 요소도
특별합니다.

| 요소 | 용도 |
| --- | --- |
| `_template` | 쓸 템플릿 |
| `_redirect` | 무언가를 보여 주는 대신 이동할 주소 |
| `_status` | HTTP 상태 코드 |
| `_headers` | 추가할 HTTP 헤더 |

오류를 보여 주려면 [예외](./exceptions.md)를 던지세요.

`$this->int('page')`, `$this->string('q')`, `$this->bool('canonical')`은 주소의 매개변수를 돌려주며, 없으면 `null`입니다.

글 목록이라면 대신 `Component\Collection\Util\Controller\FeedController`를 확장하세요.

### HTTP 메서드 {#http-method}

라우트의 target이 클래스뿐이라면, 부를 메서드는 요청의 메서드에 따라 `onGet`, `onPost` 등으로 정해집니다. 맞는 것이 없으면 `handle`을
부릅니다.

```php
class OEmbed extends Controller
{
    public function onGet(Request $request): array|Response
    {
        return ['_template' => 'something.html.twig', 'variable' => 42];
    }
}
```

### 누가 요청했는지

`Common::user()`는 로그인한 `LocalUser` 또는 `null`이고, `Common::actor()`는 그 `Actor`입니다. 로그인한 사람만 쓸 수 있다면
`Common::ensureLoggedIn()`을 쓰세요. 사용자를 돌려주거나 로그인 페이지로 보냅니다.

요청한 사람이 그 일을 해도 되는지, 돌려줄 내용을 봐도 되는지 `$actor->canModerate($other)`와 `$note->isVisibleTo($actor)`로 항상
확인하세요.

### 양식

```php
public function settings_avatar(Request $request): array
{
    $form = Form::create([
        ['avatar', FileType::class,     ['label' => _m('Avatar'), 'help' => _m('You can upload your personal avatar. The maximum file size is 2MB.'), 'multiple' => false, 'required' => false]],
        ['remove', CheckboxType::class, ['label' => _m('Remove avatar'), 'help' => _m('Remove your avatar and use the default one'), 'required' => false, 'value' => false]],
        ['save_avatar', SubmitType::class, ['label' => _m('Submit')]],
    ]);

    $form->handleRequest($request);

    if ($form->isSubmitted() && $form->isValid()) {
        $data = $form->getData();
        $user = Common::ensureLoggedIn();
        // Do things
        throw new RedirectException(); // To the same page
    }

    return ['_template' => 'avatar/settings.html.twig', 'avatar' => $form->createView()];
}
```

[Symfony 양식](https://symfony.com/doc/current/forms.html)이므로 다른 사이트가 대신 보내는 것을 막아 줍니다. 무언가를 바꾸는 동작은
양식이거나 토큰을 확인해야 하며, 단순한 링크여서는 안 됩니다.

한 페이지에 있는 양식은 제출 버튼의 이름이 서로 달라야 합니다. 이것으로 양식을 구별하기 때문입니다.
