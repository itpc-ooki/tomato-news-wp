<?php
/**
 * Tomato News - Market Data (MU Plugin)
 *
 * 管理画面で「最新の市況データ（価格/取引量）」を入力し、
 * static/{paper}/market.json を生成する。
 *
 * - CPT: market_data
 * - taxonomy: paper（既存があればそれを利用）
 * - meta:
 *   - market_date (Y-m-d)
 *   - market_variety (slug)
 *   - market_price (int)   // 円/kg
 *   - market_volume (int)  // トン
 *
 * JSONは「品目ごと」に最新1件＋直前1件を比較して差分と↑↓を入れる
 */

if (!defined('ABSPATH')) exit;

class Tomato_Market_Data {
    const CPT = 'market_data';
    const TAX_PAPER = 'paper';

    // 紙面ごとの品目。既存のトマト品目キーは変更しない。
    const VARIETIES_BY_PAPER = [
        'tomato' => [
            'big'   => '大玉トマト',
            'mid'   => '中玉トマト',
            'mini'  => 'ミニトマト',
            'first' => 'ファーストトマト',
        ],
        'ichigo' => [
            'ichigo'      => 'イチゴ',
            'amaou'       => 'あまおう',
            'tochiotome'  => 'とちおとめ',
            'tochiaika'   => 'とちあいか',
        ],
        'negi' => [
            'negi-white' => '白ネギ',
            'negi-green' => '青ネギ',
            'negi-small' => '小ネギ',
        ],
    ];

    const PAPER_LABELS = [
        'tomato'     => 'トマト新聞',
        'ichigo' => 'イチゴ新聞',
        'negi'   => 'ネギ新聞',
    ];

    public static function init(): void {
        add_action('init', [__CLASS__, 'register_cpt']);
        add_action('init', [__CLASS__, 'maybe_register_paper_taxonomy'], 20);

        add_action('add_meta_boxes', [__CLASS__, 'add_metabox']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_admin_assets']);
        add_action('save_post_' . self::CPT, [__CLASS__, 'save_meta'], 10, 2);
        add_action('trashed_post', [__CLASS__, 'handle_status_change'], 10, 1);
        add_action('untrashed_post', [__CLASS__, 'handle_status_change'], 10, 1);
        add_action('before_delete_post', [__CLASS__, 'handle_status_change'], 10, 1);
        add_action('set_object_terms', [__CLASS__, 'handle_term_change'], 10, 6);

        add_filter('manage_' . self::CPT . '_posts_columns', [__CLASS__, 'columns']);
        add_action('manage_' . self::CPT . '_posts_custom_column', [__CLASS__, 'column_content'], 10, 2);

        // 生成は重いので即時ではなく、短時間で1回だけ実行する（連続保存対策）
        add_action('tomato_market_export_event', [__CLASS__, 'export_json_for_paper']);

        // WP-CLIコマンド（手動生成用）
        if (defined('WP_CLI') && WP_CLI) {
            WP_CLI::add_command('tomato market export', [__CLASS__, 'cli_export']);
            WP_CLI::add_command('ichigo market seed', [__CLASS__, 'cli_seed_ichigo']);
            WP_CLI::add_command('negi market seed', [__CLASS__, 'cli_seed_negi']);
        }
    }

    public static function register_cpt(): void {
        register_post_type(self::CPT, [
            'labels' => [
                'name' => '市況データ',
                'singular_name' => '市況データ',
                'add_new' => '新規追加',
                'add_new_item' => '市況データを追加',
                'edit_item' => '市況データを編集',
            ],
            'public' => false,
            'show_ui' => true,
            'menu_position' => 25,
            'menu_icon' => 'dashicons-chart-line',
            'supports' => ['title'],
            'has_archive' => false,
        ]);
    }

    /**
     * 既に paper taxonomy がある前提のプロジェクトなので、
     * 無い場合だけ最低限のtaxonomyを作る（安全策）
     */
    public static function maybe_register_paper_taxonomy(): void {
        if (taxonomy_exists(self::TAX_PAPER)) {
            register_taxonomy_for_object_type(self::TAX_PAPER, self::CPT);
            return;
        }

        register_taxonomy(self::TAX_PAPER, [self::CPT], [
            'labels' => ['name' => '紙（paper）'],
            'public' => false,
            'show_ui' => true,
            'hierarchical' => false,
            'show_admin_column' => true,
        ]);
    }

    public static function enqueue_admin_assets(string $hook): void {
        if (!in_array($hook, ['post.php', 'post-new.php'], true)) return;

        $screen = get_current_screen();
        if (!$screen || $screen->post_type !== self::CPT) return;

        $asset_path = __DIR__ . '/market-data-admin.js';
        wp_enqueue_script(
            'tomato-market-data-admin',
            plugins_url('market-data-admin.js', __FILE__),
            [],
            file_exists($asset_path) ? (string)filemtime($asset_path) : null,
            true
        );
        wp_localize_script('tomato-market-data-admin', 'TomatoMarketDataConfig', [
            'varietiesByPaper' => self::VARIETIES_BY_PAPER,
        ]);
    }

    public static function add_metabox(): void {
        add_meta_box(
            'tomato_market_meta',
            '市況データ入力',
            [__CLASS__, 'render_metabox'],
            self::CPT,
            'normal',
            'high'
        );
    }

    public static function render_metabox(\WP_Post $post): void {
        wp_nonce_field('tomato_market_save', 'tomato_market_nonce');

        $market_date  = get_post_meta($post->ID, 'market_date', true);
        $variety      = get_post_meta($post->ID, 'market_variety', true);
        $price        = get_post_meta($post->ID, 'market_price', true);
        $volume       = get_post_meta($post->ID, 'market_volume', true);
        $paper        = self::get_paper_slug($post->ID);
        if (!array_key_exists($paper, self::VARIETIES_BY_PAPER)) $paper = 'tomato';
        $varieties    = self::get_varieties_for_paper($paper);

        if (!$market_date) $market_date = current_time('Y-m-d');

        ?>
        <style>
          .tm-row { display:flex; gap:16px; margin: 10px 0; flex-wrap: wrap; }
          .tm-field { min-width: 240px; }
          .tm-field label { display:block; font-weight:600; margin-bottom:6px; }
          .tm-field input, .tm-field select { width:100%; }
          .tm-help { color:#666; font-size:12px; margin-top:6px; }
        </style>

        <div class="tm-row">
          <div class="tm-field">
            <label>新聞</label>
            <select id="market_paper" name="market_paper">
              <?php foreach (self::PAPER_LABELS as $paper_slug => $paper_label): ?>
                <option value="<?php echo esc_attr($paper_slug); ?>" <?php selected($paper, $paper_slug); ?>>
                  <?php echo esc_html($paper_label); ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="tm-field">
            <label>日付</label>
            <input type="date" name="market_date" value="<?php echo esc_attr($market_date); ?>">
            <div class="tm-help">例：2026-02-03（この日付で「前回データ」と比較します）</div>
          </div>

          <div class="tm-field">
            <label>品目</label>
            <select id="market_variety" name="market_variety">
              <?php foreach ($varieties as $k => $label): ?>
                <option value="<?php echo esc_attr($k); ?>" <?php selected($variety, $k); ?>>
                  <?php echo esc_html($label); ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>

        <div class="tm-row">
          <div class="tm-field">
            <label>価格（円/kg）</label>
            <input type="number" name="market_price" value="<?php echo esc_attr($price); ?>" min="0" step="1" placeholder="例：878">
          </div>

          <div class="tm-field">
            <label>取引量（トン）</label>
            <input type="number" name="market_volume" value="<?php echo esc_attr($volume); ?>" min="0" step="1" placeholder="例：47">
          </div>
        </div>

        <div class="tm-help">
          保存すると <code>static/{paper}/market.json</code> を自動生成します（paper が未設定の場合は tomato 扱い）。
        </div>
        <?php
    }

    public static function save_meta(int $post_id, \WP_Post $post): void {
        if (!isset($_POST['tomato_market_nonce']) || !wp_verify_nonce($_POST['tomato_market_nonce'], 'tomato_market_save')) return;
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
        if (!current_user_can('edit_post', $post_id)) return;

        $market_date = isset($_POST['market_date']) ? sanitize_text_field($_POST['market_date']) : '';
        $paper       = isset($_POST['market_paper']) ? sanitize_key($_POST['market_paper']) : 'tomato';
        $variety     = isset($_POST['market_variety']) ? sanitize_text_field($_POST['market_variety']) : '';
        $price       = isset($_POST['market_price']) ? intval($_POST['market_price']) : 0;
        $volume      = isset($_POST['market_volume']) ? intval($_POST['market_volume']) : 0;

        if (!$market_date) $market_date = current_time('Y-m-d');
        if (!array_key_exists($paper, self::VARIETIES_BY_PAPER)) $paper = 'tomato';
        $varieties = self::get_varieties_for_paper($paper);
        if (!array_key_exists($variety, $varieties)) $variety = array_key_first($varieties);

        $previous_paper = self::get_paper_slug($post_id);

        update_post_meta($post_id, 'market_date', $market_date);
        update_post_meta($post_id, 'market_variety', $variety);
        update_post_meta($post_id, 'market_price', $price);
        update_post_meta($post_id, 'market_volume', $volume);

        if (taxonomy_exists(self::TAX_PAPER)) {
            wp_set_object_terms($post_id, $paper, self::TAX_PAPER, false);
        }

        // 連続保存でも1回にまとめる
        wp_clear_scheduled_hook('tomato_market_export_event', [$paper]);
        wp_schedule_single_event(time() + 5, 'tomato_market_export_event', [$paper]);
        if ($previous_paper !== $paper) {
            wp_clear_scheduled_hook('tomato_market_export_event', [$previous_paper]);
            wp_schedule_single_event(time() + 5, 'tomato_market_export_event', [$previous_paper]);
        }
    }


    public static function handle_status_change(int $post_id): void {
        $post = get_post($post_id);
        if (!($post instanceof \WP_Post) || ($post->post_type ?? '') !== self::CPT) {
            return;
        }

        self::export_json_for_paper(self::get_paper_slug($post_id));
    }

    public static function handle_term_change(int $object_id, $terms, $tt_ids, string $taxonomy, bool $append, $old_tt_ids): void {
        if ($taxonomy !== self::TAX_PAPER) {
            return;
        }

        $post = get_post($object_id);
        if (!($post instanceof \WP_Post) || ($post->post_type ?? '') !== self::CPT) {
            return;
        }

        self::export_json_for_paper(self::get_paper_slug((int)$object_id));
    }

    private static function get_paper_slug(int $post_id): string {
        $paper = 'tomato';
        $terms = wp_get_post_terms($post_id, self::TAX_PAPER);
        if (!is_wp_error($terms) && !empty($terms)) {
            $paper = $terms[0]->slug ?: $paper;
        }
        return $paper;
    }

    private static function get_varieties_for_paper(string $paper): array {
        return self::VARIETIES_BY_PAPER[$paper] ?? self::VARIETIES_BY_PAPER['tomato'];
    }

    public static function columns(array $cols): array {
        $cols['market_date'] = '日付';
        $cols['market_variety'] = '品目';
        $cols['market_price'] = '価格（円/kg）';
        $cols['market_volume'] = '取引量（トン）';
        return $cols;
    }

    public static function column_content(string $col, int $post_id): void {
        if ($col === 'market_date') {
            echo esc_html(get_post_meta($post_id, 'market_date', true));
            return;
        }
        if ($col === 'market_variety') {
            $v = get_post_meta($post_id, 'market_variety', true);
            $varieties = self::get_varieties_for_paper(self::get_paper_slug($post_id));
            echo esc_html($varieties[$v] ?? $v);
            return;
        }
        if ($col === 'market_price') {
            echo esc_html((int)get_post_meta($post_id, 'market_price', true));
            return;
        }
        if ($col === 'market_volume') {
            echo esc_html((int)get_post_meta($post_id, 'market_volume', true));
            return;
        }
    }

    /**
     * static/{paper}/market.json を生成する
     */
    public static function export_json_for_paper(string $paper): void {
        $paper = $paper ?: 'tomato';

        // 品目ごとに「最新1件」と「その直前1件」を取得して比較
        $items = [];
        $as_of_date = null;

        foreach (self::get_varieties_for_paper($paper) as $slug => $label) {
            $latest = self::get_latest_entry($paper, $slug);
            if (!$latest) {
                // データが無い品目は空で出す（フロントで “—” 表示しやすい）
                $items[] = [
                    'variety' => $label,
                    'variety_key' => $slug,
                    'price' => null,
                    'volume' => null,
                    'diff' => null,
                    'trend' => 'none',
                ];
                continue;
            }

            if (!empty($latest['date']) && ($as_of_date === null || strcmp($latest['date'], $as_of_date) > 0)) {
                $as_of_date = $latest['date'];
            }

            $prev = self::get_previous_entry($paper, $slug, $latest['date'], $latest['post_id']);

            $diff = null;
            $trend = 'none';
            if ($prev && is_numeric($prev['price'])) {
                $diff = (int)$latest['price'] - (int)$prev['price'];
                if ($diff > 0) $trend = 'up';
                elseif ($diff < 0) $trend = 'down';
                else $trend = 'same';
            }

            $items[] = [
                'variety' => $label,
                'variety_key' => $slug,
                'price' => (int)$latest['price'],
                'volume' => (int)$latest['volume'],
                'diff' => $diff,         // 例: 131 / -58 / 0 / null
                'trend' => $trend,       // up / down / same / none
            ];
        }

        $payload = [
            'paper' => $paper,
            'as_of' => $as_of_date ?: current_time('Y-m-d'),
            'unit' => ['price' => '円/kg', 'volume' => 'トン'],
            'items' => $items,
        ];

        $json = wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        $base_dir = self::get_static_dir();
        $out_dir  = trailingslashit($base_dir) . $paper;

        if (!is_dir($out_dir)) {
            wp_mkdir_p($out_dir);
        }

        $out_path = trailingslashit($out_dir) . 'market.json';
        file_put_contents($out_path, $json);
    }

    private static function get_static_dir(): string {
        // /var/www/html/static を狙う（README の構成に合わせる）
        // WP のABSPATHが /var/www/html/ なら ABSPATH . 'static' でOK
        return trailingslashit(ABSPATH) . 'static';
    }

    private static function get_latest_entry(string $paper, string $variety): ?array {
        $args = [
            'post_type' => self::CPT,
            'post_status' => ['publish', 'draft', 'pending', 'private'],
            'posts_per_page' => 1,
            'orderby' => 'meta_value',
            'order' => 'DESC',
            'meta_key' => 'market_date',
            'meta_query' => [
                [
                    'key' => 'market_variety',
                    'value' => $variety,
                    'compare' => '=',
                ],
            ],
            'tax_query' => [
                [
                    'taxonomy' => self::TAX_PAPER,
                    'field' => 'slug',
                    'terms' => [$paper],
                    'include_children' => false,
                    'operator' => 'IN',
                ],
            ],
        ];

        // paper未付与のデータも拾えるようにする（tomato扱い）
        // taxonomyが付いていない場合、tax_queryで弾かれるので、tomatoだけはfallbackで再検索
        $q = new WP_Query($args);
        if (!$q->have_posts() && $paper === 'tomato') {
            unset($args['tax_query']);
            $q = new WP_Query($args);
        }

        if (!$q->have_posts()) return null;

        $p = $q->posts[0];
        return [
            'post_id' => $p->ID,
            'date' => (string)get_post_meta($p->ID, 'market_date', true),
            'price' => (int)get_post_meta($p->ID, 'market_price', true),
            'volume' => (int)get_post_meta($p->ID, 'market_volume', true),
        ];
    }

    private static function get_previous_entry(string $paper, string $variety, string $before_date, int $exclude_post_id): ?array {
        $args = [
            'post_type' => self::CPT,
            'post_status' => ['publish', 'draft', 'pending', 'private'],
            'posts_per_page' => 1,
            'orderby' => 'meta_value',
            'order' => 'DESC',
            'meta_key' => 'market_date',
            'post__not_in' => [$exclude_post_id],
            'meta_query' => [
                'relation' => 'AND',
                [
                    'key' => 'market_variety',
                    'value' => $variety,
                    'compare' => '=',
                ],
                [
                    'key' => 'market_date',
                    'value' => $before_date,
                    'compare' => '<',
                    'type' => 'DATE',
                ],
            ],
            'tax_query' => [
                [
                    'taxonomy' => self::TAX_PAPER,
                    'field' => 'slug',
                    'terms' => [$paper],
                    'include_children' => false,
                    'operator' => 'IN',
                ],
            ],
        ];

        $q = new WP_Query($args);
        if (!$q->have_posts() && $paper === 'tomato') {
            unset($args['tax_query']);
            $q = new WP_Query($args);
        }
        if (!$q->have_posts()) return null;

        $p = $q->posts[0];
        return [
            'post_id' => $p->ID,
            'date' => (string)get_post_meta($p->ID, 'market_date', true),
            'price' => (int)get_post_meta($p->ID, 'market_price', true),
            'volume' => (int)get_post_meta($p->ID, 'market_volume', true),
        ];
    }

    /**
     * WP-CLI:
     *   wp tomato market export --paper=tomato
     *   wp tomato market export --paper=all
     */
    public static function cli_export(array $args, array $assoc_args): void {
        $paper = $assoc_args['paper'] ?? 'tomato';

        if ($paper === 'all') {
            // 既存のpaper taxonomyの全termを回す
            $papers = ['tomato'];
            if (taxonomy_exists(self::TAX_PAPER)) {
                $terms = get_terms(['taxonomy' => self::TAX_PAPER, 'hide_empty' => false]);
                if (!is_wp_error($terms)) {
                    $papers = array_values(array_unique(array_map(fn($t) => $t->slug, $terms)));
                }
            }
            foreach ($papers as $p) {
                self::export_json_for_paper($p);
                if (defined('WP_CLI') && WP_CLI) \WP_CLI::log("exported: static/{$p}/market.json");
            }
            return;
        }

        self::export_json_for_paper($paper);
        if (defined('WP_CLI') && WP_CLI) \WP_CLI::success("exported: static/{$paper}/market.json");
    }

    /**
     * Seed missing Negi market entries with zero price and volume.
     *
     * ## OPTIONS
     *
     * [--apply]
     * : Create the missing entries and queue a Negi build. The default is a dry run.
     */
    public static function cli_seed_negi(array $args, array $assoc_args): void {
        global $wpdb;
        // Serialize against the Negi migrations that update the paper term.
        $lock = 'negi-newspaper-' . md5(DB_NAME . ':' . $wpdb->prefix);
        if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== 1) {
            \WP_CLI::error('Could not acquire the Negi migration lock.');
        }

        $error = null;
        try {
            self::seed_missing_negi_market_entries(!empty($assoc_args['apply']));
        } catch (\RuntimeException $exception) {
            $error = $exception->getMessage();
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
        if ($error !== null) {
            \WP_CLI::error($error);
        }
    }

    private static function seed_missing_negi_market_entries(bool $apply): void {
        $paper = get_term_by('slug', 'negi', self::TAX_PAPER);
        $queue = Tomato_Auto_Static_Build_Queue::class;
        if (!$paper instanceof \WP_Term || !class_exists($queue)) {
            throw new \RuntimeException('The Negi paper term and static build queue are required. Run wp negi migrate-newspaper first if the term is missing.');
        }

        $date = current_time('Y-m-d');
        $missing = [];
        foreach (self::get_varieties_for_paper('negi') as $slug => $label) {
            $existing = self::get_latest_entry('negi', $slug);
            if ($existing) {
                \WP_CLI::log("Keep {$label} (post #{$existing['post_id']}).");
            } else {
                $missing[$slug] = $label;
                \WP_CLI::log("Create {$date} {$label} (price 0, volume 0).");
            }
        }

        if (!$apply) {
            \WP_CLI::success('Dry run complete. Pass --apply to seed the missing entries.');
            return;
        }

        // Queue only Negi after the new posts have their paper and market values.
        remove_action('save_post_' . self::CPT, [$queue, 'on_save_market_data'], 20);
        remove_action('transition_post_status', [$queue, 'on_transition_market_data_status'], 30);
        remove_action('set_object_terms', [__CLASS__, 'handle_term_change'], 10);
        remove_action('before_delete_post', [__CLASS__, 'handle_status_change'], 10);
        remove_action('before_delete_post', [$queue, 'on_deleted_market_data'], 30);
        remove_action('deleted_post', [$queue, 'on_deleted_post'], 10);
        try {
            foreach ($missing as $slug => $label) {
                self::create_negi_market_entry($paper, $date, $slug, $label);
            }
        } finally {
            add_action('save_post_' . self::CPT, [$queue, 'on_save_market_data'], 20, 3);
            add_action('transition_post_status', [$queue, 'on_transition_market_data_status'], 30, 3);
            add_action('set_object_terms', [__CLASS__, 'handle_term_change'], 10, 6);
            add_action('before_delete_post', [__CLASS__, 'handle_status_change'], 10, 1);
            add_action('before_delete_post', [$queue, 'on_deleted_market_data'], 30, 1);
            add_action('deleted_post', [$queue, 'on_deleted_post'], 10, 1);
            $queue::request_build(['negi'], 'Negi market data seed');
        }

        \WP_CLI::success(sprintf('Created %d Negi market entries. A Negi build was queued.', count($missing)));
    }

    private static function create_negi_market_entry(\WP_Term $paper, string $date, string $slug, string $label): void {
        $post_id = wp_insert_post([
            'post_type' => self::CPT,
            'post_status' => 'draft',
            'post_title' => "{$date} {$label}",
            'meta_input' => [
                'market_date' => $date,
                'market_variety' => $slug,
                'market_price' => 0,
                'market_volume' => 0,
            ],
        ], true);
        if (is_wp_error($post_id) || !$post_id) {
            throw new \RuntimeException("Could not create {$label}." . (is_wp_error($post_id) ? ' ' . $post_id->get_error_message() : ''));
        }

        $terms = wp_set_object_terms($post_id, [(int)$paper->term_id], self::TAX_PAPER);
        if (is_wp_error($terms)) {
            wp_delete_post($post_id, true);
            throw new \RuntimeException("Could not assign {$label} to Negi. " . $terms->get_error_message());
        }

        $published = wp_update_post(['ID' => $post_id, 'post_status' => 'publish'], true);
        if (is_wp_error($published) || !$published) {
            wp_delete_post($post_id, true);
            throw new \RuntimeException("Could not publish {$label}." . (is_wp_error($published) ? ' ' . $published->get_error_message() : ''));
        }
    }

    /**
     * Create or update one dated set of the four Ichigo market records.
     * Records are resolved by paper, variety and date, never by database ID.
     */
    public static function cli_seed_ichigo(array $args, array $assoc_args): void {
        $date = isset($assoc_args['date']) ? sanitize_text_field((string)$assoc_args['date']) : '';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            \WP_CLI::error('Pass --date in YYYY-MM-DD format.');
        }

        $raw = isset($assoc_args['data']) ? (string)$assoc_args['data'] : '';
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            \WP_CLI::error('Pass --data as valid JSON containing all four Ichigo varieties.');
        }

        $varieties = self::VARIETIES_BY_PAPER['ichigo'];
        foreach ($varieties as $slug => $label) {
            if (!isset($data[$slug]) || !is_array($data[$slug])) {
                \WP_CLI::error("Missing data for {$slug} ({$label}).");
            }
            foreach (['price', 'volume'] as $field) {
                if (!array_key_exists($field, $data[$slug]) ||
                    filter_var($data[$slug][$field], FILTER_VALIDATE_INT) === false ||
                    (int)$data[$slug][$field] < 0) {
                    \WP_CLI::error("{$slug}.{$field} must be a non-negative integer.");
                }
            }
        }

        $term = get_term_by('slug', 'ichigo', self::TAX_PAPER);
        if (!$term) {
            $created = wp_insert_term('イチゴ新聞', self::TAX_PAPER, ['slug' => 'ichigo']);
            if (is_wp_error($created)) {
                \WP_CLI::error($created->get_error_message());
            }
        }

        // Preserve legacy data while replacing the removed 紅ほっぺ variety.
        // Resolve records by taxonomy/meta because IDs differ by environment.
        $legacy = new \WP_Query([
            'post_type' => self::CPT,
            'post_status' => ['publish', 'draft', 'pending', 'private'],
            'posts_per_page' => -1,
            'fields' => 'ids',
            'meta_query' => [[
                'key' => 'market_variety',
                'value' => 'benihoppe',
                'compare' => '=',
            ]],
            'tax_query' => [[
                'taxonomy' => self::TAX_PAPER,
                'field' => 'slug',
                'terms' => ['ichigo'],
            ]],
        ]);

        foreach ($legacy->posts as $legacy_id) {
            $legacy_date = (string)get_post_meta($legacy_id, 'market_date', true);
            update_post_meta($legacy_id, 'market_variety', 'tochiaika');
            wp_update_post([
                'ID' => (int)$legacy_id,
                'post_title' => trim($legacy_date . ' とちあいか'),
            ]);
            \WP_CLI::log("Migrated legacy 紅ほっぺ record {$legacy_id} to とちあいか.");
        }

        foreach ($varieties as $slug => $label) {
            $query = new \WP_Query([
                'post_type' => self::CPT,
                'post_status' => ['publish', 'draft', 'pending', 'private'],
                'posts_per_page' => 1,
                'fields' => 'ids',
                'meta_query' => [
                    'relation' => 'AND',
                    ['key' => 'market_date', 'value' => $date, 'compare' => '='],
                    ['key' => 'market_variety', 'value' => $slug, 'compare' => '='],
                ],
                'tax_query' => [[
                    'taxonomy' => self::TAX_PAPER,
                    'field' => 'slug',
                    'terms' => ['ichigo'],
                ]],
            ]);

            $post_id = !empty($query->posts) ? (int)$query->posts[0] : 0;
            if (!$post_id) {
                $post_id = wp_insert_post([
                    'post_type' => self::CPT,
                    'post_status' => 'publish',
                    'post_title' => $date . ' ' . $label,
                ], true);
                if (is_wp_error($post_id)) {
                    \WP_CLI::error($post_id->get_error_message());
                }
                \WP_CLI::log("Created {$label}.");
            } else {
                wp_update_post(['ID' => $post_id, 'post_title' => $date . ' ' . $label]);
                \WP_CLI::log("Updated {$label}.");
            }

            update_post_meta($post_id, 'market_date', $date);
            update_post_meta($post_id, 'market_variety', $slug);
            update_post_meta($post_id, 'market_price', (int)$data[$slug]['price']);
            update_post_meta($post_id, 'market_volume', (int)$data[$slug]['volume']);
            wp_set_object_terms($post_id, 'ichigo', self::TAX_PAPER, false);
        }

        self::export_json_for_paper('ichigo');
        \WP_CLI::success('Seeded four Ichigo market records and exported static/ichigo/market.json.');
    }
}

Tomato_Market_Data::init();
