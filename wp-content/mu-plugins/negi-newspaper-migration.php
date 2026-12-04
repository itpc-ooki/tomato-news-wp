<?php
/**
 * Plugin Name: Negi Newspaper Migration
 * Description: WP-CLI migration for the Negi newspaper master and CMS assignments.
 */

if (!defined('ABSPATH') || !defined('WP_CLI') || !WP_CLI) {
  return;
}

final class Negi_Newspaper_Migration {
  private const LEGACY = 'leek';
  private const PAPER = 'negi';
  private const TITLE = 'ねぎ新聞';

  /**
   * Set up the Negi newspaper and move CMS assignments to its canonical slug.
   *
   * ## OPTIONS
   *
   * [--apply]
   * : Apply the migration. The default is to print the plan.
   *
   * ## EXAMPLES
   *
   *     wp negi migrate-newspaper
   *     wp negi migrate-newspaper --apply
   */
  public static function run($args, $assoc_args): void {
    $apply = !empty($assoc_args['apply']);

    global $wpdb;
    $lock = 'negi-newspaper-' . md5(DB_NAME . ':' . $wpdb->prefix);
    if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== 1) {
      WP_CLI::error('Could not acquire the Negi migration lock.');
    }

    $error = null;
    try {
      self::migrate($apply);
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
    if (!post_type_exists('newspaper') || !class_exists('Tomato_Auto_Static_Build_Queue')) {
      throw new RuntimeException('Load the newspaper and static build plugins before running the migration.');
    }

    $master = self::find_master();
    $master_needs_update = !$master || $master->post_name !== self::PAPER
      || get_post_meta($master->ID, 'newspaper_slug', true) !== self::PAPER
      || get_post_meta($master->ID, 'output_subdir', true) !== self::PAPER;

    $terms = [];
    foreach (['category', 'paper'] as $taxonomy) {
      $terms[$taxonomy] = self::plan_term($taxonomy);
    }
    $ownership = self::plan_term_ownership();
    $surveys = get_posts([
      'post_type' => 'ja_survey_top',
      'post_status' => array_values(get_post_stati()),
      'meta_key' => 'survey_target_paper',
      'meta_value' => self::LEGACY,
      'numberposts' => -1,
      'fields' => 'ids',
    ]);

    WP_CLI::log(!$master
      ? 'Create a published ねぎ新聞 master with slug and output folder negi.'
      : ($master_needs_update
        ? "Update newspaper master #{$master->ID} in place to use negi."
        : "Newspaper master #{$master->ID} already uses negi."));
    foreach ($terms as $taxonomy => [$legacy, $canonical]) {
      $action = $legacy ? ($canonical ? 'Merge' : 'Rename') : ($canonical ? 'Keep' : 'Create');
      if (!$legacy && self::needs_paper_name_update($taxonomy, $canonical)) {
        $action = 'Rename';
      }
      WP_CLI::log("{$action} the {$taxonomy} term for negi.");
    }
    WP_CLI::log(sprintf('Update %d term ownership record(s) and %d JA survey target(s).', count($ownership), count($surveys)));
    if (!$apply) {
      WP_CLI::success('Dry run complete. Pass --apply to perform the migration.');
      return;
    }

    // These hooks normally queue all papers. Build Negi once the migration is complete.
    $queue = Tomato_Auto_Static_Build_Queue::class;
    remove_action('save_post_newspaper', [$queue, 'on_save_newspaper'], 10);
    remove_action('created_term', [$queue, 'on_terms_edited'], 10);
    remove_action('edited_term', [$queue, 'on_terms_edited'], 10);

    try {
      foreach ($terms as $taxonomy => [$legacy, $canonical]) {
        self::migrate_term($taxonomy, $legacy, $canonical);
      }
      foreach ($ownership as [$term_id, $key, $papers]) {
        self::check_result(update_term_meta($term_id, $key, $papers), "Save ownership for term #{$term_id}");
      }
      foreach ($surveys as $post_id) {
        self::check_result(update_post_meta($post_id, 'survey_target_paper', self::PAPER), "Save survey target for #{$post_id}");
      }
      if ($master_needs_update) {
        self::save_master($master);
      }
    } finally {
      add_action('save_post_newspaper', [$queue, 'on_save_newspaper'], 10, 3);
      add_action('created_term', [$queue, 'on_terms_edited'], 10, 3);
      add_action('edited_term', [$queue, 'on_terms_edited'], 10, 3);
    }

    $queue::request_build([self::PAPER], 'negi:newspaper-migration');
    WP_CLI::success('Negi now uses the negi slug and output folder. A Negi build was queued.');
  }

  private static function find_master(): ?WP_Post {
    $matches = [];
    $masters = get_posts([
      'post_type' => 'newspaper',
      'post_status' => ['publish', 'draft', 'pending', 'private', 'future'],
      'numberposts' => -1,
    ]);
    foreach ($masters as $post) {
      $slug = get_post_meta($post->ID, 'newspaper_slug', true);
      $output = get_post_meta($post->ID, 'output_subdir', true);
      $display_name = get_post_meta($post->ID, 'display_name', true);
      $known_slugs = [self::LEGACY, self::PAPER];
      $known_names = [self::TITLE, 'ネギ新聞'];
      if (in_array($slug, $known_slugs, true) || in_array($output, $known_slugs, true)
        || in_array($post->post_name, $known_slugs, true)
        || in_array(trim($post->post_title), $known_names, true)
        || in_array(trim((string) $display_name), $known_names, true)) {
        if ($slug !== '' && !in_array($slug, $known_slugs, true)) {
          throw new RuntimeException("Newspaper master #{$post->ID} has a conflicting slug: {$slug}.");
        }
        $matches[] = $post;
      }
    }
    if (count($matches) > 1) {
      $ids = implode(', ', wp_list_pluck($matches, 'ID'));
      throw new RuntimeException("Multiple newspaper masters match Negi (#{$ids}). Resolve the duplicate records before applying.");
    }
    return $matches[0] ?? null;
  }

  private static function save_master(?WP_Post $master): void {
    $fields = [
      'post_name' => self::PAPER,
      'meta_input' => [
        'newspaper_slug' => self::PAPER,
        '_newspaper_slug' => 'field_newspaper_slug',
        'output_subdir' => self::PAPER,
        '_output_subdir' => 'field_newspaper_output_subdir',
      ],
    ];
    $result = $master
      ? wp_update_post(['ID' => $master->ID] + $fields, true)
      : wp_insert_post([
        'post_type' => 'newspaper',
        'post_status' => 'publish',
        'post_title' => self::TITLE,
      ] + $fields, true);

    self::check_result($result, 'Save the Negi newspaper master');
    if (get_post_field('post_name', $result) !== self::PAPER
      || get_post_meta($result, 'newspaper_slug', true) !== self::PAPER
      || get_post_meta($result, 'output_subdir', true) !== self::PAPER) {
      throw new RuntimeException("Could not save both Negi fields on newspaper master #{$result}.");
    }
  }

  private static function plan_term(string $taxonomy): array {
    if (!taxonomy_exists($taxonomy)) {
      throw new RuntimeException("The {$taxonomy} taxonomy is unavailable.");
    }
    $legacy = get_term_by('slug', self::LEGACY, $taxonomy) ?: null;
    $canonical = get_term_by('slug', self::PAPER, $taxonomy) ?: null;
    $named_terms = get_terms([
      'taxonomy' => $taxonomy,
      'name' => [self::TITLE, 'ネギ新聞'],
      'hide_empty' => false,
    ]);
    self::check_result($named_terms, "Find existing Negi {$taxonomy} terms");
    foreach ($named_terms as $term) {
      if ($term->slug === self::PAPER || $term->term_id === ($legacy->term_id ?? null)) {
        continue;
      }
      if ($legacy) {
        throw new RuntimeException("Multiple legacy terms match Negi in {$taxonomy}. Review the terms before applying.");
      }
      $legacy = $term;
    }
    if ($legacy && $canonical) {
      if ((int) $legacy->parent !== (int) $canonical->parent) {
        throw new RuntimeException("The two {$taxonomy} terms have different parents. Review their hierarchy before applying.");
      }
      if ($legacy->description !== '' && $canonical->description !== '' && $legacy->description !== $canonical->description) {
        throw new RuntimeException("The two {$taxonomy} terms have different descriptions. Review the descriptions before applying.");
      }
      foreach (get_term_meta($legacy->term_id) as $key => $values) {
        $existing = get_term_meta($canonical->term_id, $key, false);
        if (array_diff(array_map('maybe_serialize', $existing), $values)) {
          throw new RuntimeException("The two {$taxonomy} terms have conflicting {$key} metadata.");
        }
      }
    }
    return [$legacy, $canonical];
  }

  private static function needs_paper_name_update(string $taxonomy, ?WP_Term $term): bool {
    return $taxonomy === 'paper' && $term && strcasecmp(trim($term->name), self::LEGACY) === 0;
  }

  private static function migrate_term(string $taxonomy, ?WP_Term $legacy, ?WP_Term $canonical): void {
    if (!$canonical) {
      $fields = ['slug' => self::PAPER];
      if (self::needs_paper_name_update($taxonomy, $legacy)) {
        $fields['name'] = self::PAPER;
      }
      $result = $legacy
        ? wp_update_term($legacy->term_id, $taxonomy, $fields)
        : wp_insert_term($taxonomy === 'paper' ? self::PAPER : self::TITLE, $taxonomy, $fields);
      self::check_result($result, "Set up the {$taxonomy} term");
      $updated_term = get_term((int) $result['term_id'], $taxonomy);
      if (!$updated_term instanceof WP_Term || $updated_term->slug !== self::PAPER) {
        throw new RuntimeException("Could not set the {$taxonomy} term slug to negi.");
      }
      return;
    }
    if ($legacy) {
      self::merge_terms($taxonomy, $legacy, $canonical);
    }
    if (self::needs_paper_name_update($taxonomy, $canonical)) {
      self::check_result(
        wp_update_term($canonical->term_id, $taxonomy, ['name' => self::PAPER]),
        'Rename the Negi paper term'
      );
    }
  }

  private static function merge_terms(string $taxonomy, WP_Term $legacy, WP_Term $canonical): void {
    $canonical_id = (int) $canonical->term_id;
    $legacy_id = (int) $legacy->term_id;
    $objects = get_objects_in_term($legacy_id, $taxonomy);
    self::check_result($objects, "Read {$taxonomy} assignments");
    foreach ($objects as $object_id) {
      $result = wp_set_object_terms((int) $object_id, [$canonical_id], $taxonomy, true);
      self::check_result($result, "Move {$taxonomy} assignment for object #{$object_id}");
    }
    $children = get_terms(['taxonomy' => $taxonomy, 'parent' => $legacy_id, 'hide_empty' => false, 'fields' => 'ids']);
    self::check_result($children, "Read {$taxonomy} children");
    foreach ($children as $child_id) {
      self::check_result(
        wp_update_term((int) $child_id, $taxonomy, ['parent' => $canonical_id]),
        "Move {$taxonomy} child #{$child_id}"
      );
    }
    if ($legacy->description !== '' && $canonical->description === '') {
      self::check_result(
        wp_update_term($canonical_id, $taxonomy, ['description' => $legacy->description]),
        "Copy the {$taxonomy} description"
      );
    }
    foreach (get_term_meta($legacy_id) as $key => $values) {
      $existing = get_term_meta($canonical_id, $key, false);
      $missing = array_count_values($values);
      foreach ($existing as $value) {
        $stored = (string) maybe_serialize($value);
        if (isset($missing[$stored])) {
          --$missing[$stored];
        }
      }
      foreach ($missing as $value => $count) {
        for ($i = 0; $i < $count; ++$i) {
          self::check_result(add_term_meta($canonical_id, $key, maybe_unserialize((string) $value)), "Copy {$taxonomy} metadata: {$key}");
        }
      }
    }
    if ($taxonomy === 'category' && (int) get_option('default_category') === $legacy_id) {
      self::check_result(update_option('default_category', $canonical_id), 'Migrate the default category');
    }
    self::check_result(wp_delete_term($legacy_id, $taxonomy), "Remove the merged legacy {$taxonomy} term");
  }

  private static function plan_term_ownership(): array {
    $changes = [];
    foreach (['article_type' => 'article_type_papers', 'variety_category' => 'variety_category_papers'] as $taxonomy => $key) {
      if (!taxonomy_exists($taxonomy)) {
        continue;
      }
      $ids = get_terms(['taxonomy' => $taxonomy, 'hide_empty' => false, 'fields' => 'ids']);
      self::check_result($ids, "Read {$taxonomy} terms");
      foreach ($ids as $id) {
        $papers = (array) get_term_meta($id, $key, true);
        if (in_array(self::LEGACY, $papers, true)) {
          $papers = array_map(static fn($paper) => $paper === self::LEGACY ? self::PAPER : $paper, $papers);
          $changes[] = [$id, $key, array_values(array_unique($papers))];
        }
      }
    }
    return $changes;
  }

  private static function check_result($result, string $operation): void {
    if (is_wp_error($result)) {
      throw new RuntimeException("{$operation}: " . $result->get_error_message());
    }
    if ($result === false || $result === 0) {
      throw new RuntimeException("{$operation} failed.");
    }
  }
}

WP_CLI::add_command('negi migrate-newspaper', [Negi_Newspaper_Migration::class, 'run']);
