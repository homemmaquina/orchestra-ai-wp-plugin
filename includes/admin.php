<?php
/**
 * Tela do Orchestra AI no painel do WordPress: gera o código de conexão e lista as conexões ativas.
 *
 * O código é uma senha de aplicativo do WordPress, criada aqui no servidor para o usuário logado.
 * Assim a conexão funciona mesmo em hospedagens que bloqueiam a rota de usuários da API.
 * O plugin não guarda o código: ele aparece uma vez, nesta resposta, e nunca vai para a URL.
 */

if (! defined('ABSPATH')) {
    exit;
}

const ORCHESTRA_AI_PASSWORD_NAME = 'Orchestra AI';

add_action('admin_menu', function () {
    $icon = 'data:image/svg+xml;base64,'.base64_encode((string) file_get_contents(dirname(ORCHESTRA_AI_FILE).'/assets/icon.svg'));
    add_menu_page('Orchestra AI', 'Orchestra AI', 'edit_pages', 'orchestra-ai', 'orchestra_ai_admin_page', $icon, 81);
});

add_action('admin_enqueue_scripts', function ($hook) {
    if ($hook === 'toplevel_page_orchestra-ai') {
        wp_enqueue_style('orchestra-ai-admin', plugins_url('assets/admin.css', ORCHESTRA_AI_FILE), [], ORCHESTRA_AI_VERSION);
    }
});

add_filter('plugin_action_links_'.plugin_basename(ORCHESTRA_AI_FILE), function (array $links) {
    array_unshift($links, '<a href="'.esc_url(admin_url('admin.php?page=orchestra-ai')).'">Conectar</a>');

    return $links;
});

/** Senhas de aplicativo deste usuário criadas pelo plugin. */
function orchestra_ai_connections(int $userId): array
{
    if (! class_exists('WP_Application_Passwords')) {
        return [];
    }

    return array_values(array_filter((array) WP_Application_Passwords::get_user_application_passwords($userId), fn ($item) => ($item['name'] ?? '') === ORCHESTRA_AI_PASSWORD_NAME));
}

/** Cria a senha de aplicativo e devolve o código de conexão (endereço do site, usuário e senha em um texto só). */
function orchestra_ai_create_code(WP_User $user)
{
    if (! class_exists('WP_Application_Passwords') || ! wp_is_application_passwords_available_for_user($user)) {
        return new WP_Error('orchestra_unavailable', 'As senhas de aplicativo estão desativadas neste site ou para o seu usuário. Elas exigem HTTPS e podem ter sido desligadas por um plugin de segurança.');
    }
    $created = WP_Application_Passwords::create_new_application_password($user->ID, ['name' => ORCHESTRA_AI_PASSWORD_NAME]);
    if (is_wp_error($created)) {
        return $created;
    }
    $payload = wp_json_encode(['u' => home_url(), 'n' => $user->user_login, 'p' => $created[0]]);

    return 'orq1.'.rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
}

function orchestra_ai_admin_page(): void
{
    if (! current_user_can('edit_pages')) {
        wp_die('Sem permissão.');
    }
    $user = wp_get_current_user();
    $code = null;
    $notice = null;
    $error = null;

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        check_admin_referer('orchestra_ai_action');
        $action = isset($_POST['orchestra_ai_do']) ? sanitize_key(wp_unslash($_POST['orchestra_ai_do'])) : '';
        if ($action === 'generate') {
            $result = orchestra_ai_create_code($user);
            if (is_wp_error($result)) {
                $error = $result->get_error_message();
            } else {
                $code = $result;
            }
        } elseif ($action === 'revoke' && isset($_POST['uuid'])) {
            $uuid = sanitize_text_field(wp_unslash($_POST['uuid']));
            // Só revoga senha criada por este plugin para o próprio usuário.
            foreach (orchestra_ai_connections($user->ID) as $item) {
                if ($item['uuid'] === $uuid) {
                    WP_Application_Passwords::delete_application_password($user->ID, $uuid);
                    $notice = 'Conexão revogada. O Orchestra AI não acessa mais o site com aquele código.';
                }
            }
        }
    }

    $connections = orchestra_ai_connections($user->ID);
    $available = class_exists('WP_Application_Passwords') && wp_is_application_passwords_available_for_user($user);
    $builders = function_exists('orchestra_ai_builders') ? orchestra_ai_builders() : [];
    $connectUrl = ORCHESTRA_AI_APP.'/fontes/wordpress';
    $date = fn ($timestamp) => $timestamp ? wp_date(get_option('date_format').' '.get_option('time_format'), (int) $timestamp) : 'nunca';
    ?>
    <div class="wrap orq">
        <header class="orq-hero">
            <img src="<?php echo esc_url(plugins_url('assets/icon.svg', ORCHESTRA_AI_FILE)); ?>" alt="" width="56" height="56" />
            <div>
                <p class="orq-eyebrow">Plugin <?php echo esc_html(ORCHESTRA_AI_VERSION); ?></p>
                <h1>Orchestra AI</h1>
                <p class="orq-lead">Ligue este site ao seu assistente de IA. Você decide o que ele pode fazer, e nada vai ao ar sem a sua aprovação.</p>
            </div>
            <span class="orq-pill <?php echo $connections ? 'is-on' : ''; ?>"><?php echo $connections ? 'Conectado' : 'Ainda não conectado'; ?></span>
        </header>

        <?php if ($error) { ?><div class="orq-notice is-bad" role="alert"><?php echo esc_html($error); ?></div><?php } ?>
        <?php if ($notice) { ?><div class="orq-notice is-ok" role="status"><?php echo esc_html($notice); ?></div><?php } ?>

        <?php if ($code) { ?>
            <section class="orq-card orq-code" aria-labelledby="orq-code-title">
                <h2 id="orq-code-title">Seu código de conexão</h2>
                <p>Copie agora. Por segurança ele aparece só desta vez e o plugin não guarda uma cópia.</p>
                <textarea id="orq-code" readonly rows="3" spellcheck="false" autocomplete="off" onclick="this.select()"><?php echo esc_textarea($code); ?></textarea>
                <div class="orq-actions">
                    <button type="button" class="orq-btn is-primary" id="orq-copy">Copiar código</button>
                    <a class="orq-btn" href="<?php echo esc_url($connectUrl); ?>" target="_blank" rel="noopener noreferrer">Abrir o Orchestra AI</a>
                </div>
                <p class="orq-small">No Orchestra AI, cole no campo “Código de conexão” e escolha o que a IA pode fazer. Não envie este código por e-mail nem cole em conversa com a IA.</p>
            </section>
            <script>
                document.getElementById('orq-copy').addEventListener('click', function () {
                    var field = document.getElementById('orq-code');
                    field.select();
                    var done = function () { document.getElementById('orq-copy').textContent = 'Copiado'; };
                    if (navigator.clipboard) { navigator.clipboard.writeText(field.value).then(done); } else { document.execCommand('copy'); done(); }
                });
            </script>
        <?php } ?>

        <div class="orq-grid">
            <section class="orq-card" aria-labelledby="orq-connect-title">
                <h2 id="orq-connect-title"><?php echo $connections ? 'Conectar de novo' : 'Conectar em três passos'; ?></h2>
                <ol class="orq-steps">
                    <li><strong>Gere o código</strong> aqui embaixo. Ele vale para o seu usuário (<?php echo esc_html($user->user_login); ?>) e tem as mesmas permissões que você.</li>
                    <li><strong>Cole no Orchestra AI</strong>, na página do conector WordPress.</li>
                    <li><strong>Escolha o nível</strong>: só ler, criar rascunhos, publicar com a sua aprovação ou publicar direto.</li>
                </ol>
                <?php if ($available) { ?>
                    <form method="post">
                        <?php wp_nonce_field('orchestra_ai_action'); ?>
                        <input type="hidden" name="orchestra_ai_do" value="generate" />
                        <button type="submit" class="orq-btn is-primary">Gerar código de conexão</button>
                    </form>
                <?php } else { ?>
                    <div class="orq-notice is-bad">As senhas de aplicativo estão desativadas neste site ou para o seu usuário. Elas exigem HTTPS e podem ter sido desligadas por um plugin de segurança.</div>
                <?php } ?>
            </section>

            <section class="orq-card" aria-labelledby="orq-sees-title">
                <h2 id="orq-sees-title">O que o assistente passa a enxergar</h2>
                <ul class="orq-list">
                    <li>Cores, fontes, espaçamentos e larguras do tema, para seguir o padrão do site.</li>
                    <li>A página como o visitante recebe, com títulos em ordem e imagens sem texto alternativo.</li>
                    <li>Como cada página é montada<?php echo $builders ? ' ('.esc_html(implode(', ', $builders)).' detectados)' : ''; ?>.</li>
                    <li>Onde um texto aparece no site, sem alterar nada.</li>
                </ul>
                <p class="orq-small">As rotas do plugin só leem. Criar e editar conteúdo segue o nível que você escolher no Orchestra AI.</p>
            </section>
        </div>

        <section class="orq-card" aria-labelledby="orq-list-title">
            <h2 id="orq-list-title">Conexões do seu usuário</h2>
            <?php if ($connections) { ?>
                <table class="orq-table">
                    <thead><tr><th>Criada em</th><th>Último uso</th><th>Último IP</th><th><span class="screen-reader-text">Ação</span></th></tr></thead>
                    <tbody>
                    <?php foreach ($connections as $item) { ?>
                        <tr>
                            <td><?php echo esc_html($date($item['created'] ?? 0)); ?></td>
                            <td><?php echo esc_html($date($item['last_used'] ?? 0)); ?></td>
                            <td><?php echo esc_html($item['last_ip'] ?? 'sem registro'); ?></td>
                            <td>
                                <form method="post">
                                    <?php wp_nonce_field('orchestra_ai_action'); ?>
                                    <input type="hidden" name="orchestra_ai_do" value="revoke" />
                                    <input type="hidden" name="uuid" value="<?php echo esc_attr($item['uuid']); ?>" />
                                    <button type="submit" class="orq-btn is-danger">Revogar</button>
                                </form>
                            </td>
                        </tr>
                    <?php } ?>
                    </tbody>
                </table>
                <p class="orq-small">Revogar corta o acesso na hora. Para voltar a usar, gere um código novo.</p>
            <?php } else { ?>
                <p class="orq-empty">Nenhuma conexão ainda. Gere um código para começar.</p>
            <?php } ?>
        </section>
    </div>
    <?php
}
