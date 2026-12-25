# Orchestra AI Site Connector

WordPress plugin that connects a site to [Orchestra AI](https://askorchestra.com), by Homem Máquina.

Orchestra AI links the AI assistant a person already uses (Claude, ChatGPT and others) to the tools of their business. On a WordPress site, this plugin does three things:

1. **Authorization on the site.** The person starts in Orchestra AI and is sent to the plugin screen in the dashboard. The screen shows which Orchestra AI account is asking and which WordPress user it will act as. The person approves or declines.
2. **A limit per connection.** Read only, read and create drafts, or read, create, edit and publish. WordPress enforces the limit on every call made with the connection. No limit allows site administration or unfiltered HTML.
3. **Read routes.** Authenticated routes under `/wp-json/orchestra/v1` for site info, theme design, the rendered page, page structure, text search and general settings. The Elementor route also saves, through Elementor itself.

User-facing documentation, external services and the changelog are in `readme.txt`.

## Requirements

WordPress 5.9 or later, PHP 7.4 or later, HTTPS.

## Installation

1. Upload the `.zip` in Plugins > Add New > Upload Plugin and activate it.
2. In Orchestra AI, open the WordPress connector, choose "Authorize on the site" and approve in the site dashboard.

Base strings are in English. Translations come from translate.wordpress.org.

## License

GPL-2.0-or-later.
