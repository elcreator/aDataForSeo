# MCP

With [eMCP](https://github.com/evolution-cms/emcp) installed, agents get
`adataforseo.coverage`, `.audit`, `.matrix`, `.serp`, `.rankings` and `.estimate`,
plus `.apply_fix`, `.create_draft` and `.undo_change` behind eMCP's write gate and
`.start_job` behind its spend gate, with exactly the permissions of the token's manager: without
`adataforseo` the tools are not listed, and `.start_job` needs `adataforseo_spend`.
Fix previews
accept the same `fields` and `new_url` overrides as applying; estimates and job
starts accept the same `options`. Drafts remain unpublished, undo refuses later
edits, and jobs still obey budgets and the module's approval gate. Undo can delete
drafts, so it also requires eMCP's destructive tools setting and scope.

**Spending.** `adataforseo.start_job` buys DataForSEO requests and only collects reports. It needs `security.enable_spend_tools` of eMCP (**Allow tools that spend money**, off by default) and the `mcp:spend` scope, which no older token has: turn it on and issue a new token. Write tools and `mcp:write` are not needed, so an agent that monitors SEO can be kept from changing the site. An eMCP without `SpendsMoney` asks for write tools and `mcp:write` instead.

With sMultisite every tool takes `site`, the key or domain of a site; without it
the main site is meant.

The [`adataforseo` skill](../skills/adataforseo/SKILL.md) guides agents through
findings, fix previews, draft pages, job estimates and undo. Install it as a
Claude Code plugin from the eMCP marketplace:

```bash
claude plugin marketplace add evolution-cms/evo-mcp
claude plugin install adataforseo@evolution-cms
```
