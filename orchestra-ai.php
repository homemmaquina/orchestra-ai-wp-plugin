<?php
/**
 * Plugin Name:       Orchestra AI by Homem Máquina
 * Plugin URI:        https://askorchestra.com
 * Description:       Connects your site to Orchestra AI. You approve each account in the dashboard, set a limit for what the AI may do and revoke access at any time.
 * Version:           0.4.0
 * Requires at least: 5.9
 * Requires PHP:      7.4
 * Author:            Homem Máquina
 * Author URI:        https://askorchestra.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       orchestra-ai
 * Domain Path:       /languages
 */

/*
 * Orchestra AI is free software: you can redistribute it and/or modify it under the terms of the GNU General Public
 * License as published by the Free Software Foundation, either version 2 of the License, or (at your option) any later
 * version. It is distributed WITHOUT ANY WARRANTY; see the GNU General Public License for more details.
 */

defined('ABSPATH') || exit;

define('ORCHESTRA_AI_VERSION', '0.4.0');
define('ORCHESTRA_AI_FILE', __FILE__);
// Endereço do Orchestra AI: pedidos de autorização (leitura, conclusão, recusa) e a volta do navegador.
// Pode ser trocado no wp-config.php (ex.: ambiente de testes do Orchestra); o padrão é a produção.
if (! defined('ORCHESTRA_AI_APP')) {
    define('ORCHESTRA_AI_APP', 'https://askorchestra.com');
}

add_action('init', function () {
    load_plugin_textdomain('orchestra-ai', false, dirname(plugin_basename(ORCHESTRA_AI_FILE)).'/languages');
});

require_once __DIR__.'/includes/links.php';
if (is_admin()) {
    require_once __DIR__.'/includes/admin.php';
}
require_once __DIR__.'/includes/elementor.php';

/**
 * Rota pública do plugin: só diz que ele está ativo, a versão e os endereços do próprio site. Sem senha e sem dado
 * de usuário. O Orchestra AI usa para conferir o plugin antes de mandar a pessoa para a tela de autorização.
 */
add_action('rest_api_init', function () {
    register_rest_route('orchestra-ai/v1', '/ping', [
        'methods' => 'GET',
        'callback' => function () {
            return ['plugin' => 'orchestra-ai', 'version' => ORCHESTRA_AI_VERSION, 'home_url' => home_url(), 'admin_url' => admin_url('admin.php')];
        },
        'permission_callback' => '__return_true',
    ]);
});

/**
 * Todas as rotas ficam em /wp-json/orchestra/v1, exigem usuário autenticado (senha de aplicativo)
 * e conferem a permissão do WordPress para cada dado. As rotas só leem, com uma exceção: a de páginas do Elementor também grava,
 * pelo próprio Elementor e só no que o usuário pode editar. Fora isso, o plugin cria apenas, a pedido da pessoa
 * na tela do painel, a senha de aplicativo usada na conexão.
 */
add_action('rest_api_init', function () {
    $route = function (string $path, callable $callback, callable $permission, array $args = []) {
        register_rest_route('orchestra/v1', $path, [
            'methods' => 'GET', 'callback' => $callback, 'permission_callback' => $permission, 'args' => $args,
        ]);
    };
    $can = fn (string $capability) => fn () => current_user_can($capability);
    $canEditPost = fn (WP_REST_Request $request) => current_user_can('edit_post', (int) $request['id']);
    $id = ['id' => ['required' => true, 'validate_callback' => fn ($value) => is_numeric($value) && (int) $value > 0]];

    $route('/info', 'orchestra_ai_info', $can('edit_posts'));
    $route('/design', 'orchestra_ai_design', $can('edit_posts'));
    $route('/rendered/(?P<id>\d+)', 'orchestra_ai_rendered', $canEditPost, $id);
    $route('/structure/(?P<id>\d+)', 'orchestra_ai_structure', $canEditPost, $id);
    $route('/search', 'orchestra_ai_search', $can('edit_others_posts'), ['term' => ['required' => true, 'sanitize_callback' => 'sanitize_text_field']]);
    $route('/options', 'orchestra_ai_options', $can('manage_options'));

    // Elementor: a leitura segue a mesma regra das outras rotas; a gravação exige poder editar o item e passa pelo próprio Elementor.
    $route('/elementor/(?P<id>\d+)', 'orchestra_ai_elementor_read', $canEditPost, $id);
    register_rest_route('orchestra/v1', '/elementor/(?P<id>\d+)', [
        'methods' => 'POST', 'callback' => 'orchestra_ai_elementor_write', 'permission_callback' => $canEditPost, 'args' => $id,
    ]);
});

/** Versões, tema, construtor de páginas e sinais básicos de saúde do site. */
function orchestra_ai_info(): array
{
    global $wp_version;
    $theme = wp_get_theme();
    if (! function_exists('get_plugins')) {
        require_once ABSPATH.'wp-admin/includes/plugin.php';
    }
    $active = (array) get_option('active_plugins', []);
    $plugins = [];
    if (current_user_can('activate_plugins')) {
        foreach (get_plugins() as $file => $data) {
            $plugins[] = ['plugin' => $file, 'name' => $data['Name'], 'version' => $data['Version'], 'active' => in_array($file, $active, true)];
        }
    }

    return [
        'orchestra_plugin' => ORCHESTRA_AI_VERSION,
        'wordpress' => $wp_version,
        'php' => PHP_VERSION,
        'locale' => get_locale(),
        'https' => is_ssl(),
        'multisite' => is_multisite(),
        'pretty_permalinks' => (bool) get_option('permalink_structure'),
        'debug_display' => defined('WP_DEBUG') && WP_DEBUG && defined('WP_DEBUG_DISPLAY') && WP_DEBUG_DISPLAY,
        'theme' => [
            'name' => $theme->get('Name'), 'version' => $theme->get('Version'), 'stylesheet' => $theme->get_stylesheet(),
            'parent' => $theme->parent() ? $theme->parent()->get('Name') : null,
            'block_theme' => function_exists('wp_is_block_theme') && wp_is_block_theme(),
        ],
        'builders' => orchestra_ai_builders(),
        'plugins' => $plugins,
        'counts' => ['pages' => (int) wp_count_posts('page')->publish, 'posts' => (int) wp_count_posts('post')->publish],
    ];
}

/** Construtores de páginas e plugins que mudam a forma de editar. */
function orchestra_ai_builders(): array
{
    return array_keys(array_filter([
        'elementor' => defined('ELEMENTOR_VERSION'),
        'elementor-pro' => defined('ELEMENTOR_PRO_VERSION'),
        'divi' => defined('ET_BUILDER_VERSION'),
        'wpbakery' => defined('WPB_VC_VERSION'),
        'beaver-builder' => class_exists('FLBuilder'),
        'bricks' => defined('BRICKS_VERSION'),
        'oxygen' => defined('CT_VERSION'),
        'woocommerce' => class_exists('WooCommerce'),
        'yoast' => defined('WPSEO_VERSION'),
        'rank-math' => defined('RANK_MATH_VERSION'),
    ]));
}

/** O que o tema define: cores, tamanhos de fonte, espaçamentos, larguras, modelos de página e padrões de bloco. */
function orchestra_ai_design(): array
{
    $settings = function_exists('wp_get_global_settings') ? wp_get_global_settings() : [];
    $flatten = function ($groups, array $keys) {
        $out = [];
        foreach ((array) $groups as $group) {
            foreach ((array) $group as $item) {
                if (is_array($item)) {
                    $out[] = array_intersect_key($item, array_flip($keys));
                }
            }
        }

        return array_slice($out, 0, 60);
    };
    $byOrigin = fn ($value) => isset($value['theme']) || isset($value['default']) || isset($value['custom']) ? $value : ['theme' => $value];

    $patterns = [];
    if (class_exists('WP_Block_Patterns_Registry')) {
        foreach (array_slice(WP_Block_Patterns_Registry::get_instance()->get_all_registered(), 0, 60) as $pattern) {
            $patterns[] = ['name' => $pattern['name'], 'title' => $pattern['title'] ?? '', 'categories' => $pattern['categories'] ?? []];
        }
    }
    $elementor = null;
    if (defined('ELEMENTOR_VERSION')) {
        $kit = (int) get_option('elementor_active_kit');
        $kitSettings = $kit ? (array) get_post_meta($kit, '_elementor_page_settings', true) : [];
        $elementor = [
            'container_width' => $kitSettings['container_width']['size'] ?? get_option('elementor_container_width'),
            'colors' => array_map(fn ($c) => ['id' => $c['_id'] ?? '', 'title' => $c['title'] ?? '', 'color' => $c['color'] ?? ''], array_merge((array) ($kitSettings['system_colors'] ?? []), (array) ($kitSettings['custom_colors'] ?? []))),
            'fonts' => array_map(fn ($t) => ['id' => $t['_id'] ?? '', 'title' => $t['title'] ?? '', 'family' => $t['typography_font_family'] ?? '', 'weight' => $t['typography_font_weight'] ?? '', 'size' => $t['typography_font_size'] ?? null],
                array_merge((array) ($kitSettings['system_typography'] ?? []), (array) ($kitSettings['custom_typography'] ?? []))),
        ];
    }

    return [
        'colors' => $flatten($byOrigin($settings['color']['palette'] ?? []), ['slug', 'name', 'color']),
        'font_sizes' => $flatten($byOrigin($settings['typography']['fontSizes'] ?? []), ['slug', 'name', 'size']),
        'font_families' => $flatten($byOrigin($settings['typography']['fontFamilies'] ?? []), ['slug', 'name', 'fontFamily']),
        'spacing' => $flatten($byOrigin($settings['spacing']['spacingSizes'] ?? []), ['slug', 'name', 'size']),
        'layout' => ['content_width' => $settings['layout']['contentSize'] ?? null, 'wide_width' => $settings['layout']['wideSize'] ?? null],
        'page_templates' => array_flip((array) wp_get_theme()->get_page_templates()),
        'block_patterns' => $patterns,
        'elementor' => $elementor,
        'menus' => array_map(fn ($menu) => ['id' => $menu->term_id, 'name' => $menu->name, 'items' => (int) $menu->count], wp_get_nav_menus()),
    ];
}

/** A página como o visitante recebe: HTML do conteúdo, títulos em ordem e imagens sem texto alternativo. */
function orchestra_ai_rendered(WP_REST_Request $request)
{
    $post = get_post((int) $request['id']);
    if (! $post) {
        return new WP_Error('orchestra_not_found', __('Item not found.', 'orchestra-ai'), ['status' => 404]);
    }
    $html = '';
    if (defined('ELEMENTOR_VERSION') && class_exists('\Elementor\Plugin') && get_post_meta($post->ID, '_elementor_edit_mode', true) === 'builder') {
        $html = (string) \Elementor\Plugin::instance()->frontend->get_builder_content_for_display($post->ID);
    }
    if ($html === '') {
        // Mostra a página como o visitante recebe: o conteúdo passa pelos filtros do próprio WordPress.
        // phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        setup_postdata($GLOBALS['post'] = $post);
        $html = (string) apply_filters('the_content', $post->post_content);
        // phpcs:enable
        wp_reset_postdata();
    }
    $html = (string) preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', '', $html);

    $outline = [];
    if (preg_match_all('#<h([1-6])\b[^>]*>(.*?)</h\1>#is', $html, $matches, PREG_SET_ORDER)) {
        foreach (array_slice($matches, 0, 80) as $match) {
            $outline[] = ['level' => (int) $match[1], 'text' => trim(wp_strip_all_tags($match[2]))];
        }
    }
    preg_match_all('#<img\b[^>]*>#i', $html, $images);
    $withoutAlt = count(array_filter($images[0], fn ($tag) => ! preg_match('#\balt\s*=\s*(["\'])\s*\S#i', $tag)));

    return [
        'id' => $post->ID, 'type' => $post->post_type, 'status' => $post->post_status, 'title' => get_the_title($post), 'link' => get_permalink($post),
        'template' => get_page_template_slug($post) ?: 'default',
        'outline' => $outline,
        'images' => ['total' => count($images[0]), 'without_alt' => $withoutAlt],
        'links' => preg_match_all('#<a\b[^>]*href=#i', $html),
        'html_chars' => strlen($html),
        'html' => function_exists('mb_strcut') ? mb_strcut($html, 0, 200000) : substr($html, 0, 200000),
    ];
}

/** Como a página é montada: qual construtor e a árvore de seções, sem o texto inteiro. */
function orchestra_ai_structure(WP_REST_Request $request)
{
    $post = get_post((int) $request['id']);
    if (! $post) {
        return new WP_Error('orchestra_not_found', __('Item not found.', 'orchestra-ai'), ['status' => 404]);
    }
    $builder = 'classic';
    $tree = [];

    if (get_post_meta($post->ID, '_elementor_edit_mode', true) === 'builder') {
        $builder = 'elementor';
        $data = json_decode((string) get_post_meta($post->ID, '_elementor_data', true), true);
        $walk = function (array $elements, int $depth) use (&$walk) {
            $out = [];
            foreach ($elements as $element) {
                $settings = (array) ($element['settings'] ?? []);
                $node = array_filter([
                    'type' => $element['elType'] ?? '', 'widget' => $element['widgetType'] ?? null,
                    'text' => isset($settings['title']) && is_string($settings['title']) ? wp_html_excerpt(wp_strip_all_tags($settings['title']), 80) : null,
                    'columns' => isset($element['elements']) && ($element['elType'] ?? '') !== 'widget' ? count($element['elements']) : null,
                ], fn ($value) => $value !== null && $value !== '');
                if ($depth < 6 && ! empty($element['elements'])) {
                    $node['children'] = $walk($element['elements'], $depth + 1);
                }
                $out[] = $node;
            }

            return $out;
        };
        $tree = is_array($data) ? $walk($data, 0) : [];
    } elseif (get_post_meta($post->ID, '_et_pb_use_builder', true) === 'on') {
        $builder = 'divi';
    } elseif (get_post_meta($post->ID, '_wpb_vc_js_status', true) === 'true') {
        $builder = 'wpbakery';
    } elseif (function_exists('has_blocks') && has_blocks($post->post_content)) {
        $builder = 'blocks';
        $walk = function (array $blocks, int $depth) use (&$walk) {
            $out = [];
            foreach ($blocks as $block) {
                if (empty($block['blockName'])) {
                    continue;
                }
                $node = ['block' => $block['blockName']];
                $attrs = array_intersect_key((array) ($block['attrs'] ?? []), array_flip(['align', 'className', 'level', 'columns', 'layout', 'ref', 'slug']));
                if ($attrs) {
                    $node['attrs'] = $attrs;
                }
                if ($depth < 6 && ! empty($block['innerBlocks'])) {
                    $node['children'] = $walk($block['innerBlocks'], $depth + 1);
                }
                $out[] = $node;
            }

            return $out;
        };
        $tree = $walk(parse_blocks($post->post_content), 0);
    }

    return [
        'id' => $post->ID, 'builder' => $builder, 'template' => get_page_template_slug($post) ?: 'default',
        'parent' => (int) $post->post_parent, 'structure' => $tree,
        'note' => in_array($builder, ['elementor', 'divi', 'wpbakery'], true) ? __('This page content is stored by the page builder. Editing the content field through the standard API does not change what the site shows.', 'orchestra-ai') : null,
    ];
}

/** Onde um texto aparece no site (simulação de busca e troca: só conta, não altera). */
function orchestra_ai_search(WP_REST_Request $request): array
{
    global $wpdb;
    $term = (string) $request['term'];
    if (strlen($term) < 3) {
        return ['term' => $term, 'total' => 0, 'items' => [], 'note' => __('Send at least 3 characters.', 'orchestra-ai')];
    }
    $like = '%'.$wpdb->esc_like($term).'%';
    $types = array_values(get_post_types(['public' => true]));
    $placeholders = implode(',', array_fill(0, count($types), '%s'));
    // Busca pontual, sem cache; $placeholders é só uma lista de %s, um para cada tipo de conteúdo.
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT ID, post_title, post_type, post_status FROM {$wpdb->posts} WHERE post_status IN ('publish','draft','pending','private') AND post_type IN ({$placeholders}) AND (post_content LIKE %s OR post_title LIKE %s) ORDER BY post_modified DESC LIMIT 100",
        array_merge($types, [$like, $like])
    ));
    // phpcs:enable
    $items = [];
    foreach ($rows as $row) {
        if (current_user_can('edit_post', (int) $row->ID)) {
            $items[] = ['id' => (int) $row->ID, 'title' => $row->post_title, 'type' => $row->post_type, 'status' => $row->post_status, 'link' => get_permalink((int) $row->ID)];
        }
    }

    return ['term' => $term, 'total' => count($items), 'items' => $items, 'dry_run' => true];
}

/** Configurações gerais de uma lista fechada. Nada de chaves, senhas ou dados de terceiros. */
function orchestra_ai_options(): array
{
    $names = ['blogname', 'blogdescription', 'siteurl', 'home', 'WPLANG', 'timezone_string', 'gmt_offset', 'date_format', 'permalink_structure',
        'show_on_front', 'page_on_front', 'page_for_posts', 'posts_per_page', 'blog_public', 'default_comment_status', 'template', 'stylesheet'];
    $out = [];
    foreach ($names as $name) {
        $out[$name] = get_option($name);
    }

    return $out;
}
