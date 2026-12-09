=== Hudoo Dolphin Tracker ===
Contributors: hudootech
Tags: analytics, lead tracking, utm, statistics, b2b
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

See which channel, ad or page each form inquiry came from. Self-hosted: all data stays in your own WordPress database.

== Description ==

Hudoo Dolphin Tracker is made for B2B and export websites whose goal is inquiries, not page views. It answers one question: where did this inquiry come from?

**What you get**

* An overview of visitors, visits, page views and inquiries, with comparison to the previous period.
* A record for every form inquiry: the channel, campaign and landing page, the path through the site, and how many days passed since the first visit.
* Inquiry grading (UQL, AQL, MQL, SQL, won), so you can compare channels by the quality of inquiries and not only by their number.
* 12 channels, including AI assistants such as ChatGPT, Perplexity and Gemini. You can add your own channel rules.
* A link builder for tagged campaign links, with QR codes for trade shows and business cards.
* Clicks on WhatsApp, email, phone and quote buttons, plus file downloads and outbound links.
* A read-only share link and a view-only user role for clients and colleagues.
* The admin screens are available in English and Chinese.

**Forms connected automatically**

* Contact Form 7
* WPForms
* Jetpack contact form

**Good to know**

* All days and times in the reports use Beijing time (UTC+8).
* Hudoo Dolphin Tracker records where an inquiry came from. It does not store what the visitor typed. Read the messages and contact details in your form plugin or your email as before.

= Privacy and data =

* The plugin does not contact any outside service. The tracking script sends data only to your own site, and the data is stored in your own database.
* Recorded for each visit: pages viewed, the events listed above, referrer, UTM values, ad click IDs, country (only when your host or CDN provides it), device type, browser, operating system and language.
* First-party cookies and local storage hold a random visitor number, the visit number, where the visits came from and the visitor's consent choice.
* Full browser identification strings and form contents are not stored.
* Visitor IP recording is off by default. If you turn it on, IP addresses and cities are kept in a separate table for 90 days and then deleted. Update your privacy policy before you turn it on.
* By default there is no consent banner, visitors in European time zones are not tracked, and other visitors are. You can show a consent banner and change both defaults under Health & settings. You are responsible for choosing the settings that fit the laws that apply to your site.
* Suggested text for your privacy policy is added to the WordPress privacy policy guide.

== Installation ==

1. In the WordPress admin, open Plugins > Add New Plugin, find Hudoo Dolphin Tracker and install it.
2. Activate the plugin. The Health & settings page opens and checks the installation.
3. Open your home page in another browser or a private window. Then look at Dolphin Tracker > Overview.

No account, key or configuration is needed.

== Frequently Asked Questions ==

= Do I need an account with anyone? =

No. Everything runs on your own site.

= Can it run next to Google Analytics? =

Yes. The two do not affect each other. The numbers will differ, because they count visits and filter bots in different ways.

= Are my own visits counted? =

Logged-in users who can edit posts are marked as internal and left out of the reports by default. You can mark other devices in Health & settings.

= What happens to the data when I delete the plugin? =

Deleting the plugin removes the view-only role and any recorded IP addresses. The statistics tables (their names start with your table prefix followed by `hudan_`) stay in the database, so that reinstalling brings your history back. Remove these tables yourself if you no longer need them.

= Where is the source code? =

The plugin files are the source. The admin page is plain, readable CSS and JavaScript: `assets/backend.css` and `assets/backend.js` (Chinese), `assets/backend-en.css` and `assets/backend-en.js` (English). The bundled fonts are under the SIL Open Font License, see `assets/fonts-OFL.txt`.

== Changelog ==

= 1.0.1 =
* If the database tables cannot be created, the admin now shows the database's message and a "Try again" button.
* The admin page loads its styles and scripts as cacheable files, only on the plugin's own pages.
* All database queries go through `$wpdb->prepare()`.

= 1.0.0 =
* First public release.
