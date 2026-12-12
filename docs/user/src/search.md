# Search

Write words to find the notes that have them, and the people with them in their name. To look for an exact phrase, put it
in quotes. All the conditions have to match, unless there's an `OR` between them. Parentheses can be used to group them:

```
cats (photo OR "my drawing") lang:en
```

| Write | To find |
| --- | --- |
| `@nickname@example.org` | Someone, also in other instances |
| `https://example.org/…` | A note or a profile of another instance, by its address |
| `tag:#cats` | Notes with a tag |
| `people:#artist` | People with a tag in their profile |
| `lang:en` | What's in a language. For several, `lang:en,ko` |
| `note-local:true` | Notes from this instance, or with `false`, from others |
| `note-types:media` | Notes with attachments |
| `note-from:subscribed` | Notes from those you're subscribed to |
| `actor-types:group` | Groups. Also `person` and `bot` |

You don't have to remember them, as *Advanced search* has a form that writes them for you.

## Saving a search

In *Extra options*, give it a title and choose *Subscribe*. It'll be in the left panel, as any other [feed](./feeds.md).
