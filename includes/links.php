<?php
/**
 * Identified connections and the limit of each one.
 *
 * Each connection created on the authorization screen has a record with the Orchestra AI account, the WordPress
 * user, the limit and the date. The limit is enforced here, in WordPress: on a call made with that connection,
 * the user loses the capabilities above the limit. No connection administers the site.
 */

defined('ABSPATH') || exit;

const ORCHESTRA_AI_LINKS_OPTION = 'orchestra_ai_links';

/** Possible limits, from the most restricted to the widest. */
const ORCHESTRA_AI_CEILINGS = ['read', 'draft', 'publish'];

function orchestra_ai_is_ceiling($ceiling): bool
{
    return is_string($ceiling) && in_array($ceiling, ORCHESTRA_AI_CEILINGS, true);
}

/** Limit label in the dashboard language. */
function orchestra_ai_ceiling_label(string $ceiling): string
{
    switch ($ceiling) {
        case 'publish':
            return __('Read, create, edit and publish', 'orchestra-ai-site-connector');
        case 'draft':
            return __('Read and create drafts', 'orchestra-ai-site-connector');
        default:
            return __('Read only', 'orchestra-ai-site-connector');
    }
}

/** Site administration capabilities: never granted to a connection of this plugin, at any limit. */
const ORCHESTRA_AI_ADMIN_CAPS = [
    'manage_options', 'edit_theme_options', 'customize', 'switch_themes', 'install_themes', 'update_themes', 'delete_themes', 'edit_themes',
    'install_plugins', 'activate_plugins', 'update_plugins', 'delete_plugins', 'edit_plugins', 'resume_plugins', 'resume_themes',
    'create_users', 'edit_users', 'delete_users', 'promote_users', 'remove_users', 'add_users', 'list_users', 'promote_user', 'edit_user', 'delete_user', 'remove_user', 'add_user_to_blog',
    'update_core', 'edit_files', 'import', 'export', 'unfiltered_html', 'unfiltered_upload', 'manage_network', 'manage_sites', 'manage_network_options',
    'manage_network_plugins', 'manage_network_themes', 'manage_network_users', 'upgrade_network', 'setup_network', 'delete_site', 'delete_sites',
    'create_app_password', 'list_app_passwords', 'read_app_password', 'edit_app_password', 'delete_app_passwords', 'delete_app_password', 'erase_others_personal_data', 'export_others_personal_data', 'manage_privacy_options',
];

function orchestra_ai_ceiling_rank(string $ceiling): int
{
    return ['read' => 0, 'draft' => 1, 'publish' => 2][$ceiling] ?? 0;
}

/** Level requested in Orchestra AI and the highest limit the screen may offer for it. */
function orchestra_ai_ceiling_for_level(string $level): string
{
    return ['read' => 'read', 'draft' => 'draft', 'approve' => 'publish', 'publish' => 'publish'][$level] ?? 'read';
}

/** Name of the application passwords created on the authorization screen. */
const ORCHESTRA_AI_CONSENT_PREFIX = 'Orchestra AI · ';

/** Name of the application passwords created by earlier versions. */
const ORCHESTRA_AI_LEGACY_NAME = 'Orchestra AI';

/**
 * Each connection has its own option, so two simultaneous saves never overwrite each other.
 */
function orchestra_ai_link_key(string $uuid): string
{
    $uuid = strtolower((string) preg_replace('/[^A-Za-z0-9-]/', '', $uuid));

    return $uuid === '' ? '' : 'orchestra_ai_link_'.$uuid;
}

/** Earlier list (up to 0.4.0), read only until the migration has run. */
function orchestra_ai_legacy_links(): array
{
    $links = get_option(ORCHESTRA_AI_LINKS_OPTION, []);

    return is_array($links) ? $links : [];
}

function orchestra_ai_link(string $uuid): ?array
{
    $key = orchestra_ai_link_key($uuid);
    if ($key === '') {
        return null;
    }
    $link = get_option($key, null);
    if (is_array($link)) {
        return $link;
    }
    $legacy = orchestra_ai_legacy_links();

    return isset($legacy[$uuid]) && is_array($legacy[$uuid]) ? $legacy[$uuid] : null;
}

function orchestra_ai_save_link(string $uuid, array $link): bool
{
    $key = orchestra_ai_link_key($uuid);
    if ($key === '') {
        return false;
    }
    update_option($key, $link, false);
    $saved = get_option($key, null);

    return is_array($saved) && ($saved['ceiling'] ?? null) === ($link['ceiling'] ?? null);
}

function orchestra_ai_forget_link(string $uuid): void
{
    $key = orchestra_ai_link_key($uuid);
    if ($key !== '') {
        delete_option($key);
    }
    $legacy = orchestra_ai_legacy_links();
    if (isset($legacy[$uuid])) {
        unset($legacy[$uuid]);
        update_option(ORCHESTRA_AI_LINKS_OPTION, $legacy, false);
    }
}

// Migration of the earlier list: each connection moves to its own option and the list is removed.
add_action('plugins_loaded', function () {
    $legacy = get_option(ORCHESTRA_AI_LINKS_OPTION, null);
    if (! is_array($legacy)) {
        return;
    }
    foreach ($legacy as $uuid => $link) {
        $key = orchestra_ai_link_key((string) $uuid);
        if ($key !== '' && is_array($link)) {
            add_option($key, $link, '', false);
        }
    }
    delete_option(ORCHESTRA_AI_LINKS_OPTION);
});

// When an application password is deleted anywhere, its record goes with it.
add_action('wp_delete_application_password', function ($userId, $item) {
    if (is_array($item) && isset($item['uuid'])) {
        orchestra_ai_forget_link((string) $item['uuid']);
    }
}, 10, 2);

// Remembers which application password authenticated this request (this request only).
add_action('application_password_did_authenticate', function ($user, $item) {
    $GLOBALS['orchestra_ai_auth'] = [
        'uuid' => is_array($item) ? (string) ($item['uuid'] ?? '') : '',
        'name' => is_array($item) ? (string) ($item['name'] ?? '') : '',
        'user' => $user instanceof WP_User ? (int) $user->ID : 0,
    ];
}, 10, 2);

/** Limit of the connection that authenticated this request; null when it is not one of this plugin's connections. */
function orchestra_ai_current_ceiling(int $userId): ?string
{
    $auth = $GLOBALS['orchestra_ai_auth'] ?? null;
    if (! is_array($auth) || $userId <= 0 || $auth['user'] !== $userId || $auth['uuid'] === '') {
        return null;
    }
    $link = orchestra_ai_link($auth['uuid']);
    if (! $link) {
        $name = (string) ($auth['name'] ?? '');
        // Missing record: the most restricted limit.
        if (strpos($name, ORCHESTRA_AI_CONSENT_PREFIX) === 0) {
            return 'read';
        }

        // Connections from earlier versions keep working with content only.
        // Any other application password does not belong to this plugin and is not touched.
        return $name === ORCHESTRA_AI_LEGACY_NAME ? 'publish' : null;
    }
    if ((int) ($link['user_id'] ?? 0) !== $userId) {
        return 'read'; // record of another user: the most restricted
    }
    $ceiling = (string) ($link['ceiling'] ?? 'read');

    return orchestra_ai_is_ceiling($ceiling) ? $ceiling : 'read'; // unknown value: the most restricted
}

/**
 * Whether this request writes. Any non-read method, or a method override, counts as a write.
 */
function orchestra_ai_is_write_request(): bool
{
    if (! isset($GLOBALS['orchestra_ai_write'])) {
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD']))) : 'POST';
        // Only the presence matters: any method override counts as a write.
        $override = isset($_GET['_method']) || isset($_POST['_method']) || isset($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE']); // phpcs:ignore WordPress.Security.NonceVerification -- only checks that the parameter exists
        $GLOBALS['orchestra_ai_write'] = $override || ! in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);
    }

    return (bool) $GLOBALS['orchestra_ai_write'];
}

/**
 * Whether a capability is above the limit. Reading is never removed: the limit cuts what changes the site.
 * Site administration and unfiltered HTML stay out of every connection created by this plugin, at every limit.
 */
function orchestra_ai_cap_blocked(string $cap, string $ceiling): bool
{
    if (in_array($cap, ORCHESTRA_AI_ADMIN_CAPS, true)) {
        return true;
    }
    if ($ceiling === 'publish') {
        return false;
    }
    if ($ceiling === 'read') {
        return (bool) preg_match('/^(edit|publish|delete|upload|moderate|manage|create|assign)_/', $cap);
    }

    // Drafts: creates and edits what is not live; does not publish, edit live content or delete.
    return (bool) preg_match('/^(publish|delete)_|^edit_(published|private)_|^(moderate_comments|manage_categories)$/', $cap);
}

add_filter('rest_pre_dispatch', function ($result, $server, $request) {
    if ($request instanceof WP_REST_Request && ! in_array(strtoupper($request->get_method()), ['GET', 'HEAD', 'OPTIONS'], true)) {
        $GLOBALS['orchestra_ai_write'] = true;
    }
    // Read only: no writes through the REST API.
    if ($result === null && orchestra_ai_current_ceiling(get_current_user_id()) === 'read' && orchestra_ai_is_write_request()) {
        return new WP_Error('orchestra_ai_read_only', __('This site allows this Orchestra AI connection to read only.', 'orchestra-ai-site-connector'), ['status' => 403]);
    }

    return $result;
}, 1, 3);

// Capabilities of the user on a write made with a limited connection: what is above the limit is removed.
add_filter('user_has_cap', function ($allcaps, $caps, $args, $user) {
    if (! $user instanceof WP_User || ! is_array($allcaps)) {
        return $allcaps;
    }
    $ceiling = orchestra_ai_current_ceiling((int) $user->ID);
    if ($ceiling === null || ! orchestra_ai_is_write_request()) {
        return $allcaps;
    }
    foreach ($allcaps as $cap => $granted) {
        if ($granted && orchestra_ai_cap_blocked((string) $cap, $ceiling)) {
            $allcaps[$cap] = false;
        }
    }

    return $allcaps;
}, 999, 4);

// Network super admins bypass user_has_cap; "do_not_allow" applies to them too.
add_filter('map_meta_cap', function ($caps, $cap, $userId) {
    $ceiling = orchestra_ai_current_ceiling((int) $userId);
    if ($ceiling === null || ! orchestra_ai_is_write_request() || ! is_array($caps)) {
        return $caps;
    }
    if (orchestra_ai_cap_blocked((string) $cap, $ceiling)) {
        return ['do_not_allow'];
    }
    foreach ($caps as $primitive) {
        if (orchestra_ai_cap_blocked((string) $primitive, $ceiling)) {
            return ['do_not_allow'];
        }
    }

    return $caps;
}, 999, 3);
