Templates
=========

GNU social uses the [Twig template engine](https://twig.symfony.com/).
The ones of the core are in `templates`, and those of each module in its own `templates` folder. As they share their names, put
them in a folder with the name of the module.

When you handle a UI-related event, you add your own twig snippets either with
`App\Util\Formatting::twigRenderFile` or `App\Util\Formatting::twigRenderString`.

Example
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

Regarding using the Twig language, you can refer to
[Twig Documentation](https://twig.symfony.com/doc/3.x/templates.html).

Pages
-----

The template of a whole page extends `stdgrid.html.twig`, and fills in these blocks:

```html
{% extends 'stdgrid.html.twig' %}

{% block title %}{% trans %}Title of the page{% endtrans %}{% endblock %}

{% block body %}
    <header class="feed-header"><h1>{% trans %}Title of the page{% endtrans %}</h1></header>
    <section class="page-section">…</section>
{% endblock body %}
```

See the [Designer's handbook](../designer/) for the classes to use.

Functions
---------

Besides the ones of Twig and of Symfony, there are:

| Function | Use |
| --- | --- |
| `config(section, setting)` | A setting |
| `handle_event(name, …)` | What modules add, see [Events](./events.md) |
| `icon(name, class)` | An icon from `public/assets/icons` |
| `mention(actor)` | The address of someone |
| `active(route)`, `is_route(route)` | Whether it's the current page, the first one as a CSS class |
| `trans(…)`, `trans_list(list)` | The same as `_m`, see [Internationalization](./i18n.md) |

Variables are escaped. Only use `raw` with what's already HTML, such as `note.getRendered()`, and never with what someone
wrote.

Stylesheets
-----------

Handle `EndShowStyles` to add one, which has to be in `public/plugins/Name`:

```php
public function onEndShowStyles(array &$styles, string $route): EventResult
{
    $styles[] = 'plugins/Name/assets/css/name.css';
    return Event::next;
}
```
