=== DesignWorks Client Files ===
Contributors: dannnn
Tags: client portal, file sharing, private files, client uploads
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.2
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

Give each company a private file workspace, with WordPress sign-in and a storage limit you set.

== Description ==

Create a company, set its storage limit and give its clients access. Clients sign in with WordPress and can upload files, create folders, search the folder they have open, preview PDFs and photos, or restore files from the recycle bin. Photos appear as thumbnails in the default view. They can switch to a list.

New uploads are stored as encrypted chunks in your WordPress database and are served only after the plugin checks the visitor's access. The database also holds company assignments, file names and folder information. No separate file service is required.

== Installation ==

1. In WordPress, open Plugins > Add New Plugin > Upload Plugin. Select the ZIP, install it and activate it.
2. Open Client Files in the WordPress admin menu. It stores new uploads in the WordPress database and requires PHP OpenSSL. See docs/USER-GUIDE.md for storage and backup instructions.
3. Add a company, choose a storage limit and assign a client by email.
4. Use Open Client Files to get the link. Open it with a client account to check what the client sees.

== Frequently Asked Questions ==

= Does a storage limit buy hosting space? =
The limit is how much of your own hosting space the company can use. Individual uploads still have to fit the limits your host sets.

= Can I use this with a page cache? =
Configure any full-page cache, CDN or reverse proxy to bypass the Client Files page and requests to wp-admin/admin-post.php before inviting clients.

= What do I need to back up? =
Back up the WordPress database and uploads. Keep any private file folders from earlier Client Files versions. See docs/USER-GUIDE.md for the move and restore steps.

== Screenshots ==

1. A client workspace with folders, uploads, search and file previews.
2. The WordPress admin screen for creating companies, setting storage limits and giving clients access.

== Changelog ==

= 1.0.2 =
* Store new private uploads as encrypted database chunks without generating PHP code. Existing uploads remain accessible.

= 1.0.1 =
* Store private files in a protected folder within WordPress uploads. Keep the stored files encrypted and serve them through the existing company access checks.

= 1.0.0 =
* First release candidate for standalone private company workspaces.



