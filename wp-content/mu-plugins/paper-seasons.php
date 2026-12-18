<?php
/**
 * Plugin Name: Paper SEASON settings
 * Description: Independent, paper-owned terms in the existing season taxonomy.
 */

function tomato_season_available_papers(): array {
    return function_exists('tomato_get_available_papers') ? tomato_get_available_papers() : [];
}

function tomato_get_season_papers($term): array {
    $id = $term instanceof WP_Term ? (int) $term->term_id : (int) $term;
    if ($id <= 0) return [];
    $available = array_keys(tomato_season_available_papers());
    // Preserve access to every pre-existing term until an administrator
    // explicitly assigns ownership. An explicitly empty assignment means none.
    if (!metadata_exists('term', $id, 'season_papers')) {
        return get_option('tomato_paper_seasons_split_v3', false) ? [] : $available;
    }
    $stored = get_term_meta($id, 'season_papers', true);
    return is_array($stored) ? array_values(array_intersect($available, array_unique($stored))) : [];
}

function tomato_get_seasons_for_paper(string $paper): array {
    $terms = get_terms(['taxonomy' => 'season', 'hide_empty' => false, 'orderby' => 'name']);
    if (is_wp_error($terms)) return [];
    return array_values(array_filter($terms, static function ($term) use ($paper) {
        return in_array($paper, tomato_get_season_papers($term), true);
    }));
}

function tomato_render_season_paper_fields(array $selected): void {
    wp_nonce_field('tomato_save_season_papers', 'tomato_season_papers_nonce');
    $papers = tomato_season_available_papers();
    // Once a term belongs to a single newspaper, keep that owner stable.
    // Renaming a term is supported; moving an in-use term to a different
    // paper would silently move existing content.
    if (count($selected) === 1 && isset($papers[$selected[0]])) {
        printf('<strong>%s（%s）</strong><input type="hidden" name="season_paper" value="%s">',
            esc_html($papers[$selected[0]]), esc_html($selected[0]), esc_attr($selected[0]));
        echo '<p class="description">名称は変更できます。別の新聞で使用する場合は、その新聞に新しいSEASONを追加してください。</p>';
        return;
    }
    foreach ($papers as $slug => $label) {
        printf('<label><input type="radio" name="season_paper" value="%s" required> %s（%s）</label><br>',
            esc_attr($slug), esc_html($label), esc_html($slug));
    }
    echo '<p class="description">対象新聞は1つ選択してください。同じ名称を別の新聞で使用する場合は、異なるスラッグ（例: ichigo-spring）を指定してください。</p>';
}

add_action('season_add_form_fields', static function (): void {
    echo '<div class="form-field"><label>対象新聞</label>';
    tomato_render_season_paper_fields([]);
    echo '</div>';
});
add_action('season_edit_form_fields', static function ($term): void {
    echo '<tr class="form-field"><th scope="row">対象新聞</th><td>';
    tomato_render_season_paper_fields(tomato_get_season_papers($term));
    echo '</td></tr>';
});

function tomato_season_master_submission(): bool {
    $taxonomy = get_taxonomy('season');
    if (!$taxonomy || !current_user_can($taxonomy->cap->manage_terms)) return false;
    $nonce = isset($_POST['tomato_season_papers_nonce']) && is_string($_POST['tomato_season_papers_nonce'])
        ? sanitize_text_field(wp_unslash($_POST['tomato_season_papers_nonce'])) : '';
    return $nonce !== '' && (bool) wp_verify_nonce($nonce, 'tomato_save_season_papers');
}

function tomato_season_submitted_paper(): string {
    $paper = isset($_POST['season_paper']) && is_string($_POST['season_paper'])
        ? sanitize_key(wp_unslash($_POST['season_paper'])) : '';
    return isset(tomato_season_available_papers()[$paper]) ? $paper : '';
}

// Validate the taxonomy-master add form before any term is inserted.
add_filter('pre_insert_term', static function ($term, $taxonomy) {
    if ($taxonomy !== 'season' || !tomato_season_master_submission()) return $term;
    if (tomato_season_submitted_paper() === '') {
        return new WP_Error('season_paper_required', '対象新聞を1つ選択してください。');
    }
    return $term;
}, 10, 2);

function tomato_save_season_papers($term_id): void {
    if (!tomato_season_master_submission()) return;
    $paper = tomato_season_submitted_paper();
    if ($paper === '') return;
    $id = (int) $term_id;
    if (metadata_exists('term', $id, 'season_papers')) {
        $current = tomato_get_season_papers($id);
        // Do not silently transfer previously owned terms, even if a
        // crafted form tries to submit a different owner.
        if ($current && $current !== [$paper]) return;
    }
    // Do not reassign legacy shared terms before the explicit migration.
    if (!get_option('tomato_paper_seasons_split_v3', false)
        && in_array(get_term($id, 'season')->slug ?? '', ['winter-spring', 'summer-autumn'], true)) return;
    update_term_meta($id, 'season_papers', [$paper]);
}
add_action('created_season', 'tomato_save_season_papers');
add_action('edited_season', 'tomato_save_season_papers');

add_filter('manage_edit-season_columns', static function (array $columns): array {
    $result = [];
    foreach ($columns as $key => $label) {
        if ($key === 'posts') $result['season_papers'] = '対象新聞';
        $result[$key] = $label;
    }
    if (!isset($result['season_papers'])) $result['season_papers'] = '対象新聞';
    return $result;
});
add_filter('manage_season_custom_column', static function ($content, $column, $term_id) {
    if ($column !== 'season_papers') return $content;
    $papers = tomato_get_season_papers((int) $term_id);
    $available = tomato_season_available_papers();
    return $papers ? esc_html(implode('、', array_map(static function ($paper) use ($available) {
        return $available[$paper] ?? $paper;
    }, $papers))) : '—';
}, 10, 3);

// Use the real taxonomy term IDs and the editor's category state.
// Leave the article_type picker and all other taxonomies untouched.
add_action('enqueue_block_editor_assets', static function (): void {
    $screen = get_current_screen();
    if (!$screen || $screen->base !== 'post' || $screen->post_type !== 'post') return;
    $terms = get_terms(['taxonomy' => 'season', 'hide_empty' => false, 'orderby' => 'name']);
    if (is_wp_error($terms)) return;
    $config = [];
    foreach ($terms as $term) {
        $config[] = [
            'id' => (int) $term->term_id,
            'name' => (string) $term->name,
            'papers' => tomato_get_season_papers($term),
        ];
    }
    $categories = [];
    foreach (array_keys(tomato_season_available_papers()) as $paper) {
        $category = get_term_by('slug', $paper, 'category');
        if ($category instanceof WP_Term) $categories[(string) $category->term_id] = $paper;
    }
    $taxonomy = get_taxonomy('season');
    $script = __DIR__ . '/paper-seasons-admin.js';
    wp_enqueue_script('tomato-paper-seasons-admin', plugins_url('paper-seasons-admin.js', __FILE__),
        ['wp-hooks', 'wp-element', 'wp-data', 'wp-components', 'wp-editor'], (string) filemtime($script), true);
    wp_localize_script('tomato-paper-seasons-admin', 'tomatoPaperSeasons', [
        'terms' => $config,
        'paperCategories' => $categories,
        'paperLabels' => tomato_season_available_papers(),
        // Keep the original assignments as legacy links. After splitting,
        // the picker shows only each paper's actual, independent terms.
        'legacyTermIds' => array_values(array_map('intval', (array) (
            get_option('tomato_paper_seasons_split_v3', [])['source_ids'] ?? []
        ))),
        'masterUrl' => $taxonomy && current_user_can($taxonomy->cap->manage_terms)
            ? admin_url('edit-tags.php?taxonomy=season') : '',
    ]);
});

// Read-only integrity check: covers every existing SEASON definition and
// object-term relationship, including unpublished posts and all papers.
// The metadata used for newspaper ownership is intentionally not included.
if (defined('WP_CLI') && WP_CLI) {
    function tomato_season_audit_snapshot(): array {
        global $wpdb;
        $terms = $wpdb->get_results($wpdb->prepare(
            "SELECT t.term_id, tt.term_taxonomy_id, t.name, t.slug
             FROM {$wpdb->terms} t
             INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id
             WHERE tt.taxonomy = %s ORDER BY t.term_id, tt.term_taxonomy_id",
            'season'
        ), ARRAY_A);
        if ($wpdb->last_error || !is_array($terms)) {
            WP_CLI::error('Unable to audit SEASON definitions.');
        }
        $links = $wpdb->get_results($wpdb->prepare(
            "SELECT tr.object_id, tr.term_taxonomy_id, tr.term_order
             FROM {$wpdb->term_relationships} tr
             INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
             WHERE tt.taxonomy = %s
             ORDER BY tr.object_id, tr.term_taxonomy_id",
            'season'
        ), ARRAY_A);
        if ($wpdb->last_error || !is_array($links)) {
            WP_CLI::error('Unable to audit SEASON relationships.');
        }
        return [
            'terms' => $terms,
            'links' => $links,
            'link_count' => count($links),
            'fingerprint' => hash('sha256', serialize([$terms, $links])),
        ];
    }

    function tomato_season_log_audit(array $snapshot): void {
        foreach ($snapshot['terms'] as $term) {
            WP_CLI::log("SEASON ID {$term['term_id']}: {$term['name']} ({$term['slug']})");
        }
        WP_CLI::log('SEASON relationships: ' . $snapshot['link_count']);
        WP_CLI::log('SEASON fingerprint: ' . $snapshot['fingerprint']);
    }

    WP_CLI::add_command('paper-seasons audit', static function (): void {
        tomato_season_log_audit(tomato_season_audit_snapshot());
    });

    // Explicit, idempotent setup. Only set ownership metadata on the two
    // existing default terms. Never create/rename/delete seasons or update
    // any existing post-term relationships. Keep prior custom assignments.
    WP_CLI::add_command('paper-seasons setup', static function ($args, $opts): void {
        if (get_option('tomato_paper_seasons_split_v3', false)) {
            tomato_season_log_audit(tomato_season_audit_snapshot());
            WP_CLI::success('Independent SEASON setup is complete; legacy setup is no longer needed.');
            return;
        }
        $desired = [
            'winter-spring' => '冬春',
            'summer-autumn' => '夏秋',
        ];
        $available = tomato_season_available_papers();
        foreach (['tomato', 'ichigo', 'negi'] as $paper) {
            if (!isset($available[$paper]) || !get_term_by('slug', $paper, 'category')) {
                WP_CLI::error("Missing newspaper/category: $paper");
            }
        }
        // Existing shared defaults were available to all registered papers.
        // Preserve that behavior, including any additional registered papers.
        $owners = array_keys($available);
        $plan = [];
        foreach ($desired as $slug => $name) {
            $term = get_term_by('slug', $slug, 'season');
            if (!$term instanceof WP_Term || $term->name !== $name) {
                WP_CLI::error("Missing or unexpected existing SEASON: $name ($slug). No ownership changed.");
            }
            if (metadata_exists('term', $term->term_id, 'season_papers')) {
                $current = tomato_get_season_papers($term);
                WP_CLI::log("KEEP $name ($slug), ID {$term->term_id} => " . implode(', ', $current));
                if (array_diff($owners, $current)) {
                    WP_CLI::warning("Existing customized ownership for $slug will be preserved; review before rollout.");
                }
            } else {
                $plan[] = (int) $term->term_id;
                WP_CLI::log("ASSIGN $name ($slug), ID {$term->term_id} => " . implode(', ', $owners));
            }
        }
        $before = tomato_season_audit_snapshot();
        tomato_season_log_audit($before);
        if (empty($opts['apply'])) {
            WP_CLI::success('Dry run complete. No terms, ownership, posts, or variety settings changed.');
            return;
        }
        foreach ($plan as $term_id) {
            // Add only if missing; never replace client-managed metadata.
            if (!add_term_meta($term_id, 'season_papers', $owners, true)) {
                WP_CLI::error("Could not add ownership for SEASON ID $term_id; review existing metadata before continuing.");
            }
            $current = tomato_get_season_papers($term_id);
            if (array_diff($current, $owners) || array_diff($owners, $current)) {
                WP_CLI::error("Could not verify ownership for SEASON ID $term_id.");
            }
        }
        $after = tomato_season_audit_snapshot();
        if ($before['fingerprint'] !== $after['fingerprint']) {
            WP_CLI::error('SEASON definitions or relationships changed during setup. Stop and review before deployment.');
        }
        WP_CLI::log('Verified unchanged SEASON fingerprint: ' . $after['fingerprint']);
        WP_CLI::success('Default ownership configured. All existing SEASON term IDs, names, slugs and relationships are unchanged.');
    }, ['synopsis' => '[--apply]']);
    /**
     * Add independent default seasons and copy existing Ichigo/Negi links.
     * The old definitions and every original relationship remain intact.
     * No labels, article settings, or existing variety content are rewritten.
     */
    WP_CLI::add_command('paper-seasons split', static function ($args, $opts): void {
        $marker = 'tomato_paper_seasons_split_v3';
        if (get_option($marker, false)) {
            tomato_season_log_audit(tomato_season_audit_snapshot());
            WP_CLI::success('Split was already completed. No terms or post relationships changed.');
            return;
        }
        $papers = ['tomato', 'ichigo', 'negi'];
        $registered = array_keys(tomato_season_available_papers());
        if (array_diff($papers, $registered) || array_diff($registered, $papers)) {
            WP_CLI::error('Expected exactly tomato, ichigo and negi. Review the newspaper master before splitting.');
        }
        $categories = [];
        foreach ($papers as $paper) {
            $category = get_term_by('slug', $paper, 'category');
            if (!$category instanceof WP_Term) WP_CLI::error("Missing category: $paper");
            $categories[$paper] = (int) $category->term_id;
        }
        $defaults = ['winter-spring' => '冬春', 'summer-autumn' => '夏秋'];
        $before = tomato_season_audit_snapshot();
        $variety_before = get_option('tomato_variety_points_settings', null);
        $sources = [];
        $targets = [];
        $copy_plan = [];
        $allowed_slugs = array_keys($defaults);
        foreach ($defaults as $key => $name) {
            $source = get_term_by('slug', $key, 'season');
            if (!$source instanceof WP_Term || $source->name !== $name) {
                WP_CLI::error("Missing or unexpected legacy term: $key");
            }
            $owners = tomato_get_season_papers($source);
            if (array_diff($owners, $papers) || (count($owners) !== 3 && $owners !== ['tomato'])) {
                WP_CLI::error("Unexpected customized ownership for $key. No migration started.");
            }
            $sources[$key] = $source;
            WP_CLI::log("KEEP $name ($key), ID {$source->term_id} => tomato; preserve all original links");
            foreach (['ichigo', 'negi'] as $paper) {
                $slug = "$paper-$key";
                $allowed_slugs[] = $slug;
                $target = get_term_by('slug', $slug, 'season');
                if ($target instanceof WP_Term) {
                    if ($target->name !== $name || tomato_get_season_papers($target) !== [$paper]
                        || get_term_meta($target->term_id, 'season_legacy_key', true) !== $key) {
                        WP_CLI::error("Unexpected existing target $slug. Review it before migrating.");
                    }
                    $targets[$paper][$key] = $target;
                }
                WP_CLI::log(($target instanceof WP_Term ? "KEEP ID {$target->term_id}" : 'CREATE') . " $name ($slug) => $paper");
            }
        }
        foreach ($before['terms'] as $row) {
            if (in_array($row['slug'], $allowed_slugs, true)) continue;
            if (count(tomato_get_season_papers((int) $row['term_id'])) !== 1) {
                WP_CLI::error("Custom shared/unassigned SEASON {$row['slug']}; review before migration.");
            }
        }
        $source_keys = [];
        foreach ($sources as $key => $source) $source_keys[(int) $source->term_taxonomy_id] = $key;
        foreach ($before['links'] as $link) {
            $key = $source_keys[(int) $link['term_taxonomy_id']] ?? null;
            if (!$key) continue;
            $id = (int) $link['object_id'];
            if (get_post_type($id) !== 'post') {
                WP_CLI::error("Legacy SEASON assigned to unexpected object $id; review before migration.");
            }
            $post_categories = wp_get_object_terms($id, 'category', ['fields' => 'ids']);
            if (is_wp_error($post_categories)) WP_CLI::error("Unable to read categories for post $id.");
            $post_categories = array_map('intval', $post_categories);
            if (!array_intersect($post_categories, $categories)) {
                WP_CLI::warning("Post $id has no newspaper category. Its original relationship will be kept.");
            }
            foreach (['ichigo', 'negi'] as $paper) {
                if (!in_array($categories[$paper], $post_categories, true)) continue;
                $copy_plan[] = [$id, $paper, $key];
                WP_CLI::log("ADD link: post $id => $paper-$key (original link retained)");
            }
        }
        tomato_season_log_audit($before);
        WP_CLI::log('Paper-specific relationship assignments planned: ' . count($copy_plan));
        if (empty($opts['apply'])) {
            WP_CLI::success('Dry run complete. No terms, ownership, relationships or variety settings changed.');
            return;
        }

        // Stop if another process changed the taxonomy while planning.
        if ($before['fingerprint'] !== tomato_season_audit_snapshot()['fingerprint']) {
            WP_CLI::error('SEASON changed during planning. Run the dry run again.');
        }
        foreach ($defaults as $key => $name) {
            foreach (['ichigo', 'negi'] as $paper) {
                $slug = "$paper-$key";
                if (!isset($targets[$paper][$key])) {
                    $created = wp_insert_term($name, 'season', ['slug' => $slug, 'parent' => 0]);
                    if (is_wp_error($created)) WP_CLI::error($created->get_error_message());
                    $term = get_term((int) $created['term_id'], 'season');
                    if (!$term instanceof WP_Term || $term->slug !== $slug || $term->name !== $name) {
                        WP_CLI::error("Could not verify new term $slug. Stop and inspect.");
                    }
                    update_term_meta($term->term_id, 'season_papers', [$paper]);
                    update_term_meta($term->term_id, 'season_legacy_key', $key);
                    $targets[$paper][$key] = $term;
                }
                $term = $targets[$paper][$key];
                if (tomato_get_season_papers($term) !== [$paper]
                    || get_term_meta($term->term_id, 'season_legacy_key', true) !== $key) {
                    WP_CLI::error("Could not verify metadata for $slug.");
                }
            }
        }
        foreach ($copy_plan as [$id, $paper, $key]) {
            $term = $targets[$paper][$key];
            $result = wp_add_object_terms($id, [(int) $term->term_id], 'season');
            if (is_wp_error($result)) WP_CLI::error($result->get_error_message());
            if (!has_term((int) $term->term_id, 'season', $id)) {
                WP_CLI::error("Could not verify new relationship for post $id.");
            }
        }
        foreach ($sources as $key => $source) {
            update_term_meta($source->term_id, 'season_papers', ['tomato']);
            update_term_meta($source->term_id, 'season_legacy_key', $key);
            if (tomato_get_season_papers($source) !== ['tomato']
                || get_term_meta($source->term_id, 'season_legacy_key', true) !== $key) {
                WP_CLI::error("Could not verify Tomato ownership for $key.");
            }
        }

        $after = tomato_season_audit_snapshot();
        // Compare immutable old rows exactly, not just their total counts.
        $after_terms = array_column($after['terms'], null, 'term_id');
        foreach ($before['terms'] as $row) {
            if (($after_terms[$row['term_id']] ?? null) !== $row) WP_CLI::error('Existing term definition changed.');
        }
        $link_key = static function ($link): string {
            return $link['object_id'] . ':' . $link['term_taxonomy_id'];
        };
        $after_links = [];
        foreach ($after['links'] as $link) $after_links[$link_key($link)] = $link;
        $allowed_links = [];
        foreach ($before['links'] as $link) {
            $k = $link_key($link);
            if (($after_links[$k] ?? null) !== $link) WP_CLI::error("Original relationship changed: $k");
            $allowed_links[$k] = true;
        }
        foreach ($copy_plan as [$id, $paper, $key]) {
            $k = $id . ':' . $targets[$paper][$key]->term_taxonomy_id;
            if (!isset($after_links[$k])) WP_CLI::error("Missing migrated relationship: $k");
            $allowed_links[$k] = true;
        }
        if (array_diff_key($after_links, $allowed_links)) {
            WP_CLI::error('Unexpected relationships were added; inspect before continuing.');
        }
        $allowed_term_ids = array_column($before['terms'], 'term_id');
        foreach ($targets as $terms) {
            foreach ($terms as $term) $allowed_term_ids[] = (string) $term->term_id;
        }
        if (array_diff(array_column($after['terms'], 'term_id'), $allowed_term_ids)) {
            WP_CLI::error('Unexpected terms appeared; inspect before continuing.');
        }
        if ($variety_before !== get_option('tomato_variety_points_settings', null)) {
            WP_CLI::error('Existing variety settings changed; inspect before continuing.');
        }

        $source_ids = [];
        $paper_term_ids = [];
        foreach ($sources as $key => $source) {
            $source_ids[$key] = (int) $source->term_id;
            $paper_term_ids['tomato'][$key] = (int) $source->term_id;
            foreach (['ichigo', 'negi'] as $paper) {
                $paper_term_ids[$paper][$key] = (int) $targets[$paper][$key]->term_id;
            }
        }
        $new_marker = ['source_ids' => $source_ids, 'default_term_ids' => $paper_term_ids];
        update_option($marker, $new_marker, false);
        if (get_option($marker, false) !== $new_marker) WP_CLI::error('Could not save migration marker.');
        foreach ($paper_term_ids as $paper => $terms) {
            foreach ($terms as $key => $id) WP_CLI::log("VERIFIED $paper $key => ID $id");
        }
        tomato_season_log_audit($after);
        WP_CLI::log('Original relationships retained: ' . $before['link_count']);
        WP_CLI::log('New relationships added: ' . ($after['link_count'] - $before['link_count']));
        WP_CLI::success('Independent default SEASON IDs configured. All original SEASON definitions, relationships and variety settings preserved.');
    }, ['synopsis' => '[--apply]']);

}
