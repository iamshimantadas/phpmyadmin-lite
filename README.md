# phpMyAdmin Lite for WordPress
Requires at least: 5.8
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later

Run the real phpMyAdmin from wp-admin, see every table linked to your WordPress project, and keep an SQL log.

## Description

* Tables: every table in the WordPress database, grouped as WordPress core, plugin/theme (WordPress prefix, with the owning plugin when known) or not linked, with rows, size, engine and collation. Browse / Structure links open the table in phpMyAdmin.
* phpMyAdmin: the official package (downloaded and SHA-256 verified on your server) with automatic single sign-on from wp-admin, using the wp-config.php database credentials by default.
* Custom credentials (optional): Settings > Database credentials. The connection is tested before saving and the password is stored encrypted. Developers can also supply credentials with the `pmalite_credentials` filter.
* SQL Log: all WordPress queries stored in the phpmyadmin_lite_db table (via a wp-content/db.php drop-in), with time, type, duration, caller for slow queries, request and user. Retention by days and row count.
* Server Log: recent statements seen by the database server (performance_schema), including phpMyAdmin and other clients.

### Installation

1. Upload the zip under Plugins > Add New > Upload and activate.
2. Open phpMyAdmin Lite > Tables and click "Install phpMyAdmin".
3. Settings > turn on "Log WordPress queries" if you want the SQL log.

### Security

This plugin gives full control of your database to administrators. Disable it when not needed: define( 'PMALITE_DISABLE', true ); in wp-config.php.

phpMyAdmin is (c) the phpMyAdmin contributors, licensed GPL v2 or later.

![Plugin UI](2.JPG)

![Plugin UI](3.JPG)

![Plugin UI](4.JPG)
