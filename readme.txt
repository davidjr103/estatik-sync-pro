=== Estatik SyncPro ===
Contributors: zutechsllc
Tags: estatik, mls, sync
Requires at least: 6.0
Tested up to: 6.8
Stable tag: 1.1.8
License: GPLv2 or later

Estatik SyncPro adds MLS sync audit timestamps for Estatik property imports.




= 1.1.8 =
* Adds a Settings > Estatik SyncPro page.
* Adds an off-by-default debug logging toggle with a dedicated wp-content/estatik-syncpro-debug.log file.
* Adds optional HTTP request/response diagnostics for relevant Estatik image imports, with sensitive URL parameters and headers redacted.
* Adds admin actions to download or clear the debug log.

= 1.1.6 =
* Adds a production-safe HTTP header fix for Estatik image imports when WordPress re-fetches same-site uploaded images.
* Sends a browser-like User-Agent and site Referer only for image URLs under this site's uploads directory and only during Estatik/SyncPro import contexts.
* Resolves 403 Forbidden failures caused by server/WAF/hotlink protection blocking headerless server-to-self image requests.

= 1.1.5 =
* Exposes the hidden MLS Update date base field for Member/Agent field mapping.
* Allows Member ModificationTimestamp to be mapped cleanly for automatic agent imports.
* Keeps Estatik core untouched while unblocking save-time validation for Member automatic jobs once mapped.

= 1.1.4 =
* Frontend Last checked field now uses the MLS last checked timestamp only.
* Hides naturally when no last checked timestamp exists.
* Adds live browser-side relative time updates so the value stays accurate after page load.


= 1.1.2 =
* Added per-property actualizer diagnostics for recent checks, matched actions, schedule IDs, and saved Estatik delete/unpublish rules.
* Added remote StandardStatus capture when Estatik records a matched action, plus republish warning tracking after unpublish events.

= 1.1.1 =
* Frontend audit display field now prefers the actual last synced timestamp, falling back to last checked when needed.
* Relative time output no longer uses "just now" and instead starts at one minute for clearer public display.

* Added Reconciliation Queue v1 candidate prioritization for Estatik actualizer runs.
* Prioritizes never-checked and stalest MLS-managed properties first without overriding Estatik core execution.
* Added queue preview to the MLS Sync Audit meta box.
