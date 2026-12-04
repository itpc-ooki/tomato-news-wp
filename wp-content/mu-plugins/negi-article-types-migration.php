<?php
/**
 * Plugin Name: Negi Article Types Migration
 * Description: WP-CLI migration for Negi article types and newspaper menu settings.
 */

if (!defined('ABSPATH') || !defined('WP_CLI') || !WP_CLI) {
  return;
}

final class Negi_Article_Types_Migration {
  private const PAPER = 'negi';
  private const TAXONOMY = 'article_type';
  private const ITEMS = [
    [
      'お役立ちコラム', 'negi-helpful-articles',
      'description' => 'ネギの研究や栽培、流通などの第一線で活躍する専門家や生産者が、日々の栽培や経営に役立つ知識、技術、ノウハウをコラムで紹介します。',
    ],
    [
      '特集・レポート', 'negi-features-reports',
      'description' => '日本農業新聞が発行する「ネギ特集」に掲載された記事や、サイトのオリジナル記事など。ネギの生産や流通、業界の最新動向を幅広く紹介します。',
    ],
    ['ＪＡ部会アンケート', 'negi-ja-division-survey', 'url' => './survey.html'],
    ['ネギ品種名鑑', 'negi-variety-guide', 'url' => './variety.html'],
    ['動画チャンネル', 'negi-video-channel', 'url' => './web-seminar.html'],
    ['病害虫情報', 'negi-pest-information', 'url' => './pest-control.html'],
    [
      '日本農業新聞記事', 'negi-agrinews-articles',
      'description' => '日本で唯一の日刊農業専門誌、日本農業新聞の紙面に掲載されたネギについての厳選記事を紹介します。',
    ],
  ];

  /**
   * Set up the Negi article types, descriptions, and Newspaper Master menu.
   *
   * ## OPTIONS
   *
   * [--apply]
   * : Save the changes and queue a Negi build. The default is a dry run.
   */
  public static function run($args, $assoc_args): void {
    global $wpdb;
    // Share the lock with the newspaper master migration.
    $lock = 'negi-newspaper-' . md5(DB_NAME . ':' . $wpdb->prefix);
    if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== 1) {
      WP_CLI::error('Could not acquire the Negi migration lock.');
    }

    $error = null;
    try {
      self::migrate(!empty($assoc_args['apply']));
    } catch (RuntimeException $exception) {
      $error = $exception->getMessage();
    } finally {
      $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
    if ($error !== null) {
      WP_CLI::error($error);
    }
  }

  private static function migrate(bool $apply): void {
    $masters = get_posts([
      'post_type' => 'newspaper',
      'post_status' => 'publish',
      'meta_key' => 'newspaper_slug',
      'meta_value' => self::PAPER,
      'posts_per_page' => 2,
      'fields' => 'ids',
    ]);
    if (count($masters) !== 1) {
      throw new RuntimeException('Expected one published Negi newspaper master. Run wp negi migrate-newspaper first if it is missing.');
    }
    $master = (int) $masters[0];

    $terms = get_terms(['taxonomy' => self::TAXONOMY, 'hide_empty' => false]);
    if (is_wp_error($terms)) {
      throw new RuntimeException($terms->get_error_message());
    }
    $used_slugs = [];
    $negi_terms = [];
    foreach ($terms as $term) {
      $used_slugs[$term->slug] = true;
      if (tomato_article_type_belongs_to_paper($term, self::PAPER)) {
        $negi_terms[$term->name][] = $term;
      }
    }

    $plan = [];
    WP_CLI::log("Configure Negi newspaper master #{$master}.");
    foreach (self::ITEMS as $index => $item) {
      [$name, $base_slug] = $item;
      $existing = $negi_terms[$name] ?? [];
      if (count($existing) > 1) {
        throw new RuntimeException("Multiple Negi article types are already named {$name}.");
      }
      $term = $existing[0] ?? null;
      $slug = $term ? $term->slug : $base_slug;
      if (!$term) {
        for ($suffix = 2; isset($used_slugs[$slug]); $suffix++) {
          $slug = "{$base_slug}-{$suffix}";
        }
        $used_slugs[$slug] = true;
      }

      $url = $item['url'] ?? './list.html?article_type=' . rawurlencode($name);
      $order = $index + 1;
      $action = $term ? 'Reuse' : 'Create for Negi';
      WP_CLI::log("{$order}. {$action} {$name} ({$slug}) → {$url}");
      $description = $item['description'] ?? null;
      if ($description !== null && $term && $term->description !== $description &&
          tomato_get_article_type_papers($term) !== [self::PAPER]) {
        WP_CLI::warning("Skipped the description for {$name} ({$slug}) because the term is shared with another paper.");
        $description = null;
      }
      if ($description !== null && (!$term || $term->description !== $description)) {
        WP_CLI::log("   Description: {$description}");
      }
      $plan[] = [$name, $slug, $order, $url, $term, $description];
    }

    if (!$apply) {
      WP_CLI::success('Dry run complete. Pass --apply to perform the migration.');
      return;
    }

    $visible_keys = [];
    foreach ($plan as [$name, $slug, $order, $url, $term, $description]) {
      if (!$term) {
        $slug = self::create_term($name, $slug, $description ?? '')->slug;
      } elseif ($description !== null && $term->description !== $description) {
        $result = wp_update_term($term->term_id, self::TAXONOMY, ['description' => $description]);
        if (is_wp_error($result)) {
          throw new RuntimeException("Could not update the description for {$name}: " . $result->get_error_message());
        }
      }
      $key = sanitize_title($slug);
      self::save_setting($master, tomato_get_global_menu_setting_field_name('menu_order', $key), (string) $order);
      self::save_setting($master, tomato_get_global_menu_setting_field_name('menu_url', $key), $url);
      $visible_keys[] = $key;
    }

    $hidden = get_post_meta($master, 'hidden_menu_items', true);
    $remaining_hidden = array_values(array_diff((array) $hidden, $visible_keys));
    if (count($remaining_hidden) < count((array) $hidden)) {
      self::save_setting($master, 'hidden_menu_items', $remaining_hidden);
    }

    Tomato_Auto_Static_Build_Queue::request_build([self::PAPER], 'Negi article types and menu migration');
    WP_CLI::success('Negi article types and menu are configured. A Negi build was queued.');
  }

  private static function create_term(string $name, string $slug, string $description): WP_Term {
    // WordPress can return an existing term ID if an insert races with another
    // writer. Set ownership only on the term this invocation actually creates.
    $created_id = 0;
    $record_creation = static function ($term_id) use (&$created_id): void {
      $created_id = (int) $term_id;
    };
    add_action('created_article_type', $record_creation);
    try {
      $result = wp_insert_term($name, self::TAXONOMY, ['slug' => $slug, 'description' => $description]);
    } finally {
      remove_action('created_article_type', $record_creation);
    }

    if (is_wp_error($result)) {
      throw new RuntimeException("Could not create {$name}: " . $result->get_error_message());
    }
    $term = get_term((int) $result['term_id'], self::TAXONOMY);
    if (!$term instanceof WP_Term || $term->term_id !== $created_id) {
      throw new RuntimeException("Could not confirm a new term for {$name}. Review the term and retry.");
    }
    update_term_meta($term->term_id, 'article_type_papers', [self::PAPER]);
    if (tomato_get_article_type_papers($term) !== [self::PAPER]) {
      wp_delete_term($term->term_id, self::TAXONOMY);
      throw new RuntimeException("Could not save Negi ownership for {$name}.");
    }
    return $term;
  }

  private static function save_setting(int $master, string $key, $value): void {
    update_post_meta($master, $key, $value);
    if (get_post_meta($master, $key, true) !== $value) {
      throw new RuntimeException("Could not save {$key} for Negi newspaper master #{$master}.");
    }
  }
}

WP_CLI::add_command('negi migrate-article-types', [Negi_Article_Types_Migration::class, 'run']);
