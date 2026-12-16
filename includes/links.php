<?php
/**
 * Conexões identificadas e teto de cada uma.
 *
 * Cada senha de aplicativo criada pela tela de autorização ganha metadados numa opção do site, pela uuid da senha:
 * conta do Orchestra (nome e e-mail), pedido, usuário do WordPress, teto e data. O teto vale aqui, no WordPress,
 * sem depender do Orchestra: numa chamada feita com essa senha, o usuário perde as permissões acima do teto.
 * Senhas antigas, sem metadados, seguem como antes (as permissões do próprio usuário).
 */

defined('ABSPATH') || exit;

const ORCHESTRA_AI_LINKS_OPTION = 'orchestra_ai_links';

/** Tetos possíveis, do mais restrito ao mais amplo. "Aprovar" do Orchestra conta como publicar: a aprovação acontece lá, não aqui. */
const ORCHESTRA_AI_CEILINGS = ['read', 'draft', 'publish'];

function orchestra_ai_is_ceiling($ceiling): bool
{
    return is_string($ceiling) && in_array($ceiling, ORCHESTRA_AI_CEILINGS, true);
}

/** Nome do teto no idioma do painel. */
function orchestra_ai_ceiling_label(string $ceiling): string
{
    switch ($ceiling) {
        case 'publish':
            return __('Read, create, edit and publish', 'orchestra-ai-by-homem-maquina');
        case 'draft':
            return __('Read and create drafts', 'orchestra-ai-by-homem-maquina');
        default:
            return __('Read only', 'orchestra-ai-by-homem-maquina');
    }
}

/** Permissões de administração do site: nunca liberadas abaixo do teto "publicar". */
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

/** Nível pedido no Orchestra → teto máximo que a tela pode oferecer. */
function orchestra_ai_ceiling_for_level(string $level): string
{
    return ['read' => 'read', 'draft' => 'draft', 'approve' => 'publish', 'publish' => 'publish'][$level] ?? 'read';
}

/** @return array<string, array> metadados por uuid da senha de aplicativo */
function orchestra_ai_links(): array
{
    $links = get_option(ORCHESTRA_AI_LINKS_OPTION, []);

    return is_array($links) ? $links : [];
}

function orchestra_ai_link(string $uuid): ?array
{
    $links = orchestra_ai_links();

    return $uuid !== '' && isset($links[$uuid]) && is_array($links[$uuid]) ? $links[$uuid] : null;
}

function orchestra_ai_save_link(string $uuid, array $link): void
{
    $links = orchestra_ai_links();
    $links[$uuid] = $link;
    update_option(ORCHESTRA_AI_LINKS_OPTION, $links, false);
}

function orchestra_ai_forget_link(string $uuid): void
{
    $links = orchestra_ai_links();
    if (isset($links[$uuid])) {
        unset($links[$uuid]);
        update_option(ORCHESTRA_AI_LINKS_OPTION, $links, false);
    }
}

// Senha apagada em qualquer lugar (inclusive no perfil do usuário): os metadados saem junto.
add_action('wp_delete_application_password', function ($userId, $item) {
    if (is_array($item) && isset($item['uuid'])) {
        orchestra_ai_forget_link((string) $item['uuid']);
    }
}, 10, 2);

// Guarda qual senha autenticou esta chamada (vale só para esta requisição).
add_action('application_password_did_authenticate', function ($user, $item) {
    $GLOBALS['orchestra_ai_auth'] = [
        'uuid' => is_array($item) ? (string) ($item['uuid'] ?? '') : '',
        'user' => $user instanceof WP_User ? (int) $user->ID : 0,
    ];
}, 10, 2);

/** Teto da senha que autenticou esta chamada, para este usuário; null quando não há teto (senha antiga ou login normal). */
function orchestra_ai_current_ceiling(int $userId): ?string
{
    $auth = $GLOBALS['orchestra_ai_auth'] ?? null;
    if (! is_array($auth) || $userId <= 0 || $auth['user'] !== $userId || $auth['uuid'] === '') {
        return null;
    }
    $link = orchestra_ai_link($auth['uuid']);
    if (! $link || (int) ($link['user_id'] ?? 0) !== $userId) {
        return null;
    }
    $ceiling = (string) ($link['ceiling'] ?? 'publish');

    return orchestra_ai_is_ceiling($ceiling) ? $ceiling : 'read'; // valor desconhecido: o mais restrito
}

/**
 * Esta requisição escreve? Começa pelo método HTTP (e pelos métodos trocados por _method ou X-HTTP-Method-Override)
 * e fica marcada como escrita assim que qualquer despacho da API usar um método que não é de leitura. Nunca volta atrás.
 */
function orchestra_ai_is_write_request(): bool
{
    if (! isset($GLOBALS['orchestra_ai_write'])) {
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD']))) : 'POST';
        // Só a presença importa (sem ler o valor): qualquer troca de método conta como escrita.
        $override = isset($_GET['_method']) || isset($_POST['_method']) || isset($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE']); // phpcs:ignore WordPress.Security.NonceVerification -- só confere se o parâmetro existe
        $GLOBALS['orchestra_ai_write'] = $override || ! in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);
    }

    return (bool) $GLOBALS['orchestra_ai_write'];
}

/** A permissão passa do teto? Leitura nunca é tirada: o teto corta o que muda o site. */
function orchestra_ai_cap_blocked(string $cap, string $ceiling): bool
{
    if ($ceiling === 'publish') {
        return false;
    }
    if (in_array($cap, ORCHESTRA_AI_ADMIN_CAPS, true)) {
        return true;
    }
    if ($ceiling === 'read') {
        return (bool) preg_match('/^(edit|publish|delete|upload|moderate|manage|create|assign)_/', $cap);
    }

    // Rascunhos: cria e edita o que não está no ar; não publica, não mexe no que está publicado ou privado, não apaga.
    return (bool) preg_match('/^(publish|delete)_|^edit_(published|private)_|^(moderate_comments|manage_categories)$/', $cap);
}

add_filter('rest_pre_dispatch', function ($result, $server, $request) {
    if ($request instanceof WP_REST_Request && ! in_array(strtoupper($request->get_method()), ['GET', 'HEAD', 'OPTIONS'], true)) {
        $GLOBALS['orchestra_ai_write'] = true;
    }
    // Teto "só ler": nenhuma escrita pela API, nem em rota de outro plugin que não confira permissão.
    if ($result === null && orchestra_ai_current_ceiling(get_current_user_id()) === 'read' && orchestra_ai_is_write_request()) {
        return new WP_Error('orchestra_ai_read_only', __('This site allows this Orchestra AI connection to read only.', 'orchestra-ai-by-homem-maquina'), ['status' => 403]);
    }

    return $result;
}, 1, 3);

// Permissões do usuário numa escrita feita com senha que tem teto: o que passa do teto sai.
add_filter('user_has_cap', function ($allcaps, $caps, $args, $user) {
    if (! $user instanceof WP_User || ! is_array($allcaps)) {
        return $allcaps;
    }
    $ceiling = orchestra_ai_current_ceiling((int) $user->ID);
    if ($ceiling === null || $ceiling === 'publish' || ! orchestra_ai_is_write_request()) {
        return $allcaps;
    }
    foreach ($allcaps as $cap => $granted) {
        if ($granted && orchestra_ai_cap_blocked((string) $cap, $ceiling)) {
            $allcaps[$cap] = false;
        }
    }

    return $allcaps;
}, 999, 4);

// Superadministrador de rede passa por cima de user_has_cap; "do_not_allow" vale até para ele.
add_filter('map_meta_cap', function ($caps, $cap, $userId) {
    $ceiling = orchestra_ai_current_ceiling((int) $userId);
    if ($ceiling === null || $ceiling === 'publish' || ! orchestra_ai_is_write_request() || ! is_array($caps)) {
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
