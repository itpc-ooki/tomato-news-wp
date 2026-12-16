<?php
/**
 * Plugin Name: Negi Advertisement Articles
 * Description: Negi-only article advertisement ordering, export and explicit setup command.
 */

if (!defined('ABSPATH')) {
    exit;
}

const NEGI_ADVERTISEMENT_TYPE = 'negi-advertisements';
const NEGI_ADVERTISEMENT_ORDER_META = 'negi_advertisement_order';

/**
 * Check ownership before exporting any advertisement articles.
 */
function negi_advertisements_term(): ?WP_Term {
    $term = get_term_by('slug', NEGI_ADVERTISEMENT_TYPE, 'article_type');
    if (!$term instanceof WP_Term ||
        !function_exists('tomato_get_article_type_papers') ||
        tomato_get_article_type_papers($term) !== ['negi']) {
        return null;
    }
    return $term;
}

/**
 * ACF displays this field only for Negi advertisement posts.
 * Normal posts and posts from other papers have no new field.
 */
add_action('acf/init', static function (): void {
    if (!function_exists('acf_add_local_field_group')) return;

    acf_add_local_field_group([
        'key' => 'group_negi_advertisement_order',
        'title' => 'ネギ新聞・広告一覧設定',
        'fields' => [[
            'key' => 'field_negi_advertisement_order',
            'label' => '表示順',
            'name' => NEGI_ADVERTISEMENT_ORDER_META,
            'type' => 'number',
            'instructions' => '小さい数字から順に表示します（1、2、3…）。未入力の場合は指定済みの広告の後に新しい記事から表示します。',
            'required' => 0,
            'min' => 1,
            'max' => 999999,
            'step' => 1,
        ]],
        'location' => [[
            ['param' => 'post_type', 'operator' => '==', 'value' => 'post'],
            ['param' => 'post_category', 'operator' => '==', 'value' => 'category:negi'],
            ['param' => 'post_taxonomy', 'operator' => '==', 'value' => 'article_type:' . NEGI_ADVERTISEMENT_TYPE],
        ]],
        'position' => 'side',
        'active' => true,
    ]);
});

/**
 * The ordinary post save hook already queues a build. Also queue after the
 * advertisement order field has been saved, so the latest value is exported.
 */
add_action('acf/save_post', static function ($post_id): void {
    if (!is_numeric($post_id)) return;
    $id = (int) $post_id;
    if ($id <= 0 || get_post_type($id) !== 'post' || get_post_status($id) !== 'publish' ||
        !has_category('negi', $id) || !has_term(NEGI_ADVERTISEMENT_TYPE, 'article_type', $id) ||
        !negi_advertisements_term()) return;
    if (class_exists('Tomato_Auto_Static_Build_Queue')) {
        Tomato_Auto_Static_Build_Queue::request_build(['negi'], 'negi_advertisement_order');
    }
}, 20);

/**
 * Export Negi ads from the same published-post list used to build detail JSON.
 * No published post, attachment, original ad item, or existing JSON is deleted.
 */
function negi_export_advertisements(array $posts, string $directory): void {
    $items = [];
    if (negi_advertisements_term()) {
        foreach ($posts as $post) {
            if (!is_array($post) || !in_array(NEGI_ADVERTISEMENT_TYPE, (array) ($post['article_type_slugs'] ?? []), true)) continue;
            $id = (int) ($post['id'] ?? 0);
            if ($id <= 0) continue;
            $raw = get_post_meta($id, NEGI_ADVERTISEMENT_ORDER_META, true);
            $order = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 999999]]);
            $items[] = [
                'id' => $id,
                'title' => (string) ($post['title'] ?? ''),
                'date' => (string) ($post['date_ymd'] ?? ''),
                'featured_image' => $post['featured_image'] ?? null,
                'display_order' => $order === false ? null : $order,
            ];
        }
    }

    usort($items, static function (array $a, array $b): int {
        $order = ($a['display_order'] ?? PHP_INT_MAX) <=> ($b['display_order'] ?? PHP_INT_MAX);
        if ($order !== 0) return $order;
        $date = strcmp($b['date'], $a['date']);
        return $date !== 0 ? $date : $b['id'] <=> $a['id'];
    });

    $json = wp_json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if (!is_string($json) || file_put_contents($directory . '/advertisements.json', $json, LOCK_EX) === false) {
        throw new RuntimeException('Could not export Negi advertisements.json.');
    }
}

if (defined('WP_CLI') && WP_CLI) {
    /**
     * Set up the Negi-only advertisement article type.
     *
     * ## OPTIONS
     *
     * [--apply]
     * : Create the term. Default is a read-only preflight.
     */
    WP_CLI::add_command('negi setup-advertisements', static function ($args, $assoc_args): void {
        global $wpdb;
        $lock = 'negi-newspaper-' . md5(DB_NAME . ':' . $wpdb->prefix);
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== 1) {
            WP_CLI::error('Could not acquire the Negi setup lock.');
        }
        $error = null;
        try {
            if (!get_category_by_slug('negi') || !isset(tomato_get_available_papers()['negi'])) {
                throw new RuntimeException('Negi category and newspaper master must be configured first.');
            }
            $term = get_term_by('slug', NEGI_ADVERTISEMENT_TYPE, 'article_type');
            if ($term instanceof WP_Term) {
                if ($term->name !== 'ねぎ特集' || !negi_advertisements_term()) {
                    throw new RuntimeException('Existing term has unexpected name or ownership; no existing term was changed.');
                }
                WP_CLI::success('ねぎ特集 already exists and is assigned only to Negi.');
                return;
            }
            $same_name = get_terms(['taxonomy' => 'article_type', 'hide_empty' => false, 'name' => 'ねぎ特集']);
            if (is_wp_error($same_name) || count($same_name) > 0) {
                throw new RuntimeException('An existing term named ねぎ特集 may conflict. Review it before creating a new one.');
            }
            WP_CLI::log('Create article type: ねぎ特集 (negi-advertisements); ownership: negi only.');
            if (empty($assoc_args['apply'])) {
                WP_CLI::success('Dry run complete. No data changed. Pass --apply to create the term.');
                return;
            }
            $created = 0;
            $record = static function ($id) use (&$created): void {
                $created = (int) $id;
            };
            add_action('created_article_type', $record);
            try {
                $result = wp_insert_term('ねぎ特集', 'article_type', ['slug' => NEGI_ADVERTISEMENT_TYPE]);
            } finally {
                remove_action('created_article_type', $record);
            }
            if (is_wp_error($result) || $created <= 0 || (int) $result['term_id'] !== $created) {
                throw new RuntimeException('Could not confirm a newly created term. No existing term was changed.');
            }
            update_term_meta($created, 'article_type_papers', ['negi']);
            if (!negi_advertisements_term()) {
                throw new RuntimeException('New term ownership could not be verified; review it in WordPress before proceeding.');
            }
            do_action('tomato_article_type_papers_saved', $created, ['negi'], []);
            WP_CLI::success('Created and verified ねぎ特集 for Negi only; Negi build queued.');
        } catch (Throwable $e) {
            $error = $e->getMessage();
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
        if ($error !== null) WP_CLI::error($error);
    }, ['synopsis' => '[--apply]']);
}
