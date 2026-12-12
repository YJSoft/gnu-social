# Configuration

The settings of a node are in three places:

| Where | What |
| --- | --- |
| *Site settings*, in the menu of operators | The ones that are changed the most. No need for a shell |
| `social.local.yaml` | Any setting. It's where the page above writes too |
| `.env.local` | What's needed before anything else: the database, the mail server, the queues and the secret |

`social.yaml` and the `config.yaml` of each module have the default values. Don't edit them, since they're replaced when
upgrading.

## `social.local.yaml`

It only has to have what's different from the default values:

```yaml
parameters:
  locals:
    gnusocial:
      site:
        name: My node
        text_limit: 2000
      attachments:
        file_quota: 16777216
```

Lists, such as `nickname: blacklisted`, are replaced by yours rather than added to the default one. The remaining settings
are merged.

After changing it by hand, as the user that owns the files:

```sh
php bin/console cache:clear
```

and restart the [queue](./queue.md), and the [streaming](./streaming.md) service if you're using it. The page does the
first on its own, and leaves the previous file as `social.local.yaml.orig`.

## Settings

Those in the page are marked with a ✓. Sizes are in bytes in the file.

### `site`

| Setting | Default | | Description |
| --- | --- | --- | --- |
| `name` | `GNU social` | ✓ | The name of the node |
| `server` | `CONFIG_DOMAIN` | | The domain. **It can't be changed once the node is in use**, since other servers identify users by it |
| `ssl` | `always` | | With `never`, the addresses in emails and what's sent to other servers start with `http://` |
| `language` | `en` | ✓ | For visitors, and for users who haven't picked one |
| `detect_language` | `true` | ✓ | Use the language of the visitor's browser when it's available |
| `use_email` | `false` | ✓ | Send emails. Needed to confirm addresses, reset passwords and notify by email. See [below](#envlocal) |
| `email` | | ✓ | Who the emails are from. By default, `noreply@` followed by the domain |
| `closed` | `false` | ✓ | Nobody can create an account. `bin/console app:user --create` still can |
| `register_type` | `public` | | Any other value also closes registration |
| `private` | `false` | ✓ | Only users who have logged in can see the node. See [Private node](./private.md) |
| `recovery_disclose` | `false` | ✓ | Say so when there's no account with the email given to reset a password |
| `text_limit` | `1000` | ✓ | The longest note, in characters |
| `x_static_delivery` | `false` | | Let the web server send the files, with `X-Sendfile` or `X-Accel-Redirect`. It has to be configured to do so |

### `new_users`, `nickname` and `password`

| Setting | Default | | Description |
| --- | --- | --- | --- |
| `new_users: can_participate` | `true` | ✓ | Otherwise, new users can only read until approved with `bin/console app:user --approve nickname` |
| `new_users: remote_can_participate` | `true` | ✓ | The same, for people from other servers that this one hadn't seen before |
| `nickname: blacklisted` | Several | ✓ | Nicknames that can't be used |
| `password: min_length` | `6` | ✓ | |
| `password: max_length` | `60` | ✓ | Anything after 72 is ignored by `bcrypt` |
| `security: algorithm` | `bcrypt` | | Or `argon2i` or `argon2id`, if PHP supports them. Passwords are converted as people log in |
| `security: options` | `cost: 12` | | See [`password_hash`](https://www.php.net/manual/en/function.password-hash.php) |

### `attachments`

| Setting | Default | | Description |
| --- | --- | --- | --- |
| `file_quota` | 2 MB | ✓ | The largest file. Also limited by `upload_max_filesize` and `post_max_size` in PHP, and by the web server |
| `user_quota` | 200 MB | ✓ | Total for each user. Empty for no limit |
| `monthly_quota` | 20 MB | ✓ | The same, for each month |
| `supported` | Several | | The types that can be uploaded, with their extension |
| `ext_blacklist` | | ✓ | Extensions that can't, even if their type is above |
| `process_links` | `true` | ✓ | Needed for the previews of links and for storing remote files |
| `sanitize` | `false` | ✓ | Convert uploaded images again, which removes metadata such as the location |
| `memory_limit` | `1024M` | | For PHP, while processing images |
| `dir` | `file/media/attachments/` | | Where they're stored. It has to end in `/` |

### `thumbnail`

| Setting | Default | | Description |
| --- | --- | --- | --- |
| `small`, `medium`, `big` | `32`, `256`, `1200` | ✓ | Sizes, in pixels |
| `default_size` | `medium` | ✓ | The one in feeds |
| `maximum_pixels` | `256000` | ✓ | Images with fewer pixels than this aren't shrunk |
| `minimum_width`, `minimum_height` | `16` | | Images smaller than this are shown as they are |
| `smart_crop` | `false` | ✓ | Crop around the most interesting part, rather than around the centre |
| `mimetype`, `extension` | `image/webp`, `webp` | | Their format |
| `dir` | `file/media/thumbnails/` | | Where they're stored |

### Remote files and previews of links

| Setting | Default | | Description |
| --- | --- | --- | --- |
| `plugin_store_remote_media: allowed_mimetypes` | `[image, video, audio]` | ✓ | What to download from other servers, either whole types or just their first part |
| `plugin_store_remote_media: max_file_size` | 4 MB | ✓ | The largest file to download. `attachments: file_quota` also applies |
| `plugin_store_remote_media: store_original` | `false` | ✓ | Otherwise, only thumbnails are kept |
| `plugin_store_remote_media: smart_crop` | `false` | ✓ | As in `thumbnail` |
| `plugin_embed: store_thumbnails` | `true` | ✓ | Download the images of the previews |
| `plugin_embed: max_file_size` | 4 MB | ✓ | The largest one |
| `allowed_domains`, in both | | ✓ | Regular expressions for the name of the server, such as `(^\|\.)example\.org$`. Empty to allow all |
| `blocked_domains`, in both | | ✓ | The opposite. It takes precedence |

### `feeds` and `plugin_tree_notes`

| Setting | Default | | Description |
| --- | --- | --- | --- |
| `feeds: entries_per_page` | `32` | ✓ | Notes in each page |
| `feeds: cached_replies` | `8` | ✓ | How many replies to keep in the cache for each note |
| `plugin_tree_notes: feed_replies` | `3` | ✓ | How many of them are shown below it in feeds |

### `linkify` and `nofollow`

| Setting | Default | | Description |
| --- | --- | --- | --- |
| `linkify: bare_domains` | `false` | ✓ | Make links from addresses such as `example.org` |
| `linkify: ipv4`, `linkify: ipv6` | `false` | ✓ | The same for IP addresses |
| `linkify: schemes` | Several | | What to recognize as links, depending on what follows the name of the scheme |
| `nofollow: external` | `sometimes` | ✓ | With `never`, links to other sites don't ask search engines not to follow them |

### `cache`

| Setting | Default | Description |
| --- | --- | --- |
| `adapters: default` | `filesystem` | `redis://host:port/database`, `redis:///path/to/socket?database=number`, `memcached://host:port`, `apcu`, or `filesystem` |
| `early_recompute` | `false` | Compute what's about to expire a bit earlier, so that not everyone has to wait for it at the same time |

### Others

| Setting | Default | | Description |
| --- | --- | --- | --- |
| `posting: use_short_language_display` | `true` | ✓ | Show `en` rather than `English` in the form to write notes |
| `discovery: cors` | `true` | ✓ | Let scripts in other sites look up our users with WebFinger |
| `webfinger: owner` | | | Who to contact about the node, as `user@example.org`. By default, the first operator |
| `fix: legacy_http` | `false` | | Whether the node used `http://` before, so that those who know it that way still recognize it |
| `plugin_webhooks: method` | `post` | ✓ | Or `put` |
| `plugin_pinboard: token_length` | `64` | ✓ | For new tokens |
| `oauth2: private_key`, `public_key` | In `file/oauth` | | The keys for applications, created by `bin/install_plugins.sh` |
| `oauth2: private_key_password`, `encryption_key` | | | The second one is derived from `APP_SECRET` by default |
| `streaming` | | | See [Streaming](./streaming.md#configuration) |

`social.yaml` has some other settings that come from previous versions, such as `profile`, `invite`, `url_shortener` or
`robots_txt`. They aren't used yet, so changing them does nothing.

## `.env.local`

| Variable | Description |
| --- | --- |
| `APP_ENV` | `prod`, unless you're changing the code |
| `APP_SECRET` | Random and private. Changing it invalidates the links sent by email and the sessions of applications |
| `CONFIG_DOMAIN`, `CONFIG_NODE_NAME` | Only used to create `social.local.yaml` if there isn't one |
| `DATABASE_URL` | `postgresql://user:password@host:5432/name?serverVersion=17&charset=utf8` |
| `MAILER_DSN` | The [mail server](https://symfony.com/doc/current/mailer.html#transport-setup), such as `smtp://user:password@host:587`, or `sendmail://default` |
| `MESSENGER_TRANSPORT_DSN_HIGH`, `MESSENGER_TRANSPORT_DSN_LOW` | Where the [queues](./queue.md#storage) are stored. By default, in the database |
| `TRUSTED_PROXIES` | Addresses, separated by commas, of the proxies in front of the web server, whose `X-Forwarded-*` headers are to be trusted |
| `TRUSTED_HOSTS` | Regular expression with the names by which the node can be reached |

It also needs `php bin/console cache:clear` and restarting the queue.

## Users

```sh
php bin/console app:user --create=someone@example.org nickname   # Asks for the password
php bin/console app:user --password nickname                     # Change it
php bin/console app:user --approve nickname                      # Let them post, or --silence for the opposite
php bin/console app:user --operator nickname                     # Let them change the settings, or --no-operator
```

`--approve` and `--silence` also accept the number that identifies someone, for people from other servers.
