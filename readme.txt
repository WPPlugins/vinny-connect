=== Vinny Connect ===
Contributors: justwhat
Tags: seo, accessibility, alt text, meta description, llms.txt
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.7.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Applies the fixes you approve in Vinny to WordPress: titles, descriptions, alt text, schema, llms.txt and more. Needs Vinny Pro or Agency.

== Description ==

**This is the companion plugin for Vinny, and needs a Vinny account on the Pro or Agency plan.** On its own it does nothing: it has no scanner and no settings beyond the connection.

Vinny (https://vinny.justwhat.net) scans your site for accessibility, SEO and security problems. Its agent writes exact fixes for page titles, meta descriptions, image alt text, social previews, main headings, link labels and structured data. You review, edit and approve them in Vinny; this plugin applies the approved ones to WordPress, and undoes any of them when you ask. It doesn't scan your site itself: the scans happen in Vinny.

* Titles and descriptions go into Yoast SEO, Rank Math or SEOPress when one is active, otherwise into this plugin's own fields, which it outputs on the page.
* Alt text goes on the image in the Media Library and on the image tags in the page's content (WordPress keeps a revision).
* Social share titles and descriptions go into your SEO plugin's social fields, or this plugin outputs og: and twitter: tags itself.
* Structured data (schema.org JSON-LD for your business) is output on your home page, re-encoded so nothing in it can break the page.
* Files for AI assistants: an llms.txt index and an llms-full.txt (Markdown) you approve in Vinny are written to your site's root folder, where AI assistants look for them. It only ever replaces or removes files it wrote itself; if your site already has one, Vinny tells you instead.
* Main headings and link labels are fixed in the page content (WordPress keeps a revision) and, for icon-only menu links, through the menu's own attributes.
* Agility A/B testing: turn on the Agility script from your site's Agility page in Vinny and this plugin adds it as the first thing in every page's <head>, so tests apply before the page shows. Only your site's Agility key is stored; the script always loads from Vinny. Turning it off in Vinny removes it.
* Nothing changes until you approve it in Vinny.
* Dry run: before approving, Vinny can ask the site exactly which fields each change would touch, what they hold now and what they'll hold after. Nothing is written.
* Optional approval in WordPress: changes approved in Vinny wait under Settings → Vinny Connect, with a dry run of each, until an administrator approves or declines them there.
* Progress notices across wp-admin, a status panel, a Site Health check, and a log of everything it did (with an Errors view, CSV download and Clear).

== Frequently Asked Questions ==

= Do I need a Vinny account? =

Yes. Vinny Connect only applies changes approved in Vinny. Writing and applying fixes comes with the Pro and Agency plans; scans and the fix plan work on any plan, and without this plugin.

= Is there a license key? =

No. In Vinny, open your site's Fix plan and make a connect key, then paste it under Settings → Vinny Connect. Vinny checks the key is really on this site before it connects. The key only links this site to your Vinny account; a new key replaces the old one.

= What does it change? =

Only what you approve in Vinny, one change at a time, and each can be undone from Vinny. Before you approve, a dry run shows exactly which fields a change would touch. You can also require an administrator's approval inside WordPress.

= Does it work with my SEO plugin? =

Titles, descriptions and social previews go into Yoast SEO, Rank Math or SEOPress when one is active; otherwise this plugin outputs them itself. All in One SEO's fields can't be written yet, so Vinny shows those changes for you to copy in.

== External services ==

This plugin connects to Vinny (https://vinny.justwhat.net), run by JustWhat. When you connect, and every 5 minutes after, it sends your site address, WordPress, PHP and plugin versions and which SEO plugin is active, and receives the changes you approved. It reports each result, with the value it replaced so the change can be undone. When Agility A/B testing is on, every public page loads the Agility script from https://vinny.justwhat.net/x/<your site key>.js in visitors' browsers; it shows each visitor their version of a test and sends anonymous test events (a random visitor id, the version seen, new or returning, device type, traffic source, country, the page address, and goals reached with any revenue) to Vinny. Your Agility settings in Vinny decide whether it waits for cookie consent or uses no cookies. Vinny's servers also call this site's /wp-json/vinny-connect/v1/ endpoints to confirm the connection, to ask for an immediate sync and to ask for a dry run of changes (which writes nothing); all of them refuse anything not signed with your key. Terms: https://vinny.justwhat.net/legal/terms/ Privacy: https://vinny.justwhat.net/legal/privacy/

== Installation ==

1. Upload and activate the plugin.
2. In Vinny (Pro or Agency plan), open your site's Fix plan and make a connect key.
3. Paste it under Settings → Vinny Connect and choose Connect.

== Changelog ==

= 1.7.0 =
* Agility A/B testing: Vinny can add your site's Agility script to every page's <head> (first, so tests don't flicker), and remove it again. Only the site key is stored; the script always loads from Vinny. Shown in the status panel, previewed in dry runs and undoable like any change.

= 1.6.2 =
* Undo uses only the copy this site kept when it made the change. Page content no longer leaves your site, and Vinny can't supply what an undo restores. Changes made by older versions that edited page content are undone from the page's revisions instead.
* Tested with WordPress 7.2.

= 1.6.1 =
* llms.txt and llms-full.txt are written as real files in your site's root folder (as robots.txt is), so they work with any permalink setting and load without WordPress. Vinny Connect only replaces or removes files it wrote itself.
* Readme: what Vinny Connect needs (a Vinny account on the Pro or Agency plan and a connect key) and answers to common questions.

= 1.6.0 =
* llms.txt and llms-full.txt: when Vinny writes recommended files for AI assistants and you approve them, this plugin writes them to your site's root folder. It never touches an llms.txt it didn't write. Dry run shows the file, and undo puts back the previous version (or removes it).

= 1.5.0 =
* FAQ entries: Vinny can add a question and answer to a page (for example to correct something AI assistants get wrong about you). They show in a "Frequently asked questions" section after the page's content, with matching FAQ structured data, and undoing one removes just that entry.

= 1.4.0 =
* Dry run: Vinny can preview exactly what each change would do on your site before you approve it. Changes to the same page preview in order.
* Optional approval in WordPress, with a dry run of each waiting change; approve, approve all or decline. Undos wait too.
* Notices in wp-admin after changes are applied, when changes wait for approval and when Vinny can't be reached.
* Status panel, Site Health check, and a fuller log (200 entries, errors view, CSV download, clear).
* Results that couldn't be sent to Vinny are kept and sent with the next check.

= 1.3.0 =
* Main headings: a page with none gets its first sub-heading promoted; extra main headings in the content become sub-headings.
* Labels for links with no text (icon links): on the link in the page content, on Social Icon blocks and on icon-only menu items.
* Undo for content changes restores the page exactly, and refuses if the page was edited since.

= 1.2.0 =
* Updates itself: new versions from Vinny appear on the Plugins screen, with automatic updates if you switch them on.

= 1.1.0 =
* Social share previews (og:title, og:description) and home page structured data, both undoable.

= 1.0.0 =
* First release: titles, meta descriptions and image alt text, applied and undone.
