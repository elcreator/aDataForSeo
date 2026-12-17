# sSeo, sLang, sMultisite

With [sSeo](https://github.com/Seiger/sSeo) installed, fixes write through
`sSeo::updateSeoFields()` (changed fields only) and its redirect table; every
change keeps the previous value and can be undone while the field still holds
what was written. Without sSeo the same findings are shown as instructions.
Redirects need "Enable redirects" in sSeo's settings. sLang languages are respected.

Documents with "Searchable" unticked (an account, a thank-you page) are left out of
the findings about search; broken links on them are still reported. sSeo's settings are
followed too: its pagination parameter, the parameters it does not index, and the
protocol and www form it redirects to.

For a link that redirects or leads nowhere, the plugin reads the site's own pages (free, a few
seconds a minute after an audit) and names the page that holds the link. This needs the CMS
scheduler (cron) and a server that can open its own site.

## Several domains (sMultisite)

With [sMultisite](https://github.com/Seiger/sMultisite) installed, the module
works on one domain at a time: choose it at the top of the page. Each active
domain has its own country, languages, competitors, budget, schedule, findings
and rankings. A new one starts with the way of paying, the limits and the mode of
the main site and with the country its address suggests; **the monthly limit applies
to each domain separately**. Domains are added, renamed and switched off in
sMultisite; scheduled checks of a switched-off domain stop.

Pages, the sitemap, sSeo fields and redirects are those of the chosen domain, and
drafts are created inside its own branch of the document tree. After installing
sMultisite on a site that already has findings, run the checks again: the earlier
ones covered all documents as one site.

## See it in action

[![One-click title fix through sSeo](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/26-sseo-apply-title-fix.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/26-sseo-apply-title-fix.mp4)

[!["Use this" under sSeo fields on the document form](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/29-sseo-use-this-on-document.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/29-sseo-use-this-on-document.mp4)

On the document form, the page's search, its demand, Google's top 10 and the
open findings are shown in a "Search" block. With an sSeo that has the
`sSeoFieldsRender` event ([Seiger/sSeo#19](https://github.com/Seiger/sSeo/pull/19)),
the block sits under sSeo's own title and description in every language tab.
**Use this** fills a suggested value into the field (with AI suggestions on,
also **Suggest with AI**). Saving the document stores it, books it in the
module's history like Apply does, so it can be undone, and closes the finding.
