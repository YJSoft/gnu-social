# Custom emojis

Images that are used by writing their name between colons, such as `:blobcat:`, in notes and in the names and bios of
people. They're sent along to other servers, and applications show them in their list too.

## Adding them

In *Site settings › Custom emojis*, choose one or more images. Each one is called as its file, so many can be added at once,
or write the name if it's only one. The category groups them when choosing one.

They can be PNG, GIF, WebP, AVIF, JPEG or SVG, and animated. Make sure that you're allowed to use them.

Adding one with the name of another replaces it. When one is removed, its name is shown in the notes that had it.

## Those of other servers

They're downloaded when a note or a profile that uses them arrives, and only used in what comes from that server. If one
can't be downloaded its name is shown, and it's tried again the next time.

What arrived before version 3 had them, in December 2026, shows their names. To get the ones in the last thousand notes and
in the profiles:

```sh
php bin/console emoji:fetch
```

## Settings

In `social.local.yaml`, see [Configuration](./configuration.md):

```yaml
parameters:
  locals:
    customemoji:
      max_size: 1048576 # The largest image, in bytes
```

The images are in `file/emoji`.
