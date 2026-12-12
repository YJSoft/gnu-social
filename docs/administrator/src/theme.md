# Themes

There's a single theme, with light and dark variants that follow the system of each visitor. It's made of the stylesheets
in `public/assets/default_theme`, and nearly everything in it derives from the variables in `root.css`.

Each user can change the colours for themselves in *Settings › Colours*, with the Oomox plugin.

## Changing it for everyone

Don't edit the files of the theme, since they'd conflict when upgrading. Create a plugin that adds a stylesheet after
those instead. `plugins/MyTheme/MyTheme.php`:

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

And `public/plugins/MyTheme/theme.css`:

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

Then run `php bin/console cache:clear`. The [Designer's handbook](../designer/) has the list of variables and how pages are
laid out.

Plugins can also replace a template, by handling the `OverrideTemplate` event, or add things to pages, see the
[Developer's handbook](../developer/templates.html).

## Images

 - `public/assets/icons/logo.svg.twig` is the logo at the top of the page
 - `public/favicon.ico` is the icon in browsers
 - `public/assets/default-avatar.svg` is the avatar of who doesn't have one

These can't be changed without editing the files, so keep a copy of yours.
