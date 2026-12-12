# Design considerations
Humans have an innate understanding for common, predictable and repeatable concepts. Our brains are, in fact, hardwired 
to take advantage of such phenomena. Patterns emerge when concepts and actions, interlinked, construct a predictable outcome.
This basic idea should always be employed into the design of a user interface, because it inherently supplies an innate 
understanding of user interaction.

So, just bear this in mind. Try not to reinvent HTML elements, use them properly.

The designer docs are intended to help out in the development processes of both the Core components, and Plugins. 
With an emphasis on the frontend side of things, of course.

 - **It has to work without JavaScript.** It's used to make some things nicer, never to make them possible
 - **It has to work with a keyboard and with a screen reader.** Use the element that already does what you want, give a
   name to the ones that only have an icon, and don't remove the outline of what has the focus
 - **It has to work in a phone.** The same page is used in all sizes
 - **All texts are translated**, so don't rely on how long they are, see
   [Internationalization](../developer/i18n.html)

## Basic layout
_Any of the following is about the **default theme**, your mileage may vary._

`templates/base.html.twig` has the structure of every page:

```
┌─ .app-shell ─────────────────────────────────────────────────────┐
│ .page-header         │ .page-content-wrapper │ .section-panel-   │
│  .header-brand       │  .page-content        │         right     │
│  .section-panel-left │   .feed-header        │  .panel-content   │
│   .panel-content     │   .composer           │   search, trends… │
│    .feeds-navigation │   .notes              │   .footer         │
│    .compose-link     │    .note              │                   │
│    .account          │    .note …            │                   │
└──────────────────────┴───────────────────────┴───────────────────┘
  .bottom-bar, only in small screens
```

 - The **left panel** has the feeds and the account, from the LeftPanel component
 - The **main content** is what the template of each page puts in the `body` block
 - The **right panel** has what modules add to it with events such as `AppendRightPanelBlock`

It depends on the width of the screen:

| Width | What's shown |
| --- | --- |
| More than `73rem` | The three columns |
| From `44rem` to `73rem` | The left panel with only its icons, and the right one is opened with a button |
| Up to `44rem` | Only the main content. Both panels are opened with buttons at the top, and there's a bar at the bottom |

The panels are opened without JavaScript: the button is the label of a checkbox, `#toggle-panel-left` or
`#toggle-panel-right`, that the stylesheet looks at.

## Stylesheets

They're in `public/assets/default_theme`, and loaded in this order:

| File | What it has |
| --- | --- |
| `reset.css` | Undoes the differences between browsers |
| `root.css` | The variables |
| `widgets.css` | What's used in many places: forms, buttons, settings, profiles… |
| `base.css` | The layout |
| `feeds.css` | Notes, the form to write them, and the pages of feeds |

After them come the ones that modules add by handling `EndShowStyles`. Those are in `public/plugins` and
`public/components`.

## Variables

Use these rather than fixed values, so that everything looks the same and follows the colours that each one has chosen.

| Variables | For |
| --- | --- |
| `--foreground`, `--muted` | Text, and the less important one |
| `--background-hard`, `--background-card` | The page, and what stands out from it |
| `--border`, `--border-field` | Lines, and the border of fields |
| `--accent`, `--on-accent`, `--accent-strong`, `--accent-soft` | Main actions and what's selected, the text over it, and its variants |
| `--danger`, `--danger-soft` | Errors and what can't be undone |
| `--hover` | Over the background of what's under the pointer |
| `--shadow`, `--scrim` | Menus, and what's behind an open panel |
| `--focus` | The outline of what has the focus, as a `box-shadow` |
| `--font-body`, `--font-mono` | Fonts |
| `--text-xs` … `--text-xl` | Sizes of the text |
| `--space-1` … `--space-8` | Separation |
| `--radius-sm`, `--radius`, `--radius-full` | Rounded corners |
| `--dur`, `--ease` | Transitions |

There are two sets of colours, for `prefers-color-scheme: light` and `dark`, so check anything new in both. Users can
change `--foreground`, `--background-hard`, `--background-card`, `--border` and `--accent` with the Oomox plugin. The
remaining ones derive from those with `color-mix`, so there isn't a need to do anything for it.

## CSS classes reference

You can use whatever classes you may want, but the ones that exist already look as the rest:

| Name | For |
| --- | --- |
| `feed-header` | The title of a page, with its `h1`. `feed-actions`, inside, has the buttons next to it |
| `page-section` | A part of a page that isn't a list of notes |
| `section-form`, `form-row` | A form, and each one of its fields. `{{ form(…) }}` already adds the second one |
| `button-primary`, `button-secondary` | Links that look like buttons. Those in forms already do |
| `section-panel`, `section-panel-left`, `section-panel-right` | The side panels |
| `frame-section` | A block in the right panel |
| `section-settings` | The list of settings. See the macros in `templates/cards/macros/settings.html.twig` |
| `details-summary-title`, `details-summary-subtitle` | The title of something that can be opened and closed |
| `alert` | Messages and errors |
| `feed-empty` | What's shown when there's nothing to show |
| `note`, `note-compact` | Notes. Include `cards/blocks/note.html.twig` instead of writing them |
| `avatar` | Avatars |
| `anchor-hidden`, `accessibility-target` | Where the shortcuts of the accessibility menu lead |

## Icons

They're Twig templates in `public/assets/icons`, such as `search.svg.twig`, and they use the colour of the text:

```html
{{ icon('search', 'icon') | raw }}
```

If there's no text next to it, what has the icon needs a `title` and an `aria-label`.
