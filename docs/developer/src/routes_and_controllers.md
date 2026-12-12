# Routes and Controllers
## Routes
When GNU social receives a request, it calls a
controller to generate the response. The routing
configuration defines which action to run for each
incoming URL.

You create routes by handling the `AddRoute` event.

```php
public function onAddRoute(Router $r): EventResult
{
    $r->connect('avatar_default', '/avatar/default/{size<full|big|medium|small>?medium}', [Controller\Avatar::class, 'default_avatar_view']);
    $r->connect('avatar_settings', '/settings/avatar', [Controller\Avatar::class, 'settings_avatar']);
    return Event::next;
}
```

The magic goes on `$r->connect(string $id, string $uri_path, $target, ?array $options = [], ?array $param_reqs = [])`.
`$r` is an `App\Core\Router`. Here's how it works:
* `id`: a unique identifier for your route so that you can easily refer to it later, for instance when generating URLs;
* `uri_path`: the url to be matched, can be static or have parameters. The variable parts are wrapped in `{...}` and they must have a unique name;
* `target`: Can be an array _[Class, Method to invoke]_ or just the _Class_, see [below](#http-method);
* `param_reqs`: You can either do `['parameter_name' => 'regex']` or write the requirement inline `{parameter_name<regex>}`;
* `options['accept']`: The Accept header values this route will match with;
* `options['format']`: Response content-type;
* `options['http-methods']`: The HTTP methods it accepts, all of them by default;
* `options['condition']`: A [Symfony expression](https://symfony.com/doc/current/routing.html#matching-expressions). It's ignored if there's an `accept`;
* `options['template']`: Render a twig template directly from the route, with `App\Controller\TemplateController` as the target.

`Router::url('avatar_settings')` returns its address, and `Router::url('avatar_default', ['size' => 'big'], Router::ABSOLUTE_URL)`
includes the domain. In templates, use `path('avatar_settings')`.

### Observations

* The special parameter `_format` can be used to set the "request format" of the Request object. This is used for such things as setting the Content-Type of the response (e.g. a json format translates into a Content-Type of application/json).
  This does _not_ override the `options['format']` nor the `HTTP Accept header` information.
```php
$r->connect(id: 'article_show', uri_path: '/articles/search.{_format}',
    target: [ArticleController::class, 'search'],
    param_reqs: ['_format' => 'html|xml']
);
```
* An example of a suitable accept headers array would be:
```php
$r->connect('json_test', '/json_only', [C\JSON::class, 'test'], options: [
    'accept' => [
        'application/ld+json; profile="https://www.w3.org/ns/activitystreams"',
        'application/activity+json',
        'application/json',
        'application/ld+json'
    ]]);
```

### Notes and people in addresses

The numbers that identify notes and people in the database aren't shown to anyone. In addresses they're random
identifiers, and the conversion is done for you, as long as the parameters are called `note_id` and `actor_id`:

```php
$r->connect('favourite_add', '/object/note/{note_id<' . Note::PUBLIC_ID_REGEX . '>}/favour', [Controller\Favourite::class, 'favouriteAddNote']);
```

The controller gets the number, and `Router::url` expects it.

## Controllers

A controller is a class that extends `App\Core\Controller`, with the methods that the routes lead to. They read information
from the Request object, which is also in `$this->request`, and return either a Response object or an array. The
parameters of the route are their arguments.

With an array, the response depends on what was asked for: a page, made with the template in `_template` and the remaining
elements as its variables, or JSON, with those elements. So, if it's going to be a page only, don't worry about the
others, but don't put there anything that shouldn't be seen. These other ones are special too:

| Element | Use |
| --- | --- |
| `_template` | The template to use |
| `_redirect` | Address to go to, instead of showing something |
| `_status` | HTTP status code |
| `_headers` | Additional HTTP headers |

To show an error, throw an [exception](./exceptions.md).

`$this->int('page')`, `$this->string('q')` and `$this->bool('canonical')` return the parameters of the address, or `null`.

Lists of notes should extend `Component\Collection\Util\Controller\FeedController` instead.

### HTTP method

If the target of the route is just the class, the method called depends on the one of the request: `onGet`, `onPost`… or
`handle`, if there isn't one for it:

```php
class OEmbed extends Controller
{
    public function onGet(Request $request): array|Response
    {
        return ['_template' => 'something.html.twig', 'variable' => 42];
    }
}
```

### Who is asking

`Common::user()` is the `LocalUser` who is logged in, or `null`, and `Common::actor()` their `Actor`. If it's only for those
who are, `Common::ensureLoggedIn()` returns the first one or sends them to the log in page.

Always check that whoever asks can do it and can see what's returned, with `$actor->canModerate($other)` and
`$note->isVisibleTo($actor)`.

### Forms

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

They're [Symfony forms](https://symfony.com/doc/current/forms.html), so they're protected against other sites sending them.
Anything that changes something has to be a form or check a token, never just a link.

The name of the submit button has to be different in each form of a page, as it's how to tell them apart.
