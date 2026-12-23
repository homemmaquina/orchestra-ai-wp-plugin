<?php
/**
 * Conexões identificadas e teto de cada uma.
 *
 * Cada senha de aplicativo criada pela tela de autorização ganha metadados numa opção do site, pela uuid da senha:
 * conta do Orchestra (nome e e-mail), pedido, usuário do WordPress, teto e data. O teto vale aqui, no WordPress,
 * sem depender do Orchestra: numa chamada feita com essa senha, o usuário perde as permissões acima do teto.
 * Cada conexão tem a sua opção. Senha da tela de autorização sem metadados cai no teto mais restrito;
 * o código de conexão antigo (até a 0.3), sem metadados, vale como "publicar". Nenhuma administra o site.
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
            return __('Read, create, edit and publish', 'orchestra-ai-site-connector');
        case 'draft':
            return __('Read and create drafts', 'orchestra-ai-site-connector');
        default:
            return __('Read only', 'orchestra-ai-site-connector');
    }
}

/** Permissões de administração do site: nunca liberadas a uma conexão deste plugin, em nenhum teto. */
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

/** Nome das senhas criadas pela tela de autorização: "Orchestra AI · Nome da conta". Essas sempre têm metadados. */
const ORCHESTRA_AI_CONSENT_PREFIX = 'Orchestra AI · ';

/** Nome das senhas criadas pelo código de conexão. */
const ORCHESTRA_AI_LEGACY_NAME = 'Orchestra AI';

/**
 * Cada conexão fica na sua própria opção (orchestra_ai_link_<uuid>). Assim, duas gravações ao mesmo tempo
 * nunca apagam os metadados uma da outra, como podia acontecer quando todas ficavam em uma lista só.
 */
function orchestra_ai_link_key(string $uuid): string
{
    $uuid = strtolower((string) preg_replace('/[^A-Za-z0-9-]/', '', $uuid));

    return $uuid === '' ? '' : 'orchestra_ai_link_'.$uuid;
}

/** Lista antiga (até a 0.4.0), só para leitura enquanto a migração não rodou. */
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

// Migração da lista antiga: cada conexão vai para a sua opção (sem sobrescrever a que já existe) e a lista sai.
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
        'name' => is_array($item) ? (string) ($item['name'] ?? '') : '',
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
    if (! $link) {
        $name = (string) ($auth['name'] ?? '');
        // Senha da tela de autorização sem metadados (não deveria acontecer): o mais restrito, nunca "sem teto".
        if (strpos($name, ORCHESTRA_AI_CONSENT_PREFIX) === 0) {
            return 'read';
        }

        // Código de conexão antigo (até a 0.3), sem metadados: segue com conteúdo, mas sem administrar o site.
        // Qualquer outra senha de aplicativo não é deste plugin e não é tocada.
        return $name === ORCHESTRA_AI_LEGACY_NAME ? 'publish' : null;
    }
    if ((int) ($link['user_id'] ?? 0) !== $userId) {
        return 'read'; // metadados de outro usuário: o mais restrito
    }
    $ceiling = (string) ($link['ceiling'] ?? 'read');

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

/**
 * A permissão passa do teto? Leitura nunca é tirada: o teto corta o que muda o site.
 * Administração do site (plugins, temas, usuários, configurações, arquivos, senhas de aplicativo) fica fora de
 * qualquer conexão criada por este plugin, em todos os tetos. No teto "publicar" só o HTML sem filtro continua,
 * porque faz parte de publicar conteúdo (incorporações, por exemplo) e segue a permissão do próprio usuário.
 */
function orchestra_ai_cap_blocked(string $cap, string $ceiling): bool
{
    if (in_array($cap, ORCHESTRA_AI_ADMIN_CAPS, true)) {
        return ! ($ceiling === 'publish' && $cap === 'unfiltered_html');
    }
    if ($ceiling === 'publish') {
        return false;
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
        return new WP_Error('orchestra_ai_read_only', __('This site allows this Orchestra AI connection to read only.', 'orchestra-ai-site-connector'), ['status' => 403]);
    }

    return $result;
}, 1, 3);

// Permissões do usuário numa escrita feita com senha que tem teto: o que passa do teto sai.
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

// Superadministrador de rede passa por cima de user_has_cap; "do_not_allow" vale até para ele.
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
