=== StageBridge ===
Contributors: emunot
Tags: staging, clone, backup, rollback, deployment
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.6.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Free staging site on your own server. Review every change, pull it into live and undo it. Works on shared hosting. No SSH, no account.

== Description ==

StageBridge makes a staging site for WordPress. This is a private copy of your site where you can test plugin updates, a new design or new content without touching the live site. When you are happy with the changes, you pull them into live. Other tools call this "push staging to live", and in StageBridge it is free.

* **Free from start to finish.** You can create staging, pull changes into live, undo them and make full backups in this free plugin. Nothing is locked.
* **You see every change first.** Before anything is written, StageBridge lists every addition, change, deletion and conflict. You tick what goes.
* **Every pull can be undone.** This includes plugin and theme updates.
* **Nothing leaves your server.** There is no account, no cloud and no outside service. Staging lives next to your live site.
* **Made for shared hosting.** You do not need SSH or the command line. It works inside a 30 second time limit and 128 MB of memory.
* **Safe by default.** Payments, email and outside connections are switched off on staging, so it can never act as your live site.

StageBridge supports Elementor, Polylang, Contact Form 7, WPForms, ACF, The Events Calendar, WPCode and Content Control. It is also tested with WooCommerce, Yoast SEO, Rank Math and Astra.

Please read the full user guide at [emunot.com/stagebridge](https://emunot.com/stagebridge/).

= Staging on your own server =

* You can create a staging site in a subfolder, or on a subdomain that points at the same server.
* StageBridge chooses the staging database for you. It uses a separate database when your hosting allows it. Otherwise it uses the same database with its own table prefix. You usually do not have to type any database details.
* Before anything is created, StageBridge checks the server, the folder, the database and the free disk space.
* Staging is kept private and quiet. Search engines are asked not to index it. Email is suppressed or sent to one address. Requests to payment services, Google account services and analytics services that go through WordPress are blocked, and the WooCommerce checkout offers no payment method.
* Cron does not run by itself on staging unless you allow cache testing there.
* You can protect staging with a password. It keeps visitors away from its pages, but not from files whose address they know.
* The question "What does the staging site block, and what can still get through?" below lists exactly what is covered.
* Staging gets its own salts, keys and protected storage. Your live wp-config.php is never copied.

= Push and pull with a review =

* Pull copies changes from staging into live. Push copies changes from live to staging.
* You choose what moves. This can be content (posts, pages, custom post types, terms and menus), media library records, selected settings and files (uploads, plugins and themes).
* The review lists additions, modifications, merges, deletions, conflicts and items that only exist on the destination. It also shows compatibility notes.
* Changes made on both sites are never overwritten silently. You choose to keep the source, keep the destination or skip.
* Something is only deleted on the destination when it existed at the last sync, is gone on the source and was not changed on the destination. Items that only exist on the destination are always kept.
* StageBridge translates numeric IDs, so links, featured images, menus and block references keep pointing at the right items.

= Recovery =

* Every deployment opens a checkpoint that holds what it changed or deleted.
* You can roll back a whole deployment or chosen items, including deleted items. Newer work is never overwritten without asking.
* A full backup is a private copy on your server of the database, uploads, plugins, themes and must use plugins. It does not hold WordPress itself, wp-config.php, the main .htaccess file or other folders in wp-content, such as translations and fonts. You can make, restore, download or delete one under History, Full backups.
* A full restore first makes a backup of the parts being restored as they are now, so you can undo the restore itself. It never rolls back StageBridge's own settings, the site address, or which plugins and theme are active. Nothing is switched on or off. Uploads and plugins added since the backup are kept.
* Your own account stays as it is now after a full restore. Other users come back as they were in the backup, with their passwords and roles. They keep their logins unless the backup brings back a different password for them or does not hold their account. This happens, for example, when their password changed or their account was created after the backup.
* Full backups are not available on multisite networks.
* Retention settings decide how long checkpoints and restore points are kept.

= Elementor =

Pages, templates and the global kit of the free Elementor plugin move with their designs. After a deployment, StageBridge clears the CSS that Elementor generated, so that it is built again. Elementor Pro data is listed in the review and left as it is.

= Built for shared hosting =

StageBridge works in short browser requests. Each request stays inside a time and memory budget below the limits of the server and stores where it stopped. On a host with a 30 second limit, for example, this is 20 seconds. You do not need shell access, SSH or command line tools.

Please keep the StageBridge screen open while a job runs. Closing it pauses the job, and opening the screen again resumes it.

= Looking for changes in the background =

* While someone has opened StageBridge Home in the last 7 days, a WP-Cron job named `stagebridge_background_check` runs on your live site every 5 minutes. It asks the staging site on the same server when it last changed, and reads the same from live. It prepares the pull check only if one of them has changed, so that Home shows it straight away.
* It only looks. It never approves, resolves or applies anything, and it never runs while a pull, push, update or rollback is open.
* It runs as the system, with no one logged in.
* It only talks to the staging site on the same server and contacts no outside service.
* You can turn it off under StageBridge, Settings, "Check for changes in the background". It is removed from the schedule when you turn it off, when you deactivate or delete the plugin, or when no staging site is left.

= What StageBridge never does =

* It never copies wp-config.php (with its salts, keys and database credentials) or the secrets in StageBridge's own storage. Plugin settings that look like secrets are left unticked unless you select them yourself in the review.
* It never overwrites WordPress core files.
* It never writes to tables of other plugins unless it understands them.
* It never overwrites tables that hold live data, such as orders and form entries. A plugin or theme moves with its settings and whether it is switched on, so you do not have to repeat on live the setup you did on staging.
* It never sends your data to an outside service. The only requests StageBridge makes go between your live site and your staging site, on the same server.

= StageBridge Pro =

StageBridge Pro is a separate, paid add-on. Everything described above is in this free plugin. The free plugin has no locked features, no trial and no licence checks, and it keeps working on its own.

Pro adds three things.

* Premium plugin and theme updates on staging. Staging lists the updates your live site is offered through its own licences, and live downloads them. You can then test a new version on staging before it reaches live. Staging never contacts the plugin's maker.
* A copy of the whole old folder, kept on live, before any plugin or theme on staging is updated or replaced. Undo puts the folder back.
* Elementor Pro Theme Builder templates in pulls and pushes. This covers headers, footers, single and archive templates, popups and loop items, with their display conditions. Undo puts them back.

== Installation ==

1. Install StageBridge from the Plugins screen, or upload the stagebridge folder to wp-content/plugins.
2. Activate it.
3. Open StageBridge in the admin menu and create a staging site.

The [StageBridge user guide](https://emunot.com/stagebridge/) walks through every screen, setting and message.

Only administrators who have both the manage_options and the unfiltered_html capabilities can use StageBridge. On a multisite network that means super administrators.

== Frequently Asked Questions ==

= How do I make a staging site for WordPress? =

Install StageBridge, open StageBridge in the admin menu and choose to create a staging site. StageBridge checks your server first, then copies your site into a subfolder or onto a subdomain of the same server. You do not need to create a database by hand in the usual case.

= Is pushing staging to live really free? =

Yes. StageBridge calls it a pull: you pull your staging changes into live. It is part of this free plugin, together with the review, Undo and full backups. There is no limit on how often you use it.

= Can I test plugin and theme updates before they reach my live site? =

Yes. Update on staging, check that the site still works, then pull the update into live. If something is wrong after the pull, undo it from History. Updates for paid plugins that need a licence on staging are the one case that needs StageBridge Pro.

= Does it work on cheap shared hosting? =

Yes, it was built for it. StageBridge needs PHP 7.4 or newer, WordPress 6.5 or newer, enough disk space for a copy of the site, and permission for WordPress to write files. It needs no SSH. Staging is made on the same hosting account as the live site.

= Does StageBridge send any data to an outside service? =

No. Staging sites live on the same server and every copy happens there. The only requests StageBridge makes go between your live site and your staging site, for example to hand a write to staging's WordPress or to check after a pull that changed pages still load their styles and scripts. If your site sits behind a service such as Cloudflare, those requests to your own address may pass through it.

= Which plugins does StageBridge disconnect on staging? =

When staging is created, and again before each pull, push or update, StageBridge disconnects plugins that link your site to an outside service, on the staging copy only. For most of them it deletes the stored connection on staging. For a few that keep the connection inside their ordinary settings, staging keeps its own copy instead. The plugins stay installed and switched on, live is never touched, and these settings never move between staging and live. This covers Site Kit by Google, WildApricot Press, WooPayments, Stripe, PayPal Payments, Square, WP Mail SMTP, FluentSMTP, Post SMTP, Jetpack, MonsterInsights, ExactMetrics, the Rank Math account connection, Akismet, Mailchimp for WooCommerce, MC4WP, HubSpot, Klaviyo, Facebook for WooCommerce, Google for WooCommerce and UpdraftPlus remote storage. To use one of them on staging, connect it again there with test credentials.

= Does StageBridge change anything on staging by itself? =

Yes, StageBridge keeps its own parts of the staging site up to date. After you update StageBridge on live, the first admin page you open refreshes StageBridge's own folder on staging, its small safety plugin there and its rules in staging's .htaccess, so both sites run the same version. Extension plugins that register themselves for staging are copied there at the same time. Nothing else on staging changes.

= What does the staging site block, and what can still get through? =

A small must use plugin on the staging site does this. It only works through WordPress, so it covers requests made with the WordPress HTTP API and the hooks WordPress and WooCommerce provide. It saves no setting, so nothing it does is carried to live by a pull.

Blocked, for every request method including plain reads:

* Payment services: Stripe (api.stripe.com, connect.stripe.com, files.stripe.com), PayPal (api.paypal.com, api-m.paypal.com, api-3t.paypal.com, ipnpb.paypal.com, svcs.paypal.com, payflowpro.paypal.com and the notification check at www.paypal.com/cgi-bin/webscr), Square, Mollie, Braintree, Authorize.net, Checkout.com, Adyen, Klarna, Razorpay, Paystack, Flutterwave, Amazon Pay, Apple Pay merchant validation, Paddle, Lemon Squeezy, GoCardless, Recurly and Chargebee. WooPayments is blocked by its routes on public-api.wordpress.com, not by the whole host, so Jetpack keeps working. Sandbox hosts are not blocked, so you can test a gateway in its sandbox.
* Hosts that act as your site's Google account: sitekit.withgoogle.com, the Search Console, Analytics, Tag Manager, AdSense, PageSpeed, Web Content Publisher and People APIs on googleapis.com, oauth2.googleapis.com and accounts.google.com. Fonts, maps and the other Google hosts are not blocked. StageBridge also disconnects Site Kit on staging, so it cannot act as your live site. Because accounts.google.com and oauth2.googleapis.com are blocked, "Sign in with Google" plugins and other Google account features will not work on staging.
* Analytics services, such as Google Analytics, Google Tag Manager, Meta Pixel, Hotjar, Plausible, Segment, Mixpanel, LinkedIn, X, TikTok, Bing, Clarity and WordPress.com stats.
* Every other request that sends data to a different site, such as a webhook, unless it goes to staging itself, to a host you allowed, to the live routes StageBridge needs, or is a WordPress update check.
* Script tags that WordPress prints for analytics and for payment services, such as Stripe.js, the PayPal SDK, Square, Mollie, Braintree, Klarna, Razorpay, Paystack, Amazon Pay and Checkout.com.
* WooCommerce checkout and the pay for order page show no payment method, with the note "Payments are switched off on this staging site." The WooCommerce screens in the dashboard still list your gateways and their settings. WooCommerce webhooks are not delivered.
* Email is held, or sent to the one address you chose, with "[Staging]" and the original recipients in the subject.
* Scheduled tasks do not run by themselves, unless you switch on Allow cache testing on staging in Settings. You can run the due ones once with Run due tasks now on the staging site. WordPress's automatic updates are off either way.

Not blocked:

* Code that does not use the WordPress HTTP API. A payment, analytics, Google or mail library that opens its own connection, for example with curl or a bundled HTTP client, is out of reach of WordPress. Site Kit's Google API calls are made this way, which is why StageBridge disconnects Site Kit instead of relying on the block.
* A script or tag written straight into a page, a theme file or a text widget, and scripts that load other scripts in the browser. Only the scripts WordPress prints itself are dropped.
* Email sent by a plugin that does not use wp_mail, such as one with its own mail library.
* Reading from other sites, such as updates, fonts, maps and embeds.
* A payment service not listed above.

If a plugin on staging connects to a service that is not covered, switch that plugin off on staging or set its test mode before you test.

= What does my host need? =

PHP 7.4 or newer, WordPress 6.5 or newer, enough disk space for a copy of the site, and permission for WordPress to write files directly. StageBridge is built to work with a 30 second time limit and a 128 MB memory limit. It needs no shell commands and no SSH.

= What happens if I close the browser while a job runs? =

The job pauses. Open the StageBridge screen again and the job continues where it stopped. Every step is safe to repeat, so nothing is applied twice. Two things run on their own: a daily clean up of StageBridge's own old data, and the background check. Every 5 minutes, and only if someone opened StageBridge Home in the last 7 days, WP-Cron asks whether staging or live changed and prepares the pull check. The background check only plans. It never approves, resolves or applies anything. You can switch it off in Settings.

= Can a pull delete things on live? =

Only confirmed deletions: an item that existed at the last sync, was deleted on staging and was not changed on live since. Each one is listed in the review before you approve, a recovery copy is kept first, and the checkpoint can restore it. If the item was changed on live, or is a post with comments on live, it is shown as a conflict instead and nothing is deleted unless you choose it.

= Does StageBridge activate or deactivate plugins? =

Yes, as part of a pull or push you approve. A plugin switched on at the source is switched on at the destination, one switched off there is switched off, and the active theme follows. Each change is shown on the plugin's or theme's row in the review and can be unticked. On a pull into live, switching a plugin off starts unticked, so nothing is switched off on live unless you tick it. Undo switches it back. StageBridge itself is never switched on or off.

= Are plugin settings and tables copied? =

Staging notes which settings and tables each plugin creates. A plugin new to the destination arrives with its settings and its tables. If one of those tables holds settings that look like keys, passwords, tokens or licences, those are left out, so enter them on the destination yourself. A plugin the destination already has gets the settings that changed only at the source, settings changed on both sites are shown as a choice, its database version number stays on each site, and its tables are left alone because they may hold orders, form entries and other live records. Settings that look like keys, passwords or licences are listed unticked. A theme's header image stays as each site has it, so a header image changed on staging is not carried over. Menu locations travel with their menus, for each theme.

= Which user accounts are copied? =

User accounts are not synchronized by push or pull. A new staging site starts as a copy of the live database, so it has the same accounts at that moment.

= Does it work with page builders? =

The free Elementor plugin is supported for page designs, templates and the global kit. Data of Elementor Pro and other builders is left untouched and listed in the review.

= Is there a paid version? =

The free plugin is complete. Nothing in it is locked, there is no trial, and it has no licence checks. StageBridge Pro is a separate, paid add-on for premium plugin and theme updates on staging, Undo of updates made on staging, and Elementor Pro Theme Builder templates. The StageBridge Pro part of the description says more. Please send questions about Pro to support@emunot.com, because the support forum here is for the free plugin only.

= Does it work with multilingual sites? =

Sites with Polylang work. Posts, pages, categories, tags, menus and the front page settings are compared in every language, whatever language is chosen in the admin. A post, page, category or tag that a pull or push creates or changes keeps its language and its translation links, and Undo puts them back as they were, apart from the cases under known limits. Polylang's synchronization is paused while StageBridge writes, so a pull or push does not change the date or other fields of a translation it did not choose. Polylang Pro's synchronized posts are the exception. Images and other media keep their language and translation links too. WPML is not supported yet.

= What are the known limits? =

* StageBridge works one direction at a time on the same server. It does not pair sites on different servers, merge changes made on both sites, or copy user accounts.
* Multisite networks are not supported, apart from safety checks.
* Polylang Pro's synchronized posts feature is not paused while StageBridge writes.
* Undo of a pull or push that removed the first category of a translation group, or that brought back translated posts from the trash, can leave those translations unlinked. Nothing is lost, and the next pull links them again or you relink them in Polylang.
* Undo puts a post back in the trash with its original trash date. WordPress empties posts from the trash once they have been there for its set period, so a post that was already in the trash for a long time can be emptied soon after, as it would have been without the pull.
* When a picture was deleted and uploaded again under the same name, a pull or push can leave the old one in the trash, because Undo needs it. If you then delete the new picture, its file stays reachable at its address until the old one leaves the trash. That is when the undo period is over and WordPress has emptied its trash, about a month with the normal settings. To remove the file at once, open wp-admin/upload.php?mode=list&attachment-filter=trash on that site and delete the old picture permanently.
* A pull, push or Undo keeps a category or tag that a post, child category or menu link on the receiving site still uses. The result says what uses it. An Undo then ends as partly done.
* Data of Elementor Pro and other page builders is left untouched and listed in the review.
* StageBridge's own screens make one staging site. An add-on can make more, and a live site can have at most 5 of them on the same server. Each one is paired with live on its own: staging sites never sync with each other, and only one pull, push or Undo runs on live at a time, whichever staging site it belongs to.
* Reconnect staging needs a Unix-style folder path. Windows drive paths are not supported.
* Contact Form 7 and WPForms forms, ACF field groups, the ACF values of posts, pages and products, and events of The Events Calendar with their venues and organizers are copied. Form entries stay on each site. Not copied yet are ACF values of categories, users, comments, media and options pages, repeating events, events of Events Manager and Modern Events Calendar, and content that other plugins keep in their own fields.
* Limits that members plugins set on a page, post or product, or on a category or a page above it, are not copied. The pull review names the item and leaves it unticked when Members, Ultimate Member, Restrict Content, User Access Manager, Simple Membership or Paid Memberships Pro limits it on staging and not on live. Its Elementor design, ACF values and SEO texts stay behind with it. Of other members plugins it says nothing, so check those on live yourself. To keep a new page closed, make it private on staging before the pull, then set the limit on live and publish it there. After a push, a page limited on live only can be read on staging by anyone who has its address. The review names it. Content Control rules are copied.
* When a pull brings a members plugin that is new on live, its limits come with the page numbers of staging. A new page has another number on live, so check in that plugin which pages it limits.
* Remove staging deletes every table that starts with the staging prefix, apart from another staging site's tables and another WordPress install's (one with its own options and posts tables). A single table that another program made in the same database under a longer prefix, for example stg_app_users next to staging stg_, cannot be told apart from staging's own and is deleted too. Give other programs a prefix that does not start with the staging prefix.

= Can I go back to a full backup? =

Yes. Open History, Full backups and choose Restore next to a backup. StageBridge first makes a backup of the parts being restored as they are now, then puts back the database, uploads, plugins, themes and must use plugins from the chosen one. Its own settings, the active plugins and theme and the site address stay as they are. Your own account stays as it is now, while other users, with their passwords and roles, come back as they were in the backup. They keep their logins unless the backup brings back a different password for them or does not hold their account, for example when their password changed or their account was created after the backup. Uploads and plugins added since the backup are kept, and files added inside a plugin or theme that the backup holds are removed so it matches the backup. If a restore stops part way, the backup made just before it is listed under Full backups. A restore needs the same table prefix and a WordPress version no older than the one that made the backup. Full backups are not available on multisite networks. WordPress itself, wp-config.php, the main .htaccess file, empty folders, linked folders and other folders in wp-content, such as translations and fonts, are not in a backup, so keep the backups of your host as well. The screen lists what is not in it, and each backup names what it could not take. A backup is a copy of your site's database. Settings whose names say they hold a licence key or an access token are left out, but it can still hold other keys and passwords that plugins store there. Keep downloaded backups private.

= How long can I undo a pull or push? =

For as long as the Keep undo for (days) setting says. It is in Settings under Undo and backups, 30 days by default, from 1 to 365. After that the kept copies are removed and Undo is no longer offered. History and the review before each pull or push state the period you chose, and the Undo view of each pull or push shows the date until which it can be undone.

= What is removed when I delete the plugin? =

Deleting StageBridge from the Plugins screen removes its six database tables, its options, its daily clean up schedule and its protected storage folder in wp-content/uploads/stagebridge-private, which holds recovery copies and restore points. When another site keeps StageBridge files in that same folder, or the folder lies outside this site and StageBridge cannot tell whose it is, the folder stays, and you can delete it by hand once no site uses it. Download any restore point you want to keep first. Your content is not touched, and every staging site with its files and database stays in place. Remove each staging site you no longer need before deleting the plugin: open StageBridge, Settings, find that staging site under Staging site (Staging sites when there are several) and choose Remove next to Remove staging.

= My site moved to a new server and StageBridge cannot reach staging. =

Open Settings, Staging site, Reconnect staging. StageBridge finds the staging folder (you enter the new path if it moved), reads the staging site's wp-config.php as plain text without running it, and proves that the database holds this staging site before it saves anything: the tables, the StageBridge records of this pair and the same staging address. You see the old and the new details side by side, and the database password is never shown. Reconnect changes only where StageBridge looks for staging. The baseline, the history and Undo stay as they are. It does not change the address of staging. Reconnect waits until a running pull, push, update, undo, backup or restore has finished, and History lists each reconnect with its date. Reconnect needs a Unix-style absolute folder path that starts with a slash, such as /var/www/example.com/staging. Windows drive paths are not supported.

= I used StageBridge 1.x. What happens when I update? =

StageBridge 2.0 is a complete rewrite and starts fresh. The plugin stays active when you update and StageBridge 2.0 creates its own tables on the first request.

1.x settings, tables, jobs, backups in wp-content/uploads/stagebridge and 1.x staging sites are not carried over. StageBridge 2.0 does not read, change or delete them, and deleting StageBridge 2.0 leaves them in place too. They stay until you remove them by hand.

== Screenshots ==

1. Home shows what changed on staging and pulls it into live with one button.
2. The review lists every change before anything is copied. Untick anything you want to leave for later.
3. A pull shows its progress and carries on where it left off if the tab closes.
4. When both sites match, Home says so and lists what was pulled or pushed recently.
5. Every pull and push can be undone for as long as the Keep undo for setting says. Tick what should go back.
6. Full backups of the database, uploads, plugins and themes, kept privately on your server.
7. Settings choose what pulls and pushes copy, and whether StageBridge checks for changes in the background.
8. StageBridge follows your system's dark or light mode.

== Changelog ==

= 2.6.0 =
* Coming from 1.x: StageBridge 2.0 is a new engine. 1.x settings, backups in uploads/stagebridge and 1.x staging sites are not carried over and stay in place until removed by hand. Download any 1.x backups you want to keep before updating.
* New: a full backup when little or nothing changed since the last one takes a small part of the time.
* New: the first full backup is faster, about a third less time on a site with 20,000 posts.
* New: before a full restore, StageBridge says so when some rows may be missing from the backup, names the tables when it can, and lets you stop before anything is changed.
* Change: tables of a plugin that is new on live are copied much faster.
* Change: the pull review names a page, post or product that staging moved out of a category, or from below a page, that a members plugin limits on live, and leaves it unticked. It also names a category that leaves a limited one, and a page whose limited parent page is in the trash on staging.
* Change: when you leave out a new page, the pages below it are left out too if a limit on live reaches them through it.
* Change: a page that is closed on live only through a new page above it is left as it was when that new page could not be made.
* Change: the pull review says so when a members plugin on live limits whole categories or the pages below a page, because your choice there can open pages that are not in the list.
* Change: after an Undo, a page with a password is said to be back as a draft, and Home says that the Undo made a page again and not that somebody edited it.
* Fix: dates of the TIMESTAMP kind, which some plugins use, no longer shift when the two sites or the server use different time zones. This covers new backups, new staging sites and tables a pull or push brings.
* Fix: Undo no longer says that a setting such as the thumbnail size uses a picture.
* Fix: making a staging site no longer stops at a table with very many columns.

= 2.5.0 =
* New: a pull or push brings along the picture of a product category or brand, and Undo puts the old one back. After this update the first check asks once about each product category or brand whose picture is not the same on both sites.
* New: the review says when menu links have settings of other plugins, such as an icon or who may see the link. StageBridge does not copy those settings, so check your menus right after the pull or push.
* New: the pull review says when a page that was deleted for good on live would come back there under a new number, so you can check who may see it.
* New: the pull review names pages, posts and products that a members plugin limits on staging only, and leaves them unticked. Limits on their category or on a page above count too, and variations follow their product. StageBridge does not copy that limit, so everyone could read them on live. A push review names them the other way round.
* Change: a page or post that was deleted for good comes back under a new number, so a plugin that keeps who may see it in its own table no longer hides it. Undo now leaves such a page private until you publish it, and its result links to it. One with a password waits as a draft and keeps its password. In the review you can choose to publish it at once.
* Change: Undo asks you once, in its review, and no longer a second time.
* Change: the review says when an updated plugin or theme no longer has some of its old files. The button already counted such an update as a removal, but the list did not say why.
* Change: History opens faster when it lists many pulls and pushes. When the database does not answer about an entry, History says that it could not be read. Before, the entry could be missing, or say that its staging site was removed.
* Fix: when a pull removes the last variation in stock, the product no longer says that it is in stock.
* Fix: a page or category gets its picture also when the server stopped the pull or push right after the picture was copied.
* Fix: when two requests update the same plugin or theme on staging at the same moment and one of them stops, the other update keeps its Undo.
* Fix: a check that goes on after a stopped request no longer ends with an error because of an older file list.
* Fix: when somebody saves a post while Undo moves it to the trash, the next pull no longer writes over that text without asking.
* Fix: a full backup no longer misses rows when the server stops it and rows are deleted before it goes on.
* Fix: a full backup can read tables with several hundred columns.

= 2.4.1 =
* Security: closes a weakness on sites where an add-on lets staging update its plugins and themes through the live site. Please update soon. This free plugin on its own is not affected.
* Change: Reconnect staging now also gives both sites a new secret key, and ends plugin and theme updates of staging that are still open. Use it when such an update keeps pull and push waiting. A finished backup stays, so you can still undo the update.
* If somebody should no longer have access to staging, remove that access first, then use Reconnect staging.
* Fix: an update on staging that changed nothing no longer takes away the Undo of the update before it.

= 2.4.0 =
* New: Undo asks before it removes a page, post or picture that your site started to use since the pull, for example as the homepage, in a menu or in another page. Without your yes it stays.
* New: Undo also offers an item that a pull or push wrote but could not confirm, or that was cut off part way. It always asks first.
* New: Undo of a pull works while staging is damaged, deleted or out of reach.
* New: a category or tag that you made on both sites under the same address is one category or tag for StageBridge, so posts keep it. The same goes for the block menu WordPress makes by itself.
* New: when a page, product or category would arrive under an address that something else already has, StageBridge changes nothing and names both. Before, a copy ending in "-2" could be left behind. Pages that swap their addresses now both get the right one.
* New: a full backup, and a new staging site, name every table, link and folder they leave out, and the Full backups screen lists what is never in a backup.
* New: Home and every admin page say when a full restore is not finished, with a button to go on.
* New: when someone saves something while a full restore runs, such as an order or a comment, the result names it and a full backup keeps it for at least seven days.
* New: when the database of a staging site is gone for good, Remove staging can still delete its files.
* Change: when something stays because the site still uses it, the result says what uses it instead of calling it failed. History names each item that was left as it was.
* Change: the review names pages below a removed page that only the receiving site has, and plugin settings that hold numbers of pages or other items.
* Change: of each part of your site the newest full backup always stays, unless it gets too old.
* Change: a command that runs as root stops when the files of your site belong to another account, and says how to go on.
* Change: pull, Undo, full backups, full restores and making a staging site are faster on large sites and need fewer database queries. StageBridge loads less code for your visitors.
* Change: when the folder of staging is gone for a moment while a pull or push runs, StageBridge waits up to 15 minutes for it.
* Fix: text that you save in a new file of a plugin or theme, while a pull, push or update is still writing its files, stays. Before, it could be written over.
* Fix: what you save in the very last moment before a pull or Undo writes the same item on live stays, and the result names it.
* Fix: while a plugin is switched off, its entries and categories are left alone. Before, they could come back twice after you switched it on again.
* Fix: a menu link and the new product it opens arrive together in one push. Menu links to product attribute values are copied too.
* Fix: when Undo has to make a category, menu, menu link, post, picture or product variation again, the fields that other plugins saved on that item itself come back too, such as a category picture or a menu icon. The variation also gets its stock back. What a plugin keeps in its own tables or options, such as the SEO texts of a category, does not come back, and Undo now says so before it starts.
* Fix: a category, tag or menu whose deletion was cut off by the server is now deleted when the pull or push goes on, and Undo brings back all its fields from other plugins. Before, it could stay without some of them.
* Fix: a new product whose first save stopped halfway is finished by the next pull, with its price and stock.
* Fix: a picture that was deleted and uploaded again under the same name no longer fails at every pull.
* Fix: when another site now uses the folder of your staging site, StageBridge leaves that site alone. No pull, push or update starts there, and Remove staging and Clean up delete nothing and say how to go on.
* Fix: Remove staging also stops when the site there no longer has the staging address, because you may have made it a real site. Still, never use Remove staging for a site that you want to keep.
* Fix: a plugin that writes into its own folder at every visit no longer stops a pull or Undo, and a plugin or theme stays switched on while its folder is replaced.
* Fix: files whose names were made by old Windows programs, with letters such as "é", are backed up, copied and restored like any other.
* Fix: a menu with submenus is removed as a whole, and a menu link waits until what it opens has arrived.
* Fix: making a staging site matches every item also when someone changes live meanwhile. Before, a trashed post could be offered twice.
* Fix: full backups and Undo work again after your site moved to another folder on the server.
* Fix: with Polylang, the check of staging's pages after a pull or push opens the right address in each language.
* Security: StageBridge is stricter with the requests staging sends to other sites and with links to folders and files on the server.
* For add-on developers: module contract 1.7.0 adds the package installs service.

= 2.3.4 =
* Fix: a picture that was deleted and uploaded again under the same name keeps its file when the old one is deleted, by you or by WordPress emptying the trash. Before, the new picture could lose its file after a pull or push. This also protects pictures from earlier pulls and pushes.
* Fix: such a file also stays when WordPress empties the trash while StageBridge is switched off or deleted.
* A picture that already lost its file is not repaired by this update. The other site, live or staging, usually still has the file.

= 2.3.3 =
* Fix: a full restore changes nothing until its safety backup is complete. Before, when the database refused to save the end of that backup, the restore could go on without a way back.
* Fix: a full restore that stopped while its safety backup was made no longer blocks later backups and restores.
* Fix: a check that was cut off, or that the database did not answer, can no longer be approved. StageBridge asks you to check again. Before, a page you had left out, or a setting that looks like a key or password, could be ticked again.
* Fix: a pull or push keeps every file that a picture on the receiving site still uses. Before, a picture that was deleted on both sites and uploaded again could lose its file, and so could a picture edited in WordPress.
* Fix: a pull, push or Undo keeps both custom fields when two names differ only in capital letters or accents, such as "Color" and "color". Before, the second one could be changed or lost.
* Fix: when the database does not answer for a moment, Undo of a push still gives a page in the trash of staging its custom fields back.
* Fix: on WordPress 7.2, a pull or push copies categories, tags, menus, product attributes and Rank Math titles whose text holds an apostrophe or another character written as a code. Before, such an item could fail or be left out.
* Fix: a check no longer stops each time because a category was deleted, on a staging site made while WooCommerce was switched off.
* Fix: with Polylang, a pull or push keeps translations linked also when another plugin stored data of its own in that link.

= 2.3.2 =
* Security: StageBridge is stricter with the data it copies to staging and reads from staging. Please update soon.
* If people below administrator can write on your live site, make staging sites from before 2.3.2 again after updating. Pull what you still need from them first.
* Security: a setting that looks like a key or password is never ticked by itself. Before, it could be ticked when a check followed one that had left its plugin out.

= 2.3.1 =
* After updating, make a new full backup. Backups made by older versions can hold rounded numbers, and a restore cannot always bring back the exact ones.
* Fix: a full restore, a new staging site and the copied tables of a new plugin keep every value. Before, some numbers and yes or no settings in plugin tables could change. When a restore of an older backup finds a number it is not sure of, the result names the table.
* Fix: a full backup no longer leaves out a table when an error stops it part way.
* Fix: a full restore keeps the triggers that you or a plugin added to the database. When the server refuses to make one again, the result names it.
* Fix: when a full restore stops part way, the backups made before each try stay until seven days after a restore has finished.
* Fix: a full restore that was paused for more than 15 minutes no longer goes on by itself, unless the database was already replaced.
* Fix: a full backup that was stopped for more than an hour is ended instead of mixing old and new data. Make the backup again.
* Fix: Remove staging or Clean up that was stopped before anything was deleted no longer goes on by itself days later and deletes newer work on staging. After an hour StageBridge stops it, and you can choose it again.
* Fix: a new full backup no longer counts on an older backup file that is gone or cut short.
* Fix: a full restore keeps the rights of your files as they are, keeps files that a backup missed and names them.
* Fix: a full backup works on a site without a must use plugins folder.
* Fix: on MySQL 8, a restore, a new staging site and the copied tables of a new plugin work with tables that have CHECK rules.
* Fix: a full backup keeps every row of a table whose key counts only the first letters of a text.
* Fix: if the database does not answer for a moment during a full backup or restore, StageBridge stops and says so.
* Fix: if the database does not answer for a moment, StageBridge no longer makes a new key for its private files and no longer cleans up by the default numbers.
* Fix: on sites with a lasting object cache, such as Redis, a plugin can no longer put its settings from before a full restore back while the restore finishes.
* Fix: a date in the hour that the clock repeats in autumn no longer comes back one hour early. This works for backups made from now on.
* Fix: a pull, push or Undo keeps the text you typed in a Markdown editor.
* Fix: a pull or push no longer empties a link because the page it names was left out or is in the trash. This covers the homepage, posts page, privacy page, site icon, logo, sticky posts, default category, parent pages, featured pictures and categories. The review and the result say what was kept. A link you clear yourself is still cleared.
* Fix: Clean up after a staging site that was not finished removes only the tables made for it. A creation or removal that goes on late stops when another site is in that folder or database by now.
* Fix: Remove staging that was cut off, or that hung and went on later, no longer deletes a new site made in the same folder or database since. A request that lost its turn to another one now stops by itself.
* Fix: a copy of your live site leaves the staging site of the first site alone. StageBridge asks once when it cannot tell whether your site was copied or moved.
* Fix: Undo keeps a new theme or plugin that the site uses by now, with its settings, and undoes the rest.
* Fix: pictures that a pull moved to the trash keep their files for as long as Undo is kept. When a file is gone for good, the result says so.
* Fix: when a request stops while a pull or push removes a menu link, the next one finishes it and Undo brings the link back.
* Fix: when the database does not answer for a moment during a pull, push or Undo, for example on a busy server, StageBridge tries again or names the item it could not finish.
* Fix: when the database does not answer for a moment, a pull, push or Undo no longer replaces or removes fields and settings that were changed on the site since.
* Fix: a pull, push or Undo reads each page, category, menu and setting again right before it writes. So it keeps what someone saved while it was running, also with a lasting object cache such as Redis.
* Fix: when a pull or push brings the first Elementor design of a page, the first ACF values of a post or a new plugin setting, it keeps what someone saved in the same place meanwhile, and the result names it.
* Fix: on sites with a lasting object cache, such as Redis, a pull or push asks before it replaces a plugin setting that someone saved shortly before the check.
* Fix: Undo gives the homepage, posts page, privacy page, site icon, logo, featured pictures and child pages back also when a pull is undone for the second time.
* Fix: Undo of a removed Elementor page brings its design back the first time. An Undo you opened for review before this update keeps the old order.
* Fix: when a page that a pull or push removed was also deleted from the trash, Undo brings it back with its Elementor design, SEO texts, Astra settings and ACF values. If a page came back without them, run Undo again after this update, for as long as History offers it.
* Fix: titles, descriptions and focus keywords that an older version of Rank Math saved are copied again.
* Fix: a plugin or theme that writes a file into its own folder at the very moment a pull or Undo replaces that folder stays on live. When it wrote over one of its files in that moment, live gets its own file back, the other version is set aside and the result names it. When a file of the plugin is written over right after that moment, its copy from before is kept and named.
* Fix: a pull or push that updates or removes a plugin made of one file, such as Hello Dolly, no longer stops with "could not be prepared".
* Fix: with WooCommerce 11.3 and later, new variations and variations that are switched off are copied again.
* Fix: an update made on staging no longer stays marked as running after its staging site is removed. Full restores and the daily clean up work again.
* Security: the live database password is only sent to live's own database server.
* Security: a new staging site no longer gets copies of wp-config.php or database dumps that lie in the website folder or in wp-content, and StageBridge names the ones it found. On Apache and LiteSpeed the server refuses such files on staging, also on staging sites you have already. The form now says that the password of a staging site covers pages, not files.
* Security: the review of a pull names a folder in uploads that staging closes to visitors and live does not, such as one for paid downloads, and asks once more before its files go to live. StageBridge never copies the rule itself.
* Security: when a row of a plugin's table cannot be written, its values no longer land in the error log of your server.
* Security: other accounts on a server that does not separate its accounts can no longer read backups and Undo copies. The update closes the ones you have.
* Security: the wp-config.php of a staging site is as private as the live one, also on staging sites you have already.
* Security: a full restore makes a deleted folder again with the private permissions it had. Before, it came back open to other accounts on a server that does not separate its accounts. This works for backups made from now on.
* Security: a pull keeps the permissions your files have. If you set private permissions on a plugin, theme or uploads file and made a pull since, please check them once.

= 2.3.0 =
* New: Contact Form 7 and WPForms forms, ACF field groups, the ACF values of posts, pages and products, and events of The Events Calendar with their venues and organizers are copied. Form entries stay on each site.
* New: WPCode snippets and Content Control rules are copied. A snippet that holds what looks like a key or password starts unticked, with a note. The review warns when a plugin is switched off on the other site while the receiving site lacks some of its Content Control rules, because content could become public.
* New: on sites with Polylang, images and other media keep their language and their translation links.
* New: a pull into live, and its Undo, clears the whole page cache once. This covers LiteSpeed Cache, WP Super Cache, WP Rocket, W3 Total Cache, WP Fastest Cache, WP Optimize, SiteGround Optimizer, Hummingbird, Cache Enabler and Breeze. With another page cache plugin, the result says to clear it by hand. StageBridge cannot see a cache at your host or at a service such as Cloudflare, so clear that yourself.
* New: Allow cache testing on staging, in Settings, lets you try a cache plugin on a staging site without a password. Scheduled tasks then run there too. Run due tasks now, on any staging site, runs the due tasks once.
* New: the editor on staging says when the page you open was changed or deleted on live since the two sites last matched.
* New: after a pull or push, Home lists what was copied, kept, left unticked, waiting for a choice or failed.
* New: when live uses Elementor Pro, the Create staging form suggests an address that Elementor does not count as one more site.
* New: groundwork for add-ons that manage several staging sites of one live site. With one staging site everything works as before.
* Change: on a pull into live, switching a plugin off starts unticked, because it runs the plugin's own clean up code on live.
* Change: a pull, or an Undo, that would remove a post with comments on live asks you first.
* Change: a change that someone who edits the site makes on live also marks an open pull review as out of date, and the background check notices it, once something was changed on staging too.
* Change: full backups leave out the licence keys and access tokens of other plugins when the name of the setting says it is one. A restore keeps the ones the site has now.
* Change: settings that look like keys, passwords, tokens or licences are left out of the tables a new plugin brings along.
* Change: the database version number of a plugin that both sites have stays on each site, so the plugin's own database update is not skipped.
* Change: WordPress's automatic updates are off on staging. The review of a pull also names the .htaccess rules that only staging has, and never copies them.
* Change: StageBridge removes the item lists of cancelled checks a day after they end, and rebuilds its own tables when much of their space is empty. Settings shows how much space they use.
* Fix: a file saved on live in the moment a plugin or theme folder is replaced is no longer left out of the new folder. The replacement stops and asks you to try again.
* Fix: with The Events Calendar active, copying a draft event no longer writes the calendar settings of the other site over those of staging.
* Fix: creating staging no longer copies the tables of another WordPress install whose table prefix starts with the same letters.
* Fix: a child theme or an add-on plugin waits together with the theme or plugin it needs, when that one is held for your decision.
* Fix: Undo keeps a new product's pictures, categories and variations together with the product, which always stays. Before, Undo moved the pictures to the trash on the site it was used on. The Undo screen now says what stays.
* Fix: the Undo screen no longer says that products were edited again when nobody edited them.
* Fix: large sites need less memory, and comparing and undoing a large pull works in short steps that can be cancelled.
* Fix: a new staging site on a Windows server with IIS and URL Rewrite gets its own rewrite rules, and the address of the other site inside content is no longer shown as a conflict.

= 2.2.3 =
* Fix: a post that Undo moved to the trash, that you then restored with WordPress's Restore and later moved to the trash yourself, now keeps its categories and tags when a pull or Undo removes one of them.

= 2.2.2 =
* Fix: a pull or Undo that removes a category or tag no longer takes it off posts that exist only on live, moves live's own child categories or deletes live's own menu items that link to it. It is kept instead.
* Fix: on a site with the trash switched off, a pull that removes a post moves it to the trash with its comments, so Undo brings the comments back.
* Fix: Undo never removes a setting you saved yourself after StageBridge's own request to create it stopped part way.
* Fix: Remove staging deletes database tables only after confirming that the database still holds this staging site, and keeps a second staging site placed inside the first one's folder.

= 2.2.1 =
* Fix: on PHP 7.4, on a site at the root of its domain, StageBridge recognises its own requests again. Before, it raised a PHP warning on every page load.
* Create staging and Reconnect staging refuse a site whose database tables have no table prefix, with a clear message.

= 2.2.0 =
* Fix: a file or setting that appeared on live while a pull waited in review is never written over, and Undo never removes it.
* Fix: a plugin or theme that live updated to the staging version after the check counts as already the same.
* Fix: Remove staging no longer deletes the tables of another site in the same database whose table prefix starts with the staging prefix.

= 2.0.0 to 2.1.0 =
* The first versions of the new StageBridge, a complete rewrite. A staging site on your own server, pull and push with a review of every change, Undo, and full backups. 2.0.1 was a security update.

== Upgrade Notice ==

= 2.6.0 =
Faster full backups, and dates in plugin tables keep their time. Coming from 1.x: StageBridge 2.0 is a new engine. 1.x settings, backups in uploads/stagebridge and 1.x staging sites are not carried over and stay in place until removed by hand.

= 2.5.0 =
Pictures of product categories and brands are copied too. Coming from 1.x: StageBridge 2.0 is a new engine. 1.x settings, backups in uploads/stagebridge and 1.x staging sites are not carried over and stay in place until removed by hand.

= 2.4.1 =
Security update for sites with an add-on that updates plugins on staging, update soon. Coming from 1.x: StageBridge 2.0 is a new engine. 1.x settings, backups in uploads/stagebridge and 1.x staging sites are not carried over and stay in place until removed by hand.

= 2.4.0 =
Safer pulls, Undo and full backups, and faster on large sites. Coming from 1.x: StageBridge 2.0 is a new engine. 1.x settings, backups in uploads/stagebridge and 1.x staging sites are not carried over and stay in place until removed by hand.

= 2.3.4 =
Data safety fix for pictures uploaded again under the same name, update soon. Coming from 1.x: StageBridge 2.0 is a new engine. 1.x settings, backups in uploads/stagebridge and 1.x staging sites are not carried over and stay in place until removed by hand.

= 2.3.3 =
Data safety fixes for full restores, pictures and custom fields. Coming from 1.x: StageBridge 2.0 is a new engine. 1.x settings, backups in uploads/stagebridge and 1.x staging sites are not carried over and stay in place until removed by hand.

= 2.3.2 =
Security update, update soon. See the changelog about older staging sites. Coming from 1.x: StageBridge 2.0 is a new engine. 1.x settings, backups in uploads/stagebridge and 1.x staging sites are not carried over and stay in place until removed by hand.

= 2.3.1 =
Security and data safety fixes. Make a new full backup after updating. Coming from 1.x: StageBridge 2.0 is a new engine. 1.x settings, backups in uploads/stagebridge and 1.x staging sites are not carried over and stay in place until removed by hand.

= 2.3.0 =
Forms, ACF, events, WPCode and Content Control are copied. Safer pulls and Undo. Coming from 1.x: StageBridge 2.0 is a new engine. 1.x settings, backups in uploads/stagebridge and 1.x staging sites are not carried over and stay in place until removed by hand.

= 2.2.3 =
A data safety fix for categories and tags of posts in the trash. Coming from 1.x: StageBridge 2.0 is a new engine. 1.x settings, backups in uploads/stagebridge and 1.x staging sites are not carried over and stay in place until removed by hand.

= 2.2.2 =
Data safety fixes for pulls that remove categories, tags or posts, and for Remove staging. Coming from 1.x: StageBridge 2.0 is a new engine. 1.x settings, backups in uploads/stagebridge and 1.x staging sites are not carried over and stay in place until removed by hand.

= 2.2.1 =
Fixes for PHP 7.4 sites at the root of their domain. Coming from 1.x: StageBridge 2.0 is a new engine. 1.x settings, backups in uploads/stagebridge and 1.x staging sites are not carried over and stay in place until removed by hand.

= 2.2.0 =
Pull fixes: a file or setting added on live during the review is never written over. Support for StageBridge Pro 1.1. Coming from 1.x: StageBridge 2.0 is a new engine. 1.x settings, backups in uploads/stagebridge and 1.x staging sites are not carried over and stay in place until removed by hand.

= 2.1.0 =
Undo and review fixes, recommended for everyone on 2.0. Coming from 1.x: StageBridge 2.0 is a new engine. 1.x settings, backups in uploads/stagebridge and 1.x staging sites are not carried over and stay in place until removed by hand.

= 2.0.1 =
Security and data fixes, recommended for everyone on 2.0.0. Coming from 1.x: StageBridge 2.0 is a new engine. 1.x settings, backups in uploads/stagebridge and 1.x staging sites are not carried over and stay in place until removed by hand.

= 2.0.0 =
StageBridge 2.0 is a new engine. 1.x settings, backups in uploads/stagebridge and 1.x staging sites are not carried over. They stay in place until you remove them by hand. Download any 1.x backups you want to keep before updating.
