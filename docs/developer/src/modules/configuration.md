# Adding configuration to a Module

## The trade-off between re-usability and usability

> The more general the interface, the greater the re-usability, but it is then more
> complex and hence less usable.

It is often good to find a compromise by means of configuration.

## Module configuration

The default configuration is placed in `plugins/Name/config.yaml`. The first level is the name of the module, in lower
case: `FirstSecond` is `firstsecond`.

```yaml
parameters:
  name:
    setting: 42
```

It's read with `Common::config('name', 'setting')` or, in templates, with `config('name', 'setting')`.

Whoever runs the node can override it in `social.local.yaml` with:

```yaml
parameters:
  locals:
    name:
      setting: 1337
```

To also have it in *Site settings*, add it to `App\Util\Form\SiteSettings::categories()`.
