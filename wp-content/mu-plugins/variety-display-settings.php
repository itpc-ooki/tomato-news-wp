<?php
/**
 * Plugin Name: Variety display settings (MU)
 * Description: Per-paper display mode and per-SEASON variety-list image.
 */
if (!defined('ABSPATH')) exit;

function tomato_variety_display_papers(): array {
  $papers = tomato_get_available_papers_for_variety_points();
  foreach ($papers as $paper => $label) {
    if (!is_file(ABSPATH . 'static-src/' . $paper . '/variety.html')) unset($papers[$paper]);
  }
  return $papers;
}

function tomato_variety_display_option(string $paper): string {
  return 'tomato_variety_display_settings_' . $paper;
}

/** Read only. No default options or other existing settings are written. */
function tomato_get_variety_display_settings(string $paper): array {
  $raw = get_option(tomato_variety_display_option($paper), []);
  if (!is_array($raw)) $raw = [];
  return [
    'mode' => ($raw['mode'] ?? '') === 'image' ? 'image' : 'master',
    'images' => is_array($raw['images'] ?? null) ? $raw['images'] : [],
  ];
}

/** Full original image from the local uploads directory, never an arbitrary URL. */
function tomato_variety_display_image(int $id): ?array {
  if ($id <= 0 || !wp_attachment_is_image($id) || get_post_status($id) === 'trash') return null;
  // Use browser-displayable raster media; avoid active SVG content.
  if (!in_array(get_post_mime_type($id), ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif'], true)) return null;
  $uploads = wp_get_upload_dir();
  $basedir = (string) ($uploads['basedir'] ?? '');
  if ($basedir === '') return null;
  $base = realpath($basedir);
  if (!$base || !is_dir($base)) return null;
  $base = rtrim(wp_normalize_path($base), '/') . '/';
  $original = function_exists('wp_get_original_image_path') ? wp_get_original_image_path($id) : false;
  $actual = get_attached_file($id);
  foreach ([$original, $actual] as $file) {
    if (!$file || !is_string($file)) continue;
    $resolved = realpath($file);
    if (!$resolved || !is_file($resolved)) continue;
    $resolved = wp_normalize_path($resolved);
    if (strpos($resolved, $base) !== 0) continue;
    $relative = substr($resolved, strlen($base));
    if ($relative === '') continue;
    return [
      'url' => '/static/wp-content/uploads/' . implode('/', array_map('rawurlencode', explode('/', $relative))),
      'alt' => trim((string) get_post_meta($id, '_wp_attachment_image_alt', true)),
    ];
  }
  return null;
}

/** Export only active seasons for this paper; retain all saved references. */
function tomato_get_variety_display_payload(string $paper, array $seasons): array {
  $settings = tomato_get_variety_display_settings($paper);
  $images = [];
  if ($settings['mode'] === 'image') {
    foreach ($seasons as $key => $season) {
      $id = absint($settings['images'][$key] ?? 0);
      $image = tomato_variety_display_image($id);
      if ($image !== null) {
        if ($image['alt'] === '') $image['alt'] = (string) $season['name'] . 'の品種一覧';
        $images[$key] = $image;
      }
    }
  }
  return ['mode' => $settings['mode'], 'images' => (object) $images];
}

function tomato_variety_display_admin_url(string $paper): string {
  return add_query_arg(['post_type' => 'variety', 'page' => 'variety-display-settings', 'paper' => $paper], admin_url('edit.php'));
}

add_action('admin_menu', static function () {
  $hook = add_submenu_page(
    'edit.php?post_type=variety',
    '品種一覧の表示設定',
    '品種一覧の表示設定',
    'manage_options',
    'variety-display-settings',
    'tomato_render_variety_display_settings'
  );
  if (!$hook) return;
  add_action('admin_enqueue_scripts', static function ($current_hook) use ($hook) {
    if ($current_hook !== $hook) return;
    wp_enqueue_media();
    wp_enqueue_script(
      'tomato-variety-display-admin',
      plugins_url('variety-display-admin.js', __FILE__),
      ['jquery'],
      (string) filemtime(__DIR__ . '/variety-display-admin.js'),
      true
    );
  });
}, 31);

function tomato_render_variety_display_settings(): void {
  if (!current_user_can('manage_options')) wp_die('このページにアクセスする権限がありません。');
  $papers = tomato_variety_display_papers();
  if (!$papers) {
    echo '<div class="wrap"><h1>品種一覧の表示設定</h1><p>対象紙面がありません。</p></div>';
    return;
  }
  $paper = isset($_GET['paper']) && is_string($_GET['paper']) ? sanitize_title(wp_unslash($_GET['paper'])) : '';
  if (!isset($papers[$paper])) $paper = isset($papers['tomato']) ? 'tomato' : (string) array_key_first($papers);
  $labels = ['tomato' => 'トマト新聞', 'ichigo' => 'いちご新聞', 'negi' => 'ネギ新聞'];
  $settings = tomato_get_variety_display_settings($paper);
  $seasons = tomato_get_variety_season_definitions($paper);
  ?>
  <div class="wrap">
    <h1>品種一覧の表示設定</h1>
    <?php if (isset($_GET['saved']) && $_GET['saved'] === '1'): ?>
      <div class="notice notice-success is-dismissible"><p>表示設定を保存しました。</p></div>
    <?php endif; ?>
    <nav class="nav-tab-wrapper" aria-label="対象紙面">
      <?php foreach ($papers as $slug => $label): ?>
        <a class="nav-tab<?php echo $slug === $paper ? ' nav-tab-active' : ''; ?>" href="<?php echo esc_url(tomato_variety_display_admin_url($slug)); ?>"><?php echo esc_html($labels[$slug] ?? $label); ?></a>
      <?php endforeach; ?>
    </nav>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="tomato-variety-display-form">
      <input type="hidden" name="action" value="tomato_save_variety_display">
      <input type="hidden" name="selected_paper" value="<?php echo esc_attr($paper); ?>">
      <?php wp_nonce_field('tomato_save_variety_display_' . $paper); ?>
      <table class="form-table" role="presentation">
        <tr>
          <th scope="row">表示方法</th>
          <td>
            <fieldset>
              <label><input type="radio" name="display_mode" value="master" <?php checked($settings['mode'], 'master'); ?>> 品種マスタ（検索・一覧表示）</label>
              <p class="description">現在の品種マスタの登録内容を表示します。これが初期設定です。</p>
              <br>
              <label><input type="radio" name="display_mode" value="image" <?php checked($settings['mode'], 'image'); ?>> 画像表示</label>
              <p class="description">検索・品種一覧を非表示にし、選択中のSEASONに登録した画像を表示します。</p>
              <p class="description">表示方法を切り替えても、既存の品種マスタ・品種選びのポイント・登録画像は削除されません。</p>
            </fieldset>
          </td>
        </tr>
      </table>
      <div id="variety-display-image-settings">
        <h2>SEASON別の品種一覧画像</h2>
        <p>画像が登録されていないSEASONでは画像欄を表示しません。JPEG・PNG・WebP・GIF・AVIFに対応します。画像はクリックすると原寸で確認できます。</p>
        <?php if (!$seasons): ?><p>対象SEASONがありません。</p><?php endif; ?>
        <table class="form-table" role="presentation">
          <?php foreach ($seasons as $key => $season):
            $id = absint($settings['images'][$key] ?? 0);
            $preview = $id && wp_attachment_is_image($id) ? wp_get_attachment_image_url($id, 'medium') : false;
          ?>
            <tr data-variety-image-row>
              <th scope="row"><?php echo esc_html($season['name']); ?></th>
              <td>
                <input type="hidden" name="images[<?php echo esc_attr($key); ?>]" value="<?php echo esc_attr((string) $id); ?>" data-variety-image-id>
                <div data-variety-image-preview style="margin-bottom:10px;">
                  <?php if ($preview): ?><img src="<?php echo esc_url($preview); ?>" alt="" style="display:block;max-width:480px;width:100%;height:auto;">
                  <?php elseif ($id): ?><p>登録画像が見つかりません。画像を選択し直してください。</p>
                  <?php endif; ?>
                </div>
                <button class="button" type="button" data-variety-image-select>画像を選択・変更</button>
                <button class="button" type="button" data-variety-image-remove <?php if (!$id) echo 'hidden'; ?>>画像の登録を解除</button>
                <p class="description">登録解除はこの表示設定から画像を外すだけで、メディアライブラリのファイルは削除しません。</p>
              </td>
            </tr>
          <?php endforeach; ?>
        </table>
      </div>
      <?php submit_button('変更を保存'); ?>
    </form>
  </div>
  <?php
}

add_action('admin_post_tomato_save_variety_display', static function () {
  if (!current_user_can('manage_options')) wp_die('このページにアクセスする権限がありません。');
  $paper = isset($_POST['selected_paper']) && is_string($_POST['selected_paper']) ? sanitize_title(wp_unslash($_POST['selected_paper'])) : '';
  if (!isset(tomato_variety_display_papers()[$paper])) wp_die('対象紙面が正しくありません。');
  check_admin_referer('tomato_save_variety_display_' . $paper);
  $mode = isset($_POST['display_mode']) && is_string($_POST['display_mode']) ? wp_unslash($_POST['display_mode']) : '';
  if (!in_array($mode, ['master', 'image'], true)) wp_die('表示方法が正しくありません。');

  $settings = tomato_get_variety_display_settings($paper);
  $settings['mode'] = $mode;
  $posted = isset($_POST['images']) && is_array($_POST['images']) ? wp_unslash($_POST['images']) : [];
  foreach (tomato_get_variety_season_definitions($paper) as $key => $season) {
    if (!array_key_exists($key, $posted)) continue;
    $raw = $posted[$key];
    if (!is_scalar($raw) || !ctype_digit((string) $raw)) wp_die('画像IDが正しくありません。');
    $id = (int) $raw;
    // A stale image may remain registered while switching display mode;
    // explicit changes must always reference a valid local image.
    if ($id > 0 && $id !== absint($settings['images'][$key] ?? 0) && tomato_variety_display_image($id) === null) {
      wp_die('有効な画像をメディアライブラリから選択してください。');
    }
    $settings['images'][$key] = $id;
  }
  // Single paper option only. No post, taxonomy, attachment or points mutations.
  update_option(tomato_variety_display_option($paper), $settings, false);
  if (class_exists('Tomato_Auto_Static_Build_Queue')) {
    Tomato_Auto_Static_Build_Queue::request_build([$paper], 'variety_display_settings_saved');
  }
  wp_safe_redirect(add_query_arg('saved', '1', tomato_variety_display_admin_url($paper)));
  exit;
});
