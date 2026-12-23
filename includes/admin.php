<?php
/**
 * Tela do Orchestra AI no painel do WordPress.
 *
 * - Autorização pelo site: o Orchestra manda a pessoa para cá com um pedido; a tela mostra quem pede, deixa baixar o
 *   nível (teto) e, se a pessoa aprovar, cria a senha de aplicativo e entrega ao Orchestra pelo corpo de uma chamada
 *   servidor a servidor. A senha nunca vai para a URL nem para o navegador.
 * - Lista de conexões: quem administra o site (manage_options) vê e revoga todas; os outros, só as suas.
 * - Código de conexão: o caminho antigo continua, em "Outra forma de conectar". Aparece uma vez e não é guardado.
 */

defined('ABSPATH') || exit;

const ORCHESTRA_AI_PASSWORD_NAME = 'Orchestra AI';

add_action('admin_menu', function () {
    // Ícone do menu: o SVG do próprio plugin em data URI, como o WordPress pede para add_menu_page.
    $icon = 'data:image/svg+xml;base64,'.base64_encode((string) file_get_contents(dirname(ORCHESTRA_AI_FILE).'/assets/icon.svg')); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- arquivo local do próprio plugin
    $hook = add_menu_page('Orchestra AI', 'Orchestra AI', 'edit_pages', 'orchestra-ai', 'orchestra_ai_admin_page', $icon, 81);
    // Ações que terminam em redirecionamento rodam antes de o painel começar a responder.
    add_action('load-'.$hook, 'orchestra_ai_admin_actions');
});

add_action('admin_enqueue_scripts', function ($hook) {
    if ($hook === 'toplevel_page_orchestra-ai') {
        wp_enqueue_style('orchestra-ai-admin', plugins_url('assets/admin.css', ORCHESTRA_AI_FILE), [], ORCHESTRA_AI_VERSION);
        wp_enqueue_script('orchestra-ai-admin', plugins_url('assets/admin.js', ORCHESTRA_AI_FILE), [], ORCHESTRA_AI_VERSION, true);
        wp_localize_script('orchestra-ai-admin', 'orchestraAi', ['copied' => __('Copied', 'orchestra-ai-site-connector')]);
    }
});

add_filter('plugin_action_links_'.plugin_basename(ORCHESTRA_AI_FILE), function (array $links) {
    array_unshift($links, '<a href="'.esc_url(admin_url('admin.php?page=orchestra-ai')).'">'.esc_html__('Connect', 'orchestra-ai-site-connector').'</a>');

    return $links;
});

// A volta para o Orchestra AI depois de aprovar ou recusar passa por wp_safe_redirect: só este domínio é liberado.
add_filter('allowed_redirect_hosts', function ($hosts) {
    $hosts[] = (string) wp_parse_url(ORCHESTRA_AI_APP, PHP_URL_HOST);

    return $hosts;
});

/** Senha de aplicativo criada por este plugin (nome "Orchestra AI", "Orchestra AI · Nome" ou com metadados). */
function orchestra_ai_is_ours(array $item): bool
{
    $name = (string) ($item['name'] ?? '');

    return $name === ORCHESTRA_AI_PASSWORD_NAME || strpos($name, ORCHESTRA_AI_CONSENT_PREFIX) === 0 || orchestra_ai_link((string) ($item['uuid'] ?? '')) !== null;
}

/** Conexões do Orchestra de um usuário, cada uma com o id do usuário. */
function orchestra_ai_connections(int $userId): array
{
    if (! class_exists('WP_Application_Passwords') || $userId <= 0) {
        return [];
    }
    $items = array_filter((array) WP_Application_Passwords::get_user_application_passwords($userId), fn ($item) => is_array($item) && orchestra_ai_is_ours($item));

    return array_values(array_map(fn ($item) => $item + ['user_id' => $userId], $items));
}

/** Todas as conexões do Orchestra neste site, de todos os usuários. Só para quem administra o site. */
function orchestra_ai_all_connections(): array
{
    $ids = get_users(['meta_key' => '_application_passwords', 'meta_compare' => 'EXISTS', 'number' => 500, 'fields' => 'ID']); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- tela de administração, lista curta
    $all = [];
    foreach ($ids as $id) {
        $all = array_merge($all, orchestra_ai_connections((int) $id));
    }
    usort($all, fn ($a, $b) => (int) ($b['created'] ?? 0) <=> (int) ($a['created'] ?? 0));

    return $all;
}

/** Aviso para a próxima tela (depois de um redirecionamento), guardado por usuário e por pouco tempo. */
function orchestra_ai_flash(string $type, string $text): void
{
    set_transient('orchestra_ai_notice_'.get_current_user_id(), ['type' => $type, 'text' => $text], 120);
}

function orchestra_ai_back(): void
{
    wp_safe_redirect(admin_url('admin.php?page=orchestra-ai'));
    exit;
}

/** Identificador do pedido de autorização vindo do Orchestra (só letras e números). */
function orchestra_ai_request_id(): ?string
{
    $id = isset($_REQUEST['orchestra_request']) ? sanitize_text_field(wp_unslash($_REQUEST['orchestra_request'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- o identificador só é lido; toda ação confere o nonce

    return preg_match('/^[A-Za-z0-9]{40,64}$/', $id) ? $id : null;
}

/**
 * Chamada ao Orchestra AI, servidor a servidor. Dados vão no corpo, em JSON; a URL leva só o identificador do pedido.
 *
 * @return array{status:int, data:array}|WP_Error
 */
function orchestra_ai_app_call(string $path, ?array $body = null)
{
    $url = ORCHESTRA_AI_APP.'/api/wordpress/pedidos/'.$path;
    $args = ['timeout' => 15, 'redirection' => 0, 'headers' => ['Accept' => 'application/json']];
    if ($body === null) {
        $response = wp_remote_get($url, $args);
    } else {
        $args['headers']['Content-Type'] = 'application/json';
        $args['body'] = wp_json_encode($body);
        $response = wp_remote_post($url, $args);
    }
    if (is_wp_error($response)) {
        return new WP_Error('orchestra_unreachable', __('Could not reach Orchestra AI right now. Try again in a few minutes.', 'orchestra-ai-site-connector'));
    }
    $data = json_decode((string) wp_remote_retrieve_body($response), true);

    return ['status' => (int) wp_remote_retrieve_response_code($response), 'data' => is_array($data) ? $data : []];
}

/**
 * Lê o pedido no Orchestra e confere aqui: domínio igual ao deste site, aberto e no prazo.
 *
 * @return array{name:string, email:string, level:string, max:string, host:string, expires:int}|WP_Error
 */
function orchestra_ai_fetch_request(string $id)
{
    $result = orchestra_ai_app_call(rawurlencode($id));
    if (is_wp_error($result)) {
        return $result;
    }
    if ($result['status'] !== 200) {
        switch ($result['status']) {
            case 404:
                $message = __('Authorization request not found. Start again in Orchestra AI.', 'orchestra-ai-site-connector');
                break;
            case 409:
                $message = __('This authorization request was already used. Start again in Orchestra AI.', 'orchestra-ai-site-connector');
                break;
            case 410:
                $message = __('This authorization request expired (it lasts 15 minutes). Start again in Orchestra AI.', 'orchestra-ai-site-connector');
                break;
            default:
                $message = __('Orchestra AI refused this authorization request.', 'orchestra-ai-site-connector');
        }

        return new WP_Error('orchestra_request', $message);
    }
    $data = $result['data'];
    $name = sanitize_text_field((string) ($data['account']['name'] ?? ''));
    $email = sanitize_email((string) ($data['account']['email'] ?? ''));
    $level = (string) ($data['level'] ?? '');
    $host = strtolower(sanitize_text_field((string) ($data['site_host'] ?? '')));
    $expires = strtotime((string) ($data['expires_at'] ?? ''));
    if ($name === '' || $email === '' || ! in_array($level, ['read', 'draft', 'approve', 'publish'], true) || $host === '' || ! $expires) {
        return new WP_Error('orchestra_request', __('Orchestra AI sent an incomplete authorization request.', 'orchestra-ai-site-connector'));
    }
    if ($host !== strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST))) {
        /* translators: %s: site domain the request was made for */
        return new WP_Error('orchestra_request', sprintf(__('This authorization request was made for another site (%s), not this one.', 'orchestra-ai-site-connector'), $host));
    }
    if ($expires <= time()) {
        return new WP_Error('orchestra_request', __('This authorization request expired (it lasts 15 minutes). Start again in Orchestra AI.', 'orchestra-ai-site-connector'));
    }

    return ['name' => $name, 'email' => $email, 'level' => $level, 'max' => orchestra_ai_ceiling_for_level($level), 'host' => $host, 'expires' => $expires];
}

/** Nome do nível pedido no Orchestra. */
function orchestra_ai_level_label(string $level): string
{
    switch ($level) {
        case 'publish':
            return __('Read, create, edit and publish without asking', 'orchestra-ai-site-connector');
        case 'approve':
            return __('Drafts freely; publish and edit live content only after approval in Orchestra AI', 'orchestra-ai-site-connector');
        case 'draft':
            return __('Read and create drafts', 'orchestra-ai-site-connector');
        default:
            return __('Read only', 'orchestra-ai-site-connector');
    }
}

/** Contas do Orchestra (e-mails) já ligadas a este usuário do WordPress, fora a do pedido. */
function orchestra_ai_other_accounts(int $userId, string $email): array
{
    $emails = [];
    foreach (orchestra_ai_connections($userId) as $item) {
        $link = orchestra_ai_link((string) $item['uuid']);
        $other = $link ? (string) ($link['email'] ?? '') : '';
        if ($other !== '' && strtolower($other) !== strtolower($email)) {
            $emails[$other] = true;
        }
    }

    return array_keys($emails);
}

function orchestra_ai_is_post(): bool
{
    return isset($_SERVER['REQUEST_METHOD']) && strtoupper(sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD']))) === 'POST';
}

function orchestra_ai_admin_actions(): void
{
    if (! orchestra_ai_is_post() || ! current_user_can('edit_pages')) {
        return;
    }
    $do = isset($_POST['orchestra_ai_do']) ? sanitize_key(wp_unslash($_POST['orchestra_ai_do'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- cada ação confere o seu nonce logo abaixo
    if ($do === 'approve' || $do === 'reject') {
        orchestra_ai_consent_action($do);
    } elseif ($do === 'revoke' || $do === 'ceiling') {
        orchestra_ai_manage_action($do);
    }
    // "generate" fica na própria tela: o código aparece uma vez, naquela resposta.
}

/** Aprovar ou recusar um pedido. Confere o nonce, relê o pedido no Orchestra e só então age. */
function orchestra_ai_consent_action(string $do): void
{
    $id = orchestra_ai_request_id();
    if (! $id) {
        wp_die(esc_html__('Invalid authorization request.', 'orchestra-ai-site-connector'), 400);
    }
    check_admin_referer('orchestra_ai_consent_'.$id);
    $return = ORCHESTRA_AI_APP.'/fontes/wordpress/retorno?pedido='.rawurlencode($id);

    if ($do === 'reject') {
        orchestra_ai_app_call(rawurlencode($id).'/recusar', ['site_url' => home_url()]);
        wp_safe_redirect($return);
        exit;
    }

    $request = orchestra_ai_fetch_request($id);
    if (is_wp_error($request)) {
        orchestra_ai_flash('bad', $request->get_error_message());
        orchestra_ai_back();
    }
    $user = wp_get_current_user();
    if (! class_exists('WP_Application_Passwords') || ! wp_is_application_passwords_available_for_user($user)) {
        orchestra_ai_flash('bad', __('Application passwords are turned off on this site or for your user. They require HTTPS and may have been disabled by a security plugin.', 'orchestra-ai-site-connector'));
        orchestra_ai_back();
    }
    $ceiling = isset($_POST['ceiling']) ? sanitize_key(wp_unslash($_POST['ceiling'])) : '';
    if (! orchestra_ai_is_ceiling($ceiling)) {
        $ceiling = 'read';
    }
    if (orchestra_ai_ceiling_rank($ceiling) > orchestra_ai_ceiling_rank($request['max'])) {
        $ceiling = $request['max']; // nunca acima do que a conta pediu
    }

    $label = function_exists('mb_substr') ? mb_substr($request['name'], 0, 60) : substr($request['name'], 0, 60);
    $created = WP_Application_Passwords::create_new_application_password($user->ID, ['name' => ORCHESTRA_AI_CONSENT_PREFIX.$label]);
    if (is_wp_error($created)) {
        orchestra_ai_flash('bad', $created->get_error_message());
        orchestra_ai_back();
    }
    [$password, $item] = $created;
    $stored = orchestra_ai_save_link((string) $item['uuid'], [
        'name' => $request['name'], 'email' => $request['email'], 'request' => $id, 'user_id' => (int) $user->ID, 'ceiling' => $ceiling, 'created' => time(),
    ]);
    if (! $stored) {
        // Sem o limite gravado, a senha não fica no site.
        WP_Application_Passwords::delete_application_password($user->ID, (string) $item['uuid']);
        orchestra_ai_forget_link((string) $item['uuid']);
        orchestra_ai_flash('bad', __('Could not save the connection limit. Nothing was connected. Try again.', 'orchestra-ai-site-connector'));
        orchestra_ai_back();
    }

    $sent = orchestra_ai_app_call(rawurlencode($id).'/concluir', [
        'site_url' => home_url(), 'user_login' => $user->user_login, 'password' => $password, 'uuid' => (string) $item['uuid'],
        'ceiling' => $ceiling, 'plugin_version' => ORCHESTRA_AI_VERSION,
    ]);
    if (is_wp_error($sent) || $sent['status'] !== 200) {
        // O Orchestra não recebeu: a senha não fica solta no site.
        WP_Application_Passwords::delete_application_password($user->ID, (string) $item['uuid']);
        orchestra_ai_forget_link((string) $item['uuid']);
        orchestra_ai_flash('bad', is_wp_error($sent) ? $sent->get_error_message() : __('Orchestra AI did not accept the authorization. Nothing was connected. Start again in Orchestra AI.', 'orchestra-ai-site-connector'));
        orchestra_ai_back();
    }

    wp_safe_redirect($return);
    exit;
}

/** Revogar ou mudar o teto. Cada um revoga as suas; quem administra o site, qualquer uma. Só senhas do Orchestra. */
function orchestra_ai_manage_action(string $do): void
{
    check_admin_referer('orchestra_ai_manage');
    $uuid = isset($_POST['uuid']) ? sanitize_text_field(wp_unslash($_POST['uuid'])) : '';
    $owner = isset($_POST['user_id']) ? absint(wp_unslash($_POST['user_id'])) : 0;
    $mine = $owner === get_current_user_id();
    $admin = current_user_can('manage_options') && ($mine || current_user_can('edit_user', $owner));
    if (! $mine && ! $admin) {
        wp_die(esc_html__('You are not allowed to manage this connection.', 'orchestra-ai-site-connector'), 403);
    }
    $found = null;
    foreach (orchestra_ai_connections($owner) as $item) {
        if ($item['uuid'] === $uuid) {
            $found = $item;
        }
    }
    if (! $found) {
        orchestra_ai_flash('bad', __('Connection not found. It may have been revoked already.', 'orchestra-ai-site-connector'));
        orchestra_ai_back();
    }

    if ($do === 'revoke') {
        WP_Application_Passwords::delete_application_password($owner, $uuid);
        orchestra_ai_forget_link($uuid);
        orchestra_ai_flash('ok', __('Connection revoked. Orchestra AI no longer reaches the site with it.', 'orchestra-ai-site-connector'));
        orchestra_ai_back();
    }

    if (! $admin) {
        wp_die(esc_html__('Only site administrators can change a connection limit.', 'orchestra-ai-site-connector'), 403);
    }
    $ceiling = isset($_POST['ceiling']) ? sanitize_key(wp_unslash($_POST['ceiling'])) : '';
    if (! orchestra_ai_is_ceiling($ceiling)) {
        orchestra_ai_flash('bad', __('Choose a valid limit.', 'orchestra-ai-site-connector'));
        orchestra_ai_back();
    }
    $link = orchestra_ai_link($uuid) ?: ['name' => '', 'email' => '', 'request' => '', 'user_id' => $owner, 'created' => (int) ($found['created'] ?? time()), 'legacy' => true];
    $link['ceiling'] = $ceiling;
    orchestra_ai_save_link($uuid, $link);
    /* translators: %s: limit name, such as "Read only" */
    orchestra_ai_flash('ok', sprintf(__('Limit updated: %s. It applies from the next call.', 'orchestra-ai-site-connector'), orchestra_ai_ceiling_label($ceiling)));
    orchestra_ai_back();
}

/** Cria a senha de aplicativo e devolve o código de conexão (endereço do site, usuário e senha em um texto só). */
function orchestra_ai_create_code(WP_User $user)
{
    if (! class_exists('WP_Application_Passwords') || ! wp_is_application_passwords_available_for_user($user)) {
        return new WP_Error('orchestra_unavailable', __('Application passwords are turned off on this site or for your user. They require HTTPS and may have been disabled by a security plugin.', 'orchestra-ai-site-connector'));
    }
    $created = WP_Application_Passwords::create_new_application_password($user->ID, ['name' => ORCHESTRA_AI_PASSWORD_NAME]);
    if (is_wp_error($created)) {
        return $created;
    }
    // Sem conta identificada; o teto começa em "publicar" (como antes) e quem administra o site pode baixar depois.
    orchestra_ai_save_link((string) $created[1]['uuid'], ['name' => '', 'email' => '', 'request' => '', 'user_id' => (int) $user->ID, 'ceiling' => 'publish', 'created' => time(), 'via' => 'code']);
    $payload = wp_json_encode(['u' => home_url(), 'n' => $user->user_login, 'p' => $created[0]]);

    return 'orq1.'.rtrim(strtr(base64_encode($payload), '+/', '-_'), '='); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- formato do código de conexão (base64url), lido pelo Orchestra AI
}

function orchestra_ai_date($timestamp): string
{
    return $timestamp ? wp_date(get_option('date_format').' '.get_option('time_format'), (int) $timestamp) : __('never', 'orchestra-ai-site-connector');
}

function orchestra_ai_admin_page(): void
{
    if (! current_user_can('edit_pages')) {
        wp_die(esc_html__('You are not allowed to open this page.', 'orchestra-ai-site-connector'), 403);
    }
    $user = wp_get_current_user();
    $code = null;
    $error = null;
    $flash = get_transient('orchestra_ai_notice_'.get_current_user_id());
    if ($flash) {
        delete_transient('orchestra_ai_notice_'.get_current_user_id());
    }

    if (orchestra_ai_is_post() && isset($_POST['orchestra_ai_do']) && sanitize_key(wp_unslash($_POST['orchestra_ai_do'])) === 'generate') { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce conferido na linha seguinte
        check_admin_referer('orchestra_ai_action');
        $result = orchestra_ai_create_code($user);
        if (is_wp_error($result)) {
            $error = $result->get_error_message();
        } else {
            $code = $result;
        }
    }

    $requestId = orchestra_ai_request_id();
    $request = $requestId ? orchestra_ai_fetch_request($requestId) : null;
    $admin = current_user_can('manage_options');
    $connections = $admin ? orchestra_ai_all_connections() : orchestra_ai_connections((int) $user->ID);
    $available = class_exists('WP_Application_Passwords') && wp_is_application_passwords_available_for_user($user);
    $builders = function_exists('orchestra_ai_builders') ? orchestra_ai_builders() : [];
    $connectUrl = ORCHESTRA_AI_APP.'/fontes/wordpress';
    ?>
    <div class="wrap orq">
        <header class="orq-hero">
            <img src="<?php echo esc_url(plugins_url('assets/icon.svg', ORCHESTRA_AI_FILE)); ?>" alt="" width="56" height="56" />
            <div>
                <p class="orq-eyebrow"><?php /* translators: %s: plugin version */ echo esc_html(sprintf(__('Plugin %s', 'orchestra-ai-site-connector'), ORCHESTRA_AI_VERSION)); ?></p>
                <h1>Orchestra AI</h1>
                <p class="orq-lead"><?php esc_html_e('Connect this site to your AI assistant. You decide what it can do, and you can revoke access at any time.', 'orchestra-ai-site-connector'); ?></p>
            </div>
            <span class="orq-pill <?php echo $connections ? 'is-on' : ''; ?>"><?php echo $connections ? esc_html__('Connected', 'orchestra-ai-site-connector') : esc_html__('Not connected yet', 'orchestra-ai-site-connector'); ?></span>
        </header>

        <?php if ($error) { ?><div class="orq-notice is-bad" role="alert"><?php echo esc_html($error); ?></div><?php } ?>
        <?php if (is_array($flash) && isset($flash['text'])) { ?><div class="orq-notice <?php echo ($flash['type'] ?? '') === 'ok' ? 'is-ok' : 'is-bad'; ?>" role="<?php echo ($flash['type'] ?? '') === 'ok' ? 'status' : 'alert'; ?>"><?php echo esc_html((string) $flash['text']); ?></div><?php } ?>

        <?php if ($requestId) {
            orchestra_ai_consent_screen($requestId, $request, $user, $available);

            return;
        } ?>

        <?php if ($code) { ?>
            <section class="orq-card orq-code" aria-labelledby="orq-code-title">
                <h2 id="orq-code-title"><?php esc_html_e('Your connection code', 'orchestra-ai-site-connector'); ?></h2>
                <p><?php esc_html_e('Copy it now. For security it is shown only this once and the plugin does not keep a copy.', 'orchestra-ai-site-connector'); ?></p>
                <textarea id="orq-code" readonly rows="3" spellcheck="false" autocomplete="off"><?php echo esc_textarea($code); ?></textarea>
                <div class="orq-actions">
                    <button type="button" class="orq-btn is-primary" id="orq-copy"><?php esc_html_e('Copy code', 'orchestra-ai-site-connector'); ?></button>
                    <a class="orq-btn" href="<?php echo esc_url($connectUrl); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Open Orchestra AI', 'orchestra-ai-site-connector'); ?></a>
                </div>
                <p class="orq-small"><?php esc_html_e('In Orchestra AI, paste it in the "Connection code" field and choose what the AI can do. Do not email this code or paste it into a chat with the AI.', 'orchestra-ai-site-connector'); ?></p>
            </section>
        <?php } ?>

        <div class="orq-grid">
            <section class="orq-card" aria-labelledby="orq-connect-title">
                <h2 id="orq-connect-title"><?php echo $connections ? esc_html__('Connect another account', 'orchestra-ai-site-connector') : esc_html__('Connect in three steps', 'orchestra-ai-site-connector'); ?></h2>
                <ol class="orq-steps">
                    <li><?php esc_html_e('In Orchestra AI, open the WordPress connector and choose "Authorize on the site".', 'orchestra-ai-site-connector'); ?></li>
                    <li><?php esc_html_e('You come back to this screen, see which Orchestra AI account is asking and choose the limit.', 'orchestra-ai-site-connector'); ?></li>
                    <li><?php /* translators: %s: WordPress username */ echo esc_html(sprintf(__('Approve. The connection uses your user (%s) and never goes beyond your permissions or the limit you chose.', 'orchestra-ai-site-connector'), $user->user_login)); ?></li>
                </ol>
                <a class="orq-btn is-primary" href="<?php echo esc_url($connectUrl); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Open Orchestra AI', 'orchestra-ai-site-connector'); ?></a>
                <p class="orq-small"><?php esc_html_e('We recommend one WordPress user per person, so the site shows who did what.', 'orchestra-ai-site-connector'); ?></p>

                <details class="orq-more" <?php echo $code || $error ? 'open' : ''; ?>>
                    <summary><?php esc_html_e('Another way to connect', 'orchestra-ai-site-connector'); ?></summary>
                    <p><?php esc_html_e('Generate a connection code and paste it in Orchestra AI. The code does not say which Orchestra AI account uses it, so prefer the authorization above.', 'orchestra-ai-site-connector'); ?></p>
                    <?php if ($available) { ?>
                        <form method="post">
                            <?php wp_nonce_field('orchestra_ai_action'); ?>
                            <input type="hidden" name="orchestra_ai_do" value="generate" />
                            <button type="submit" class="orq-btn"><?php esc_html_e('Generate connection code', 'orchestra-ai-site-connector'); ?></button>
                        </form>
                    <?php } else { ?>
                        <div class="orq-notice is-bad"><?php esc_html_e('Application passwords are turned off on this site or for your user. They require HTTPS and may have been disabled by a security plugin.', 'orchestra-ai-site-connector'); ?></div>
                    <?php } ?>
                </details>
            </section>

            <section class="orq-card" aria-labelledby="orq-sees-title">
                <h2 id="orq-sees-title"><?php esc_html_e('What the assistant can see', 'orchestra-ai-site-connector'); ?></h2>
                <ul class="orq-list">
                    <li><?php esc_html_e('Theme colors, fonts, spacing and widths, to follow the site style.', 'orchestra-ai-site-connector'); ?></li>
                    <li><?php esc_html_e('The page as visitors get it, with headings in order and images without alternative text.', 'orchestra-ai-site-connector'); ?></li>
                    <li><?php echo $builders
                        /* translators: %s: comma separated list of page builders */
                        ? esc_html(sprintf(__('How each page is built (%s detected).', 'orchestra-ai-site-connector'), implode(', ', $builders)))
                        : esc_html__('How each page is built.', 'orchestra-ai-site-connector'); ?></li>
                    <li><?php esc_html_e('Where a text appears on the site, without changing anything.', 'orchestra-ai-site-connector'); ?></li>
                </ul>
                <p class="orq-small"><?php esc_html_e('Creating and editing content follows the level chosen in Orchestra AI and never goes beyond the limit set here.', 'orchestra-ai-site-connector'); ?></p>
            </section>
        </div>

        <section class="orq-card" aria-labelledby="orq-list-title">
            <h2 id="orq-list-title"><?php echo $admin ? esc_html__('Orchestra AI connections on this site', 'orchestra-ai-site-connector') : esc_html__('Your Orchestra AI connections', 'orchestra-ai-site-connector'); ?></h2>
            <?php if ($admin) { ?><p class="orq-small"><?php esc_html_e('As a site administrator you see the connections of every user and can revoke them or lower their limit.', 'orchestra-ai-site-connector'); ?></p><?php } ?>
            <?php if ($connections) { ?>
                <div class="orq-table-wrap">
                <table class="orq-table">
                    <thead><tr>
                        <th><?php esc_html_e('Orchestra AI account', 'orchestra-ai-site-connector'); ?></th>
                        <th><?php esc_html_e('WordPress user', 'orchestra-ai-site-connector'); ?></th>
                        <th><?php esc_html_e('Limit', 'orchestra-ai-site-connector'); ?></th>
                        <th><?php esc_html_e('Created', 'orchestra-ai-site-connector'); ?></th>
                        <th><?php esc_html_e('Last used', 'orchestra-ai-site-connector'); ?></th>
                        <th><?php esc_html_e('Last IP', 'orchestra-ai-site-connector'); ?></th>
                        <th><span class="screen-reader-text"><?php esc_html_e('Actions', 'orchestra-ai-site-connector'); ?></span></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($connections as $item) {
                        $link = orchestra_ai_link((string) $item['uuid']);
                        $owner = get_userdata((int) $item['user_id']);
                        $ceiling = $link && orchestra_ai_is_ceiling($link['ceiling'] ?? null) ? (string) $link['ceiling'] : null;
                        $canManage = (int) $item['user_id'] === (int) $user->ID || ($admin && current_user_can('edit_user', (int) $item['user_id']));
                        ?>
                        <tr>
                            <td>
                                <?php if ($link && ! empty($link['email'])) { ?>
                                    <strong><?php echo esc_html((string) $link['name']); ?></strong><br /><span class="orq-small"><?php echo esc_html((string) $link['email']); ?></span>
                                <?php } elseif ($link && ($link['via'] ?? '') === 'code') { ?>
                                    <em><?php esc_html_e('connection code, no identification', 'orchestra-ai-site-connector'); ?></em>
                                <?php } else { ?>
                                    <em><?php esc_html_e('older connection, no identification', 'orchestra-ai-site-connector'); ?></em>
                                <?php } ?>
                            </td>
                            <td><?php echo esc_html($owner ? $owner->user_login : '#'.(int) $item['user_id']); ?></td>
                            <td>
                                <?php if ($admin && $canManage) { ?>
                                    <form method="post" class="orq-inline">
                                        <?php wp_nonce_field('orchestra_ai_manage'); ?>
                                        <input type="hidden" name="orchestra_ai_do" value="ceiling" />
                                        <input type="hidden" name="uuid" value="<?php echo esc_attr((string) $item['uuid']); ?>" />
                                        <input type="hidden" name="user_id" value="<?php echo esc_attr((string) (int) $item['user_id']); ?>" />
                                        <label class="screen-reader-text" for="orq-ceiling-<?php echo esc_attr((string) $item['uuid']); ?>"><?php esc_html_e('Limit', 'orchestra-ai-site-connector'); ?></label>
                                        <select id="orq-ceiling-<?php echo esc_attr((string) $item['uuid']); ?>" name="ceiling">
                                            <?php if (! $ceiling) { ?><option value="" selected disabled><?php esc_html_e('No limit (user permissions)', 'orchestra-ai-site-connector'); ?></option><?php } ?>
                                            <?php foreach (ORCHESTRA_AI_CEILINGS as $option) { ?>
                                                <option value="<?php echo esc_attr($option); ?>" <?php selected($ceiling, $option); ?>><?php echo esc_html(orchestra_ai_ceiling_label($option)); ?></option>
                                            <?php } ?>
                                        </select>
                                        <button type="submit" class="orq-btn is-small"><?php esc_html_e('Save', 'orchestra-ai-site-connector'); ?></button>
                                    </form>
                                <?php } else { ?>
                                    <?php echo esc_html($ceiling ? orchestra_ai_ceiling_label($ceiling) : __('No limit (user permissions)', 'orchestra-ai-site-connector')); ?>
                                <?php } ?>
                            </td>
                            <td><?php echo esc_html(orchestra_ai_date($item['created'] ?? 0)); ?></td>
                            <td><?php echo esc_html(orchestra_ai_date($item['last_used'] ?? 0)); ?></td>
                            <td><?php echo esc_html(! empty($item['last_ip']) ? (string) $item['last_ip'] : __('no record', 'orchestra-ai-site-connector')); ?></td>
                            <td>
                                <?php if ($canManage) { ?>
                                    <form method="post">
                                        <?php wp_nonce_field('orchestra_ai_manage'); ?>
                                        <input type="hidden" name="orchestra_ai_do" value="revoke" />
                                        <input type="hidden" name="uuid" value="<?php echo esc_attr((string) $item['uuid']); ?>" />
                                        <input type="hidden" name="user_id" value="<?php echo esc_attr((string) (int) $item['user_id']); ?>" />
                                        <button type="submit" class="orq-btn is-danger"><?php esc_html_e('Revoke', 'orchestra-ai-site-connector'); ?></button>
                                    </form>
                                <?php } ?>
                            </td>
                        </tr>
                    <?php } ?>
                    </tbody>
                </table>
                </div>
                <p class="orq-small"><?php esc_html_e('Revoking cuts access immediately. To use it again, authorize again from Orchestra AI.', 'orchestra-ai-site-connector'); ?></p>
            <?php } else { ?>
                <p class="orq-empty"><?php esc_html_e('No connections yet.', 'orchestra-ai-site-connector'); ?></p>
            <?php } ?>
        </section>
    </div>
    <?php
}

/** Tela de consentimento: quem pede, como qual usuário, o nível pedido e o teto que a pessoa escolhe. */
function orchestra_ai_consent_screen(string $id, $request, WP_User $user, bool $available): void
{
    $action = admin_url('admin.php?page=orchestra-ai&orchestra_request='.rawurlencode($id));
    ?>
    <section class="orq-card orq-consent" aria-labelledby="orq-consent-title">
        <h2 id="orq-consent-title"><?php esc_html_e('Authorize Orchestra AI', 'orchestra-ai-site-connector'); ?></h2>
        <?php if (is_wp_error($request)) { ?>
            <div class="orq-notice is-bad" role="alert"><?php echo esc_html($request->get_error_message()); ?></div>
            <div class="orq-actions">
                <a class="orq-btn" href="<?php echo esc_url(admin_url('admin.php?page=orchestra-ai')); ?>"><?php esc_html_e('Back to Orchestra AI settings', 'orchestra-ai-site-connector'); ?></a>
                <a class="orq-btn" href="<?php echo esc_url(ORCHESTRA_AI_APP.'/fontes/wordpress'); ?>"><?php esc_html_e('Start again in Orchestra AI', 'orchestra-ai-site-connector'); ?></a>
            </div>
        <?php } else {
            $others = orchestra_ai_other_accounts((int) $user->ID, $request['email']);
            ?>
            <p class="orq-ask"><?php
                echo wp_kses(sprintf(
                    /* translators: 1: Orchestra AI account name, 2: account email, 3: WordPress username */
                    __('The Orchestra AI account %1$s (%2$s) wants to access this site as you (%3$s).', 'orchestra-ai-site-connector'),
                    '<strong>'.esc_html($request['name']).'</strong>', '<strong>'.esc_html($request['email']).'</strong>', '<strong>'.esc_html($user->user_login).'</strong>'
                ), ['strong' => []]);
            ?></p>
            <p><?php /* translators: %s: level name */ echo esc_html(sprintf(__('Requested level: %s.', 'orchestra-ai-site-connector'), orchestra_ai_level_label($request['level']))); ?></p>
            <p class="orq-small"><?php
                /* translators: 1: site domain, 2: date and time */
                echo esc_html(sprintf(__('Request for %1$s, valid until %2$s. Did not start this yourself? Decline.', 'orchestra-ai-site-connector'), $request['host'], wp_date(get_option('time_format'), $request['expires'])));
            ?></p>

            <?php if ($others) { ?>
                <div class="orq-notice is-warn" role="status"><?php
                    /* translators: %s: comma separated emails */
                    echo esc_html(sprintf(__('Your WordPress user is already connected to other Orchestra AI accounts (%s). We recommend one WordPress user per person, so the site shows who did what.', 'orchestra-ai-site-connector'), implode(', ', $others)));
                ?></div>
            <?php } ?>
            <?php if (! $available) { ?>
                <div class="orq-notice is-bad" role="alert"><?php esc_html_e('Application passwords are turned off on this site or for your user. They require HTTPS and may have been disabled by a security plugin.', 'orchestra-ai-site-connector'); ?></div>
            <?php } ?>

            <form method="post" action="<?php echo esc_url($action); ?>" class="orq-consent-form">
                <?php wp_nonce_field('orchestra_ai_consent_'.$id); ?>
                <?php if ($available) { ?>
                    <fieldset>
                        <legend><?php esc_html_e('What the AI may do on this site at most', 'orchestra-ai-site-connector'); ?></legend>
                        <?php foreach (ORCHESTRA_AI_CEILINGS as $option) {
                            if (orchestra_ai_ceiling_rank($option) > orchestra_ai_ceiling_rank($request['max'])) {
                                continue;
                            } ?>
                            <label class="orq-choice"><input type="radio" name="ceiling" value="<?php echo esc_attr($option); ?>" <?php checked($option, $request['max']); ?> /> <span><?php echo esc_html(orchestra_ai_ceiling_label($option)); ?></span></label>
                        <?php } ?>
                        <p class="orq-small"><?php esc_html_e('This limit is enforced by WordPress itself. Only a site administrator can change it later, on this screen.', 'orchestra-ai-site-connector'); ?></p>
                    </fieldset>
                <?php } ?>
                <div class="orq-actions">
                    <?php if ($available) { ?><button type="submit" name="orchestra_ai_do" value="approve" class="orq-btn is-primary"><?php esc_html_e('Approve', 'orchestra-ai-site-connector'); ?></button><?php } ?>
                    <button type="submit" name="orchestra_ai_do" value="reject" class="orq-btn"><?php esc_html_e('Decline', 'orchestra-ai-site-connector'); ?></button>
                </div>
            </form>
        <?php } ?>
    </section>
    </div>
    <?php
}
