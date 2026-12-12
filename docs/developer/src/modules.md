# Developing Modules
By now you should have already read on how to interact with GNU social's internals.

So now you want to include your own functionality. For that you can create a plugin or
replace a component.

## Location

Plugins are placed in `plugins` and components in `components`, each in a folder with its name. All of those that are there
are enabled, so to disable a plugin remove its folder. Yours can be there too. `git` will just show it as untracked.

After adding or removing one, run `bin/console cache:clear`.

## Structure

```
plugins/Name
├── Name.php       : Each plugin requires a main class to interact with the GNU social system
├── config.yaml    : Default configuration for the module
├── composer.json  : Libraries that the module needs. They're installed along with the ones of the core
├── README.md      : A good plugin is a documented one :)
├── bin
│   └── install.sh : What to do once when installing it, called by bin/install_plugins.sh
├── Controller
├── Entity
├── Util
│   └── Exception  : A sophisticated plugin may require some internal exceptions, these should extend GNU social's own exceptions
├── templates
│   └── name       : In case the plugin adds visual elements to the UI
└── tests          : Just because it is a plugin, it doesn't mean it shouldn't be equally tested!
```

Only the first one is needed. But you do have to follow this structure in order to have the core autoload your code: the class
`Plugin\Name\Controller\Something` is in `plugins/Name/Controller/Something.php`, and `Component\Name\…` in `components`.

Stylesheets and images have to be in `public/plugins/Name`, since nothing else is available to browsers.

To make a plugin, the class in `Name.php` has to extend `App\Core\Modules\Plugin`.

To make a component, it has to extend `App\Core\Modules\Component`.

As with components, some plugins have to follow special APIs in order to successfully
provide certain functionality. Under `src/Core/Modules` you'll find some abstract
classes that you can extend to implement it properly.

## The main class

The plugin's main class handles [events](./events.md) with `onEventName` and should implement the
function `version` to inform the plugin's current version:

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

The instance of the class is stored in the cache, so don't keep anything about a request in its properties.
