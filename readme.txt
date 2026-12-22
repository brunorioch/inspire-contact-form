=== INSPIRE Contact Form ===
Contributors: inspiredm
Tags: contact form, email, honeypot, turnstile
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPLv2 or later

One simple, secure contact form, built from a settings page.

== What it does ==

* One form per site. Add, reorder and remove fields: short text, email, phone,
  long text, dropdown, choose one, tick box.
* Place it with the "Contact Form" block or [inspire_contact_form].
* Emails each message to you and keeps a copy under Contact Form > Messages,
  deleted automatically after 30, 90, 180 or 365 days.
* Works without JavaScript, and with page caching.
* Optional consent tick box, auto-reply and Cloudflare Turnstile.
* "Ask about this" links: add ?about=ID (any published page, post or product)
  to the contact page's address and the form names that item.

== Security ==

* Honeypot, minimum-time check, signed single-use form codes and nonces.
* Rate limits: 5 messages per visitor per 10 minutes, 60 per hour for the site
  (filters: icf_limit_per_visitor, icf_limit_per_site).
* Visitors' IP addresses are never stored.
* Messages are visible to administrators only.
* Turnstile keys can live in wp-config.php instead of the database:
  define( 'ICF_TURNSTILE_SITE_KEY', '...' );
  define( 'ICF_TURNSTILE_SECRET_KEY', '...' );
* No file uploads, by design.

== Uninstalling ==

Deleting the plugin also deletes its settings and every saved message.

== Changelog ==

= 1.0.1 =
* Security: the "Reply by email" button and email links can no longer carry extra recipients or text hidden in a sender's address.
* Auto-reply: name+anything@ addresses count as one mailbox for the once-a-day limit.
* Finished rate-limit counters are all cleared each day, however many there are.
* A message is no longer dropped if the database can't record its form code.

= 1.0.0 =
* First release.
