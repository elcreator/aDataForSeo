# Permissions

The migration adds three permissions (role 1
holds all of them):

| Permission | Allows |
|---|---|
| `adataforseo` | open the module, read reports and cached data |
| `adataforseo_spend` | start or approve work that costs money, within the budgets |
| `adataforseo_manage` | keys, budgets, schedules, project settings |

Applying a fix additionally needs what the CMS needs for that change, checked at
the moment of the click: `save_document` and access to the document for sSeo
fields, `new_document` for drafts, the sSeo module permission for redirects.
