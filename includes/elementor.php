<?php
/**
 * Elementor pages: read the texts of each element and save changes.
 *
 * Everything goes through Elementor's own document API, which checks the user's permission
 * and keeps a revision. The plugin does not write to the database directly.
 */

defined('ABSPATH') || exit;

/** Elementor document of an item, or an error explaining why it is not available. */
function orchestra_ai_elementor_document(int $postId)
{
    if (! get_post($postId)) {
        return new WP_Error('orchestra_not_found', __('Item not found.', 'orchestra-ai-site-connector'), ['status' => 404]);
    }
    if (! did_action('elementor/loaded') || ! class_exists('\Elementor\Plugin') || empty(\Elementor\Plugin::$instance->documents)) {
        return new WP_Error('orchestra_no_elementor', __('Elementor is not active on this site.', 'orchestra-ai-site-connector'), ['status' => 409]);
    }
    $document = \Elementor\Plugin::$instance->documents->get($postId);
    if (! $document) {
        return new WP_Error('orchestra_no_document', __('This item cannot be edited with Elementor.', 'orchestra-ai-site-connector'), ['status' => 409]);
    }

    return $document;
}

/** Setting keys that are content text even when short. */
function orchestra_ai_elementor_text_keys(): array
{
    return ['title', 'editor', 'text', 'description', 'title_text', 'description_text', 'button_text', 'html', 'caption', 'alt', 'heading', 'sub_heading', 'subtitle',
        'testimonial_content', 'testimonial_name', 'testimonial_job', 'inner_text', 'prefix', 'suffix', 'tab_title', 'tab_content', 'alert_title', 'alert_description',
        'blockquote_content', 'author_name', 'ribbon_title', 'price', 'period', 'footer_additional_info', 'item_text', 'label', 'placeholder', 'before_text', 'highlighted_text', 'rotating_text', 'after_text', 'ending_number', 'starting_number'];
}

/** Text fields of a settings array, with dot-notation keys (for example link.url, tabs.0.tab_title). */
function orchestra_ai_elementor_fields(array $settings, string $prefix = '', int $depth = 0): array
{
    $textKeys = orchestra_ai_elementor_text_keys();
    $out = [];
    foreach ($settings as $key => $value) {
        $key = (string) $key;
        if ($key !== '' && $key[0] === '_' && $depth === 0) {
            continue; // internal and advanced settings
        }
        if (is_string($value)) {
            $isText = in_array($key, $textKeys, true) || (strlen($value) > 12 && (strpos($value, ' ') !== false || strpos($value, '<') !== false));
            if ($value !== '' && $isText && ! preg_match('/color|typography|font|css|animation|shadow|background|border|_size$|_id$/', $key)) {
                $out[$prefix.$key] = $value;
            }
        } elseif (is_array($value) && $depth < 2) {
            if (isset($value['url']) && is_string($value['url']) && $value['url'] !== '') {
                $out[$prefix.$key.'.url'] = $value['url']; // link or image
                if (isset($value['alt']) && is_string($value['alt']) && $value['alt'] !== '') {
                    $out[$prefix.$key.'.alt'] = $value['alt'];
                }
            } elseif ($value !== [] && array_keys($value) === range(0, count($value) - 1) && is_array($value[0])) {
                foreach ($value as $index => $item) { // repeater: tabs, list items, slides
                    $out += orchestra_ai_elementor_fields((array) $item, $prefix.$key.'.'.$index.'.', $depth + 1);
                }
            }
        }
    }

    return $out;
}

/** Walks the tree and returns only what has text, with the path of each element. */
function orchestra_ai_elementor_items(array $elements, string $trail = ''): array
{
    $out = [];
    foreach (array_values($elements) as $index => $element) {
        if (! is_array($element)) {
            continue;
        }
        $path = ltrim($trail.'.'.($index + 1), '.');
        $fields = orchestra_ai_elementor_fields((array) ($element['settings'] ?? []));
        if ($fields) {
            $out[] = ['id' => (string) ($element['id'] ?? ''), 'path' => $path, 'kind' => (string) ($element['widgetType'] ?? $element['elType'] ?? ''), 'fields' => $fields];
        }
        if (! empty($element['elements']) && is_array($element['elements'])) {
            $out = array_merge($out, orchestra_ai_elementor_items($element['elements'], $path));
        }
    }

    return $out;
}

/** GET /elementor/{id}: item status and the texts of each element. With raw=1, the full Elementor tree. */
function orchestra_ai_elementor_read(WP_REST_Request $request)
{
    $post = get_post((int) $request['id']);
    $document = orchestra_ai_elementor_document((int) $request['id']);
    if (is_wp_error($document)) {
        return $document;
    }
    $built = (bool) $document->is_built_with_elementor();
    $elements = $built ? (array) $document->get_elements_data() : [];
    $base = [
        'id' => $post->ID, 'type' => $post->post_type, 'status' => $post->post_status, 'title' => get_the_title($post), 'link' => get_permalink($post),
        'built_with_elementor' => $built, 'template' => get_page_template_slug($post) ?: 'default',
        'can_write' => (bool) $document->is_editable_by_current_user(),
    ];
    if ($request['raw']) {
        return $base + ['elements' => $elements];
    }
    $items = orchestra_ai_elementor_items($elements);
    $offset = max(0, (int) $request['offset']);
    $limit = min(300, max(1, (int) ($request['limit'] ?: 150)));

    return $base + [
        'total' => count($items), 'offset' => $offset, 'items' => array_slice($items, $offset, $limit),
        'next_offset' => $offset + $limit < count($items) ? $offset + $limit : null,
        'how_to_edit' => __('Send POST to this same route with changes: [{"id": "<element id>", "key": "<field key>", "value": "<new text>"}]. Only the listed fields change; layout and style stay as they are.', 'orchestra-ai-site-connector'),
    ];
}

/** Gives every element a new ID, as Elementor does when duplicating. */
function orchestra_ai_elementor_new_ids(array $elements): array
{
    foreach ($elements as &$element) {
        if (! is_array($element)) {
            continue;
        }
        $element['id'] = substr(md5(uniqid((string) wp_rand(), true)), 0, 7);
        if (! empty($element['elements']) && is_array($element['elements'])) {
            $element['elements'] = orchestra_ai_elementor_new_ids($element['elements']);
        }
    }

    return $elements;
}

/** Applies a change to an existing text field. Returns true when the element and the field were found. */
function orchestra_ai_elementor_apply(array &$elements, string $id, array $keys, string $value): bool
{
    foreach ($elements as &$element) {
        if (! is_array($element)) {
            continue;
        }
        if ((string) ($element['id'] ?? '') === $id) {
            if (! isset($element['settings']) || ! is_array($element['settings'])) {
                return false;
            }
            $node = &$element['settings'];
            $last = array_pop($keys);
            foreach ($keys as $key) {
                if (! is_array($node) || ! array_key_exists($key, $node) || ! is_array($node[$key])) {
                    return false;
                }
                $node = &$node[$key];
            }
            // Text for text only: no new fields and no structure changes.
            if (! is_array($node) || ! array_key_exists($last, $node) || ! is_string($node[$last])) {
                return false;
            }
            $node[$last] = $value;
            if ($last === 'url' && array_key_exists('id', $node) && $keys && preg_match('/image/', (string) end($keys))) {
                $node['id'] = ''; // image replaced by URL: the old library ID no longer applies
            }

            return true;
        }
        if (! empty($element['elements']) && is_array($element['elements']) && orchestra_ai_elementor_apply($element['elements'], $id, $keys, $value)) {
            return true;
        }
    }

    return false;
}

/**
 * POST /elementor/{id}. Body, in any combination:
 *  - copy_from: ID of a reference Elementor page; copies layout and style to this item.
 *  - changes: [{id, key, value}] replaces texts of existing elements.
 *  - elements: full Elementor tree.
 *  - restore_revision: ID of a revision of this item, to undo.
 */
function orchestra_ai_elementor_write(WP_REST_Request $request)
{
    $postId = (int) $request['id'];
    $document = orchestra_ai_elementor_document($postId);
    if (is_wp_error($document)) {
        return $document;
    }
    if (! $document->is_editable_by_current_user()) {
        return new WP_Error('orchestra_forbidden', __('Your user cannot edit this item in Elementor.', 'orchestra-ai-site-connector'), ['status' => 403]);
    }
    $body = (array) $request->get_json_params();

    if (! empty($body['restore_revision'])) {
        $revision = wp_get_post_revision((int) $body['restore_revision']);
        if (! $revision || (int) $revision->post_parent !== $postId) {
            return new WP_Error('orchestra_not_found', __('This revision does not belong to this item.', 'orchestra-ai-site-connector'), ['status' => 404]);
        }
        wp_restore_post_revision($revision->ID); // Elementor restores the builder data with it

        return ['id' => $postId, 'restored_revision' => $revision->ID, 'status' => get_post_status($postId), 'link' => get_permalink($postId)];
    }

    $elements = null;
    $copied = null;
    if (! empty($body['copy_from'])) {
        $sourceId = (int) $body['copy_from'];
        if (! current_user_can('edit_post', $sourceId)) {
            return new WP_Error('orchestra_forbidden', __('Your user cannot read the reference page.', 'orchestra-ai-site-connector'), ['status' => 403]);
        }
        $source = orchestra_ai_elementor_document($sourceId);
        if (is_wp_error($source)) {
            return $source;
        }
        if (! $source->is_built_with_elementor()) {
            return new WP_Error('orchestra_not_elementor', __('The reference page was not built with Elementor.', 'orchestra-ai-site-connector'), ['status' => 409]);
        }
        $elements = orchestra_ai_elementor_new_ids((array) $source->get_elements_data());
        foreach (['_elementor_page_settings', '_wp_page_template'] as $meta) {
            $value = get_post_meta($sourceId, $meta, true);
            if ($value !== '' && $value !== []) {
                update_post_meta($postId, $meta, wp_slash($value));
            }
        }
        $copied = $sourceId;
    } elseif (isset($body['elements'])) {
        if (! is_array($body['elements']) || ($body['elements'] !== [] && ! isset($body['elements'][0]['elType']))) {
            return new WP_Error('orchestra_invalid', 'elements precisa ser a lista de elementos do Elementor.', ['status' => 400]);
        }
        $elements = $body['elements'];
    }

    $changes = isset($body['changes']) && is_array($body['changes']) ? $body['changes'] : [];
    if ($elements === null && ! $changes) {
        return new WP_Error('orchestra_invalid', __('Send copy_from, changes, elements or restore_revision.', 'orchestra-ai-site-connector'), ['status' => 400]);
    }
    if ($elements === null) {
        if (! $document->is_built_with_elementor()) {
            return new WP_Error('orchestra_not_elementor', __('This item was not built with Elementor. To build it in Elementor, use copy_from with a reference page.', 'orchestra-ai-site-connector'), ['status' => 409]);
        }
        $elements = (array) $document->get_elements_data();
    }

    $applied = 0;
    $missed = [];
    $filtered = ! current_user_can('unfiltered_html');
    foreach (array_slice($changes, 0, 500) as $change) {
        $id = isset($change['id']) ? (string) $change['id'] : '';
        $key = isset($change['key']) ? (string) $change['key'] : '';
        if ($id === '' || $key === '' || ! isset($change['value']) || ! is_scalar($change['value']) || ! preg_match('/^[A-Za-z0-9_]+(\.[A-Za-z0-9_]+)*$/', $key)) {
            $missed[] = ['id' => $id, 'key' => $key, 'reason' => 'invalid format'];
            continue;
        }
        $value = (string) $change['value'];
        $isUrl = substr($key, -4) === '.url';
        $value = $isUrl ? esc_url_raw($value) : ($filtered ? wp_kses_post($value) : $value);
        if (orchestra_ai_elementor_apply($elements, $id, explode('.', $key), $value)) {
            $applied++;
        } else {
            $missed[] = ['id' => $id, 'key' => $key, 'reason' => 'element or field not found'];
        }
    }
    if ($changes && $applied === 0 && $copied === null && ! isset($body['elements'])) {
        return new WP_Error('orchestra_nothing_applied', __('No change was applied: the elements or fields sent do not exist on this page.', 'orchestra-ai-site-connector'), ['status' => 422, 'not_applied' => $missed]);
    }

    try {
        if (method_exists($document, 'set_is_built_with_elementor')) {
            $document->set_is_built_with_elementor(true);
        } else {
            update_post_meta($postId, '_elementor_edit_mode', 'builder');
        }
        if ($document->save(['elements' => $elements]) === false) {
            return new WP_Error('orchestra_save_failed', __('Elementor refused to save.', 'orchestra-ai-site-connector'), ['status' => 500]);
        }
    } catch (\Throwable $e) {
        return new WP_Error('orchestra_save_failed', __('Elementor could not save this page.', 'orchestra-ai-site-connector'), ['status' => 500]);
    }

    return [
        'id' => $postId, 'status' => get_post_status($postId), 'link' => get_permalink($postId), 'preview_link' => get_preview_post_link($postId),
        'copied_from' => $copied, 'applied' => $applied, 'not_applied' => $missed,
    ];
}
