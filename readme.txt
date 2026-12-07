=== Kapiyo ===
Contributors: lsyavuz
Tags: event registration, check-in, qr code, name badge, certificate
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Event registration with QR code door check-in for several staff at once, printable name badges and verifiable certificates of attendance.

== Description ==

Kapiyo runs the whole day of an event from WordPress: people register on a form, staff check them in at the door with their phone camera, and everyone who attended receives a certificate by email.

**Registration**

* A registration form for each event, added with one click or with a shortcode.
* Capacity, open/closed registration and a required privacy consent checkbox.
* Confirmation email, optionally with a personal QR entry ticket.
* Protection against spam and double registrations: honeypot, timing check, per-IP rate limit and optional Cloudflare Turnstile.

**Door check-in**

* A full-screen check-in page that works on any phone or tablet camera. Several devices can scan at the same time.
* Clear green / amber / red result screens, manual code entry and a live counter.
* Door staff log in on the check-in page itself and never see the WordPress dashboard.

**Badges and certificates**

* A6 name badges with QR codes, printed from the browser for one person or the whole list.
* A certificate of attendance emailed automatically at check-in, with a QR code that anyone can use to verify it.

**Management**

* Events and attendees screens with search, filters and bulk actions (check in, resend emails, download badges).
* CSV export that opens correctly in Excel.
* An activity log of every scan, registration and admin action. Retention is configurable and IP addresses are stored only for staff actions.
* Personal data export and erasure through the WordPress privacy tools.

**Kapiyo Pro**

A separate paid add-on adds on-site (walk-in) registration with a printable poster, a read-only registration report for organizers, designed certificate and badge templates, extra registration fields and real PDF downloads. Kapiyo works fully without it. Plans and details: [kapiyo.net](https://kapiyo.net/).

== Installation ==

1. Install and activate the plugin.
2. Go to **Kapiyo > Settings** and enter your organization name and colors.
3. Go to **Kapiyo > Events** and create an event.
4. On the event card, click **Create registration page** and share the link.
5. On the day of the event, click **Create door page**. Create a user with the **Door Staff** role for each device and open the door page on the phones.

== Frequently Asked Questions ==

= Which phones can scan codes? =

Any phone or tablet with a camera and a current browser. Chrome on Android reads codes with the browser's built-in barcode reader; Safari on iPhone and iPad uses the bundled html5-qrcode library.

= Can attendees use their own phones to show the ticket? =

Yes. Turn on **Entry ticket email** for the event and every registrant receives a QR ticket by email. You can also print name badges instead and turn the ticket email off.

= Does it work with page caching? =

Registration and check-in pages are excluded from caching through the standard DONOTCACHEPAGE constant and no-cache headers.

= How do I create PDF files? =

Badges and certificates open as print-ready pages; use **Save as PDF** in the browser's print dialog. Kapiyo Pro can create PDF files directly.

= Can I translate it? =

Yes. All texts are translatable. Translations are managed on translate.wordpress.org.

== External services ==

This plugin can connect to the following third-party services.

**Cloudflare Turnstile** (only when you enter Turnstile keys in the settings or in wp-config.php)
The registration form loads Cloudflare's Turnstile script to tell people from bots. When the form is shown, the visitor's browser connects to Cloudflare, which receives the visitor's IP address and browser information. When the form is submitted, your site sends the Turnstile token and the visitor's IP address to Cloudflare to verify it.
Service: https://www.cloudflare.com/products/turnstile/
Terms of use: https://www.cloudflare.com/website-terms/
Privacy policy: https://www.cloudflare.com/privacypolicy/

**Google Calendar** (link only)
Confirmation emails contain an "Add to my calendar" link to Google Calendar with the event title, date and venue. Nothing is sent to Google unless the recipient clicks the link.
Terms of service: https://policies.google.com/terms
Privacy policy: https://policies.google.com/privacy

== Third-party libraries ==

* html5-qrcode 2.3.8 by Minhaz (https://github.com/mebjas/html5-qrcode), Apache License 2.0, in assets/vendor/.
* QR code generation is built in and has no external dependencies.

== Screenshots ==

1. Registration form.
2. Door check-in screen.
3. Events screen.
4. Attendees screen with bulk actions.
5. Name badges.
6. Certificate of attendance.

== Changelog ==

= 1.1.0 =
* Settings link on the Plugins screen.
* Information about Kapiyo Pro on the settings page and a one-time, dismissible note on the Events screen. Neither is shown when Kapiyo Pro is active.

= 1.0.1 =
* Name badges now always open as a print preview first. When a PDF library is available (for example with Kapiyo Pro), the preview has a Download PDF button.
* Fixed: in PDF files each badge spilled onto a second page.

= 1.0.0 =
* First public release.

== Upgrade Notice ==

= 1.1.0 =
Adds a Settings link on the Plugins screen.

= 1.0.1 =
Name badges open as a preview first, and PDF badges no longer spill onto a second page.

= 1.0.0 =
First public release.
