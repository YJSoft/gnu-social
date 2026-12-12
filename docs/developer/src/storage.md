# Attachments, Files, Thumbnails and Links

An attachment in GNU social is a file that someone uploaded, or that was copied from another server. Those and the links
in notes are in the Attachment and Link components.

## Files

### Storage
Not every information should be stored in the database. Large blobs of data usually
find their space in storage. The two most common file abstractions you will find in
GNU social are `App\Util\TemporaryFile` and
`Symfony\Component\HttpFoundation\File\UploadedFile`.

The `UploadedFile` comes from Symfony and you'll find it when
working with forms that have file upload as inputs. The
`TemporaryFile` is how GNU social handles/represents any file that isn't
in a permanent state, i.e., not yet ready to be moved to storage.

So, the `Attachment` entity won't store the information, only point to it.

#### Example
Here's how the `ImageEncoder` plugin creates a temporary file to manipulate an
image in a transaction fashion before committing its changes:

```php
// TemporaryFile handles deleting the file if some error occurs
$temp = new TemporaryFile(['prefix' => 'image', 'suffix' => $extension]);

$image = Vips\Image::newFromFile($file->getRealPath(), ['access' => 'sequential']);
$image = $image->crop(left: 0, top: 0, width: $image->width, height: $image->height);
$image->writeToFile($temp->getRealPath());

// Replace original file with the sanitized one
$temp->commit($file->getRealPath());
```

Note how we:
1. created a temporary file `$temp`,
2. then write the in-memory `$image` manipulation of `$file` to storage in `$temp`
3. and only then commit the changes in `$temp` to `$file`'s location.

If anything failed in 2 we would risk corrupting the input `$file`. In this case,
for performance's sake, most of the manipulation happens in memory. But it's
obvious that `TemporaryFile` can also be very useful for eventual in-storage
manipulations.

## Return a file via HTTP
Okay, it's fun that you can save files. But it isn't very
useful if you can't show the amazing changes or files you
generated to the client. For that, GNU social has
`App\Core\GSFile`.

### Example

```php
public function avatar_view(Request $request, int $actor_id, string $size): Response
{
    $res = \Component\Avatar\Avatar::getAvatarFileInfo($actor_id, $size);
    return GSFile::sendFile($res['filepath'], $res['mimetype'], $res['title'], disposition: 'inline');
}
```

Simple enough.

### Attachments: Storing a reference in database
Finally, you need a way to refer to previous files.
GNU social calls that representation of `Component\Attachment\Entity\Attachment`.
If a note refers to an `Attachment` then you can link them
using the entity `AttachmentToNote`.

> **Important:** The core hashes the files and reuses
> `Attachment`s. Therefore, if you're deleting a file from
> storage, you must ensure it is really intended and safe.

`GSFile::storeFileAsAttachment` checks that the type of the file is allowed, stores it and returns its `Attachment`, either
a new one or the one that already had the same file. Then, it's up to you to store it in the database:

```php
Event::handle('EnforceUserFileQuota', [$file->getSize(), $actor->getId()]);
$attachment = GSFile::storeFileAsAttachment($file);
DB::persist($attachment);
DB::persist(AttachmentToNote::create(['attachment_id' => $attachment->getId(), 'note_id' => $note->getId(), 'title' => $file->getClientOriginalName()]));
DB::flush();
```

To post a note, `Component\Posting\Posting::storeLocalNote` does that and everything else.

#### Killing an attachment

Because deleting an attachment is different from deleting your
regular entity, to delete an attachment you should call the
member function `kill()`. It will decrease the lives count and
only remove it if it has lost all its lives.

## Thumbnails

You can have an `AttachmentThumbnail` of each size for every `Attachment`. `$attachment->getThumbnail('small')` returns
it, creating it if there isn't one, or `null` if no plugin knows how to. The sizes are `small`, `medium` and `big`.

They're made by the plugins that handle `FileResizerAvailable`, such as `ImageEncoder` and `VideoEncoder`. Their size in
pixels and their format are in the [configuration](../administrator/configuration.html#thumbnail).

The addresses of files and thumbnails include the note they're in, so that only who can see the note can see them. That's
why `getUrl` and `getThumbnailUrl` ask for it.

## Trade-offs between decoupling and complexity

You'll note that
the Attachment entity has fairly specific fields such
as `width` and `height`. Maybe for an Attachment
you could use the width field for the cover image of a
song, or not and just leave it null. And for a song
preview you could use width for duration and leave `height`
as null. The point is, we could have the entities
ImageAttachment and an ImageAttachmentThumbnail being
created by the ImageEncoder plugin and move these
specificities to the plugin. But the end code would
require more database requests, become heavier,
and become harder to read. And maybe we're wasting a
bit more space (maybe!). But if that's the case, it's
far from significant. The processing cost and ease of
understanding outweighs the storage cost.

## Links

`Component\Link\Entity\Link` represents an address in a note, with its type. `Link::getOrCreate($url)` asks the server
for it, so it can take some time.

When a note has one, `NewLinkFromNote` is emitted, and it's handled by:

 - `Embed`, for pages. It looks for their title, description and image
 - `StoreRemoteMedia`, for files. It stores a copy or a thumbnail

To show something for a link, handle `ViewLink`.
