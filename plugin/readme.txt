=== Migrate to WordPress.com ===
Contributors: automattic
Tags: migrate, migration, transfer, move, copy
Requires at least: 6.6
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 6.79
License: GPLv2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.html

A WordPress plugin that helps users to migrate their sites to WordPress.com

== Description ==

Move your WordPress site to WordPress.com without stress, with the Migrate to WordPress.com plugin. Our free, user-friendly plugin provides a fast, reliable transfer with zero downtime.

== How It Works ==

1. **Install it**
  Download and enable the Migrate to WordPress.com plugin on the site you want to move.
2. **Get your key**
  Secure your migration with a unique migration key from your WordPress.com account.
3. **That’s it!**
  Start the process with a single click, and just relax while your site seamlessly transfers to WordPress.com.

== Why WordPress.com? ==

Migrating your site to WordPress.com gives you access to unparalleled managed WordPress hosting, with the added bonus of unmetered bandwidth, traffic, and visitors.

Whether you’re scaling your business, expanding your online presence, or simply seeking a more reliable hosting solution, WordPress.com has everything you need to succeed—backed by 24/7 expert support and security.

== Our Highlights ==

- **Unlimited free migrations**
  Migrate an unlimited number of sites at no extra cost—just upgrade each site to the WordPress.com Business plan, and enjoy 50% off your first year.
- **High performance**
  Experience unmatched speed and reliability, with high-frequency CPUs, a global CDN, and top-tier WP Bench scores.
- **No downtime**
  Keep your site live during migration, ensuring uninterrupted service for your visitors.
- **Developer-friendly tools**
  Retain full control with access to WP-CLI, SSH, GitHub deployments, and staging environments.
- **Built-In security**
  Benefit from round-the-clock security monitoring, DDoS protection, real-time backups, and hassle-free SSL provisioning.
- **Automatic updates**
  Stay up-to-date with the latest WordPress versions automatically and keep your site secure and performant.

== Installation ==

1. To begin, click on the Plugins link in the left hand sidebar, then click Add New.
2. Search for Migrate to WordPress.com. The latest version will be in the search results. Click the Install Now button.
3. Next, click the Activate button. After activating, you can navigate to Migrate to WordPress.com in your admin area.

== External services ==

This plugin moves your site to WordPress.com, a service run by Automattic, so it talks to WordPress.com in these ways.

- **Connecting to WordPress.com**
  When you connect your site, the plugin uses the Jetpack connection to register the site with WordPress.com and link it to your WordPress.com account. It sends the site's address and name, and what WordPress.com needs to verify the connection, and tells WordPress.com which plugins use the connection. You can disconnect from the plugin's screen at any time.
- **The WordPress.com API**
  Once you've connected, the plugin asks WordPress.com's API (public-api.wordpress.com) about this site's migration, as you, signed with your WordPress.com connection. When you open the plugin's screen, it asks which of your WordPress.com sites this site is migrating to (`/migration-plugin/destination`), and keeps the answer for a short while. Where the plugin can show the migration's progress or start it, it also asks how the migration is going (`/migration-plugin/status`) and, when you start it, asks WordPress.com to start it (`/migration-plugin/start`). These requests send your site's address; a start also sends its title and time zone.
- **Copying your site**
  Once you've connected or added a migration key, WordPress.com sends requests to your site to copy it: its files, database and settings, including posts, pages, media, themes, plugins and users. Each request must be signed with your site's migration key, and they only happen for a migration you set up.

WordPress.com's [Terms of Service](https://wordpress.com/tos/) and [Privacy Policy](https://automattic.com/privacy/) apply.

The plugin also carries code from BlogVault, which ran WordPress.com's earlier migration service. It does nothing until that service connects to your site with requests signed by BlogVault's key. After that, the plugin tells BlogVault (migrate.blogvault.net) when it's activated or deactivated, sending your site's addresses, its server's IP address and its install path, and may fetch a migration's instructions from BlogVault. BlogVault's [Terms of Service](https://blogvault.net/tos/) and [Privacy Policy](https://blogvault.net/privacy/) apply.

== Changelog ==
= 6.79 =
* Fix a code comment that blocked the plugin release (#35)
* Migrate each site of a network from its own dashboard (#32)
* Let super admins migrate a site they administer from its migration screen (#30)
* Let a network's super admin migrate one of its sites to WordPress.com (#29)
* Retry connecting to WordPress.com every time you click Connect (#33)
* Always open the new migration screen (#31)

= 6.78 =
* Make it clearer how to connect your site and what to do next (#28)
* Make site exports more reliable with the latest Reprint export engine (#27)

= 6.77 =
* Open the migration screen after activation even when other plugins get in the way (#26)

= 6.76 =
* Add a proxied notice that links to reprint's flow (#25)
* Make the WordPress.com connection page look the way users would expect (#23)
* Add guidance for coding agents and simplify the README (#24)
* Stop binding export credentials to the site's salts (#21)
* Tidy up the connection screens (#20)

= 6.75 =
* Send the user directly to the WordPress.com dashboard after connecting (#19)

= 6.74 =
* Deploy releases to WordPress.org (#15)
* Return an error for sites with no credentials (#14)
* Point "Go to WordPress.com" at the destination site (#18)
* Include pull request numbers in the release changelog (#17)

= 6.73 =
* Automate releases without publishing to WordPress.org (yet)
* Let administrators connect with a migration key
* Update Reprint to 0.11.0 and drop the export window
* Apply design tweaks to the Reprint migration screen
* Reprint public key management
* Let WordPress.com choose the plugin's main screen
* Restrict manual Reprint export setup to administrators
* Make the Reprint screen the plugin's one menu entry
* Show the Reprint migration screen one mode at a time
* Add the WordPress.com connection to the Reprint migration screen
* Provision the exporter with an application password
* Add the Reprint export server behind ?reprint-api-wpcom-migration

= 6.72 =
* Tweak: Added validation checks for input params.

= 6.65 =
* Improvement: Enhanced secret generation using the secure random_int function.
* Improvement: Improved connection key generation mechanism.
* Improvement: Optimized migration of large database tables.
* Tweak: Improved file upload.
* Tweak: Improved validation for streamed callbacks.
* Compatibility: Minimum supported PHP version is now 7.0.
* Tweak: Improvements in fetching File Stats.
* Tweak: Code Restructuring.

= 5.88 =
* Tweak: Code Restructuring
* Tweak: Added support for PHP 8.4

= 5.81 =
* Icons and Tags updated

= 5.72 =
* Improved UI/UX
* Improved Migration Process
