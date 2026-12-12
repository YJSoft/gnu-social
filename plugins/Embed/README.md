# Embed plugin for GNU social

Shows a preview, with the title, the description and an image, of the pages that notes link to, using both
[Open Graph](https://ogp.me/) and [oEmbed](https://oembed.com/) data. It also provides oEmbed data for our own notes, in
`/main/oembed`.

## Settings

In *Site settings › Link previews*, or in `social.local.yaml`:

```yaml
parameters:
  locals:
    gnusocial:
      plugin_embed:
        store_thumbnails: true
        max_file_size: 4000000
        allowed_domains: []
        blocked_domains: ['(^|\.)example\.org$']
```

 - `store_thumbnails`: Whether to download the images of the previews
 - `max_file_size`: The largest image to download, in bytes. `attachments: file_quota` also applies
 - `allowed_domains`: Regular expressions for the name of the server. Escape the dots and end them with `$`. If it's empty,
   which is the default, all are allowed
 - `blocked_domains`: The opposite. It takes precedence

`attachments: process_links` has to be enabled, as it is by default. The size of the images is the one of every other
thumbnail.
