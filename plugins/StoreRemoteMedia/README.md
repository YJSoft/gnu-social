# StoreRemoteMedia plugin for GNU social

Downloads the images, videos and audio that notes link to, including the attachments of notes from other servers, so that
visitors don't have to connect to those. The Embed plugin is the one that handles links to pages.

## Settings

In *Site settings › Remote files*, or in `social.local.yaml`:

```yaml
parameters:
  locals:
    gnusocial:
      plugin_store_remote_media:
        store_original: false
        max_file_size: 4000000
        smart_crop: false
        allowed_mimetypes: [image, video, audio]
        allowed_domains: []
        blocked_domains: ['(^|\.)example\.org$']
```

 - `store_original`: Whether to keep the original files, rather than only a thumbnail
 - `max_file_size`: The largest file to download, in bytes. `attachments: file_quota` also applies
 - `smart_crop`: Crop the thumbnails around the most interesting part
 - `allowed_mimetypes`: Either whole types, such as `image/png`, or just their first part
 - `allowed_domains`: Regular expressions for the name of the server. Escape the dots and end them with `$`. If it's empty,
   which is the default, all are allowed
 - `blocked_domains`: The opposite. It takes precedence

`attachments: process_links` has to be enabled, as it is by default.
