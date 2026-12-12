# The Core
This documentation adopted a top-down approach. We believed this to be the most helpful as it reduces the time needed
to start developing third party plugins. To contribute to GNU social's core, on the other hand, it's important to
[understand its flows](./core/overview.md) and internals well.

The `core` tries to be minimal. The essence of it being various wrappers around Symfony. It's in `src`:

| Folder | What it has |
| --- | --- |
| `Core` | The wrappers, the module system and the base classes of controllers and entities |
| `Entity` | What everything else is about: actors, notes and activities |
| `Controller`, `Routes` | The few pages that aren't in a component |
| `Util` | Functions that don't depend on the rest, exceptions and forms |
| `Command` | Commands of `bin/console` |
| `DependencyInjection` | What's done when the container is compiled |
| `Twig` | Functions for templates |
| `Security` | Logging in |
