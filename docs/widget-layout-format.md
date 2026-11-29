# Widget layout format (`ghostnode-widget-layout`, version 1)

Shared between the GhostNode website dashboard (`dashboard.php` / `widgets.php`) and the VRC Nexus app home
(`apps/vrc-nexus/renderer/js/nexus-home.js`). The **same file lives in both repositories**
(`ghostenode/docs/widget-layout-format.md`, `vrc_nexus/docs/widget-layout-format.md`) – change both together.

The file describes **only the arrangement**: which widgets, in which order, how wide, hidden or not.
It never contains personal data – no widget settings, texts, notes, links, titles, account or server ids, dates.

```json
{
  "format": "ghostnode-widget-layout",
  "version": 1,
  "columns": 4,
  "page": "home",
  "items": [
    { "id": "clock",   "size": "s",  "hidden": false },
    { "id": "friends", "size": "m",  "hidden": false },
    { "id": "app:chat","size": "m",  "hidden": false },
    { "id": "web:weather", "size": "s", "hidden": true }
  ]
}
```

## Fields (strict – anything else is rejected)

| key | type | rule |
|---|---|---|
| `format` | string | exactly `ghostnode-widget-layout` |
| `version` | integer | exactly `1` |
| `columns` | integer | exactly `4` (the 4-column masonry grid; 2 columns narrow, 1 on phones is done by the renderer) |
| `page` | string, optional | `^[a-z0-9][a-z0-9:_-]{0,39}$`, informational (e.g. `home`, `home:media`, `dashboard`) |
| `items` | array | 0 – 60 entries, order = display order |
| `items[].id` | string | `^(?:(?:web|app):)?[a-z][a-z0-9_-]{0,31}$`, unique within the file |
| `items[].size` | string | `s` (1 column) · `m` (2, default) · `l` (3) · `xl` (4, full width) – same as the CSS classes `sz-s|m|l|xl` |
| `items[].hidden` | boolean, optional | default `false` |

Other limits: the whole file ≤ 16 KB, UTF-8 JSON, no unknown keys at any level, no duplicate ids.
A file that breaks any rule is rejected as a whole (no partial import).

## Widget ids

Shared ids name the same idea on both sides. Each side maps them to its own widget:

| shared id | website widget (`widgets/<type>`) | app home widget |
|---|---|---|
| `clock` | `clock` | `clock` |
| `notes` | `notes` | `notes` |
| `market` | `market` | `market` |
| `links` | `quicklinks` | `links` |
| `friends` | `vrchat` | `friends` |
| `events` | `calendar` | `events` |
| `notifs` | `notify` | `notifs` |
| `today` | `today` | `today` |
| `news` | `feed` | `pulse` |

Widgets that exist only on one side use a prefix: `web:<type>` (website) or `app:<key>` (app).
On import, ids the target does not know (or that are not available there, e.g. PC-only widgets on Android) are skipped and
counted; sizes are clamped to what the target widget supports. Importing never copies widget settings or content –
the target creates fresh widgets with default settings.
A widget type that appears twice on one side (e.g. two RSS widgets on the website) is exported once; the app has no
“hidden” widgets (a widget is on a home tab or not), so app exports always write `hidden: false` and hidden items are skipped on app import.
App exports describe one home tab (`page: "home:<tab>"`), an app import replaces the current tab.

## Who reads/writes it

- Website: `widgets.php?act=layout_export` (GET, logged in) and `act=layout_import` (POST, logged in, CSRF);
  import builds the user's own dashboard (“Mein Dashboard”) from the file. Code: `inc/core/widgetlayout.php`.
- App: home → ✏️ Anpassen → “⇄ Layout exportieren / importieren”. Code: `renderer/js/nexus-widgetlayout.js`
  (pure functions, also used by the tests).
- Tests: website `tools/tests/design94_test.php`, app `tests/design94.test.js` – both check the same example files.
