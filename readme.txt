=== Orchestra AI Site Connector ===
Contributors: homemmaquina
Tags: ai, assistant, application passwords, elementor, rest api
Requires at least: 5.9
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.5.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect your site to Orchestra AI: approve each account in the dashboard, cap what the AI may do and revoke access at any time.

== Description ==

Orchestra AI connects your AI assistant (Claude, ChatGPT and others) to your WordPress site. This plugin makes that connection identified and limited:

* **Authorize on the site.** In Orchestra AI you enter your site address. You are sent to this plugin's screen in your dashboard, where you see which Orchestra AI account is asking (name and email) and which WordPress user it will act as. You approve or decline.
* **A limit enforced by WordPress.** On approval you choose the most the AI may do: read only, read and create drafts, or read, create, edit and publish. The limit is applied by WordPress itself on every call made with that connection, whatever Orchestra AI asks for. No limit lets the connection administer the site: plugins, themes, users, settings, files and application passwords stay out of reach, even when the approving user is an administrator.
* **One list for the whole site.** Site administrators see every Orchestra AI connection on the site, across all users: which Orchestra AI account, which WordPress user, the limit, when it was created and last used, and the last IP. They can lower a limit or revoke a connection. Other users see and revoke only their own.

With the plugin the assistant can also see:

* the colors, font sizes, spacing and widths defined by the theme (and by Elementor, when present);
* the page as visitors get it, with headings in order and images without alternative text;
* how each page is built (blocks, Elementor, Divi, WPBakery);
* where a text appears on the site, without changing anything;
* WordPress, PHP, theme and plugin versions.

The plugin routes only read, with one exception: on Elementor pages they can also save, through Elementor itself, which keeps a revision. Every route requires an authenticated user and respects that user's permissions.

Each connection is a standard WordPress application password created for the user who approves it. The password goes straight from your server to Orchestra AI in the body of an HTTPS request. It is never placed in a URL, never shown in the browser and never stored by the plugin.

== External services ==

This plugin connects to **Orchestra AI** (https://askorchestra.com), the service that links your site to your AI assistant. It is operated by Homem Máquina. The plugin only talks to it when you connect a site:

* **Ping (Orchestra AI to your site).** When someone starts a connection in Orchestra AI, Orchestra AI calls the public route `/wp-json/orchestra-ai/v1/ping` on your site. It answers with the plugin version, your site address (home URL) and your dashboard address. No user data is sent.
* **Request lookup (your site to Orchestra AI).** When you open the authorization screen from Orchestra AI, the plugin sends `GET https://askorchestra.com/api/wordpress/pedidos/{id}` to read the request. Only the request identifier is sent. Orchestra AI answers with the requesting account's name and email, the requested level, the site domain and the expiry time.
* **Approval (your site to Orchestra AI).** Only when you click Approve, the plugin sends `POST https://askorchestra.com/api/wordpress/pedidos/{id}/concluir` with your site address, your WordPress username, the new application password, its identifier, the limit you chose and the plugin version, in the request body.
* **Decline (your site to Orchestra AI).** Only when you click Decline, the plugin sends `POST https://askorchestra.com/api/wordpress/pedidos/{id}/recusar` with your site address.

After approving or declining, your browser is sent back to askorchestra.com. Nothing is sent while you only browse the dashboard.

Terms of use: https://askorchestra.com/termos
Privacy policy: https://askorchestra.com/privacidade

== Installation ==

1. Upload the .zip file in Plugins > Add New > Upload Plugin and activate it. Application passwords must be available (they require HTTPS).
2. In Orchestra AI, open the WordPress connector, choose "Authorize on the site" and enter your site address.
3. On your site, review the request, choose the limit and click Approve. You are taken back to Orchestra AI with the site connected.

== Frequently Asked Questions ==

= Which WordPress user does the AI act as? =

The user who approves the request. It never goes beyond that user's permissions or the limit chosen on approval. We recommend one WordPress user per person, so the site shows who did what.

= How do I remove access? =

Open the Orchestra AI menu in your dashboard and click Revoke next to the connection. You can also delete the application password in Users > Profile.

= Does the plugin store my password? =

No. WordPress stores only a hash of the application password, as it does for any application password. The plugin keeps the connection details (Orchestra AI account name and email, WordPress user, limit and date) in one site option per connection.

== Changelog ==

= 0.5.1 =
* Security: creating a connection now also checks the WordPress `create_app_password` capability for the current user, so a site policy that denies application passwords is respected.
* Removed: the connection code. Every new connection goes through the authorization screen, which names the Orchestra AI account. Connections created earlier with a code keep working and can be revoked in the list.
* Security: content saved through a connection always passes the WordPress HTML filter, at every limit. A connection cannot add scripts to the site.
* Changed: the main plugin file is now `orchestra-ai-site-connector.php`.

= 0.5.0 =
* Changed: the plugin is now named Orchestra AI Site Connector.
* Changed: connections created by this plugin never administer the site. Installing or changing plugins and themes, managing users, changing settings, editing files and managing application passwords are refused at every limit, including for administrators.
* Security: each connection keeps its limit in its own record, so two changes at the same time can no longer drop a connection's limit. A connection whose limit is missing is treated as read only.
* Changed: translations are now delivered by translate.wordpress.org; the bundled translation files were removed.

= 0.4.0 =
* New: authorize Orchestra AI from your dashboard. The screen shows which Orchestra AI account is asking and which WordPress user it will act as, and lets you lower the level before approving.
* New: a limit per connection (read only, drafts, or publish), enforced by WordPress on every call made with that connection.
* New: site administrators see and revoke every Orchestra AI connection on the site and can change its limit.
* New: public `orchestra-ai/v1/ping` route so Orchestra AI can check the plugin before sending you to the authorization screen.
* Changed: the connection code moved under "Another way to connect".
* Changed: English base strings with a Brazilian Portuguese translation included.
* Changed: the Orchestra AI address is now https://askorchestra.com.

= 0.3.0 =
* Elementor: read the texts of each element, replace texts, create a page from a reference page and undo by revision.

= 0.2.0 =
* Dashboard screen with connection code, connection list and revocation.

= 0.1.0 =
* Read routes: info, design, rendered, structure, search, options.
