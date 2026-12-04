<?php
/**
 * Plugin Name: Member Registration Manager
 * Description: WordPress-backed member registration with per-paper registration email templates, preview, test send, logging, and safer paper detection.
 * Version: 2.1.0
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('Member_Registration_Manager')) {
    final class Member_Registration_Manager {
        const OPTION_KEY = 'member_registration_mail_settings';
        const LOG_OPTION_KEY = 'member_registration_mail_logs';
        const NONCE_ACTION = 'member_registration_mail_settings';
        const META_PREFIX = 'tomato_member_';
        const LOG_LIMIT = 100;
        const MENU_SLUG = 'member-registration-mail-settings';
        const MEMBERS_MENU_SLUG = 'member-registration-members';
        const AUTH_TOKEN_HASH_META_KEY = 'tomato_member_auth_token_hash';
        const AUTH_TOKEN_EXPIRES_META_KEY = 'tomato_member_auth_token_expires';
        const AUTH_TOKEN_TTL = 2592000;
        const AUTH_TOKEN_HASH_PREFIX = 'member-v1:';
        const MEMBERS_TABLE = 'members';
        const RESET_TOKEN_HASH_COLUMN = 'reset_token_hash';
        const RESET_TOKEN_EXPIRES_COLUMN = 'reset_token_expires';

        private $mail_diagnostics = array();
        private $members_table_ensured = false;

        public function __construct() {
            add_action('rest_api_init', array($this, 'register_rest_routes'));
            add_action('admin_menu', array($this, 'register_admin_menu'));
            add_action('admin_init', array($this, 'handle_admin_actions'));
            add_action('admin_init', array($this, 'maybe_setup_members_storage'));
            add_action('rest_api_init', array($this, 'maybe_setup_members_storage'));
            add_action('wp_mail_failed', array($this, 'capture_wp_mail_failed'), 10, 1);
            add_action('phpmailer_init', array($this, 'capture_phpmailer_diagnostics'));
            if (defined('WP_CLI') && WP_CLI) {
                WP_CLI::add_command('member-registration migrate-paper-email', array($this, 'migrate_paper_email'));
            }
        }


        public function register_rest_routes() {
            register_rest_route('tomato-members/v1', '/register', array(
                'methods'             => 'POST',
                'callback'            => array($this, 'handle_register'),
                'permission_callback' => '__return_true',
            ));

            register_rest_route('tomato-members/v1', '/password-reset/request', array(
                'methods'             => 'POST',
                'callback'            => array($this, 'handle_password_reset_request'),
                'permission_callback' => '__return_true',
            ));

            register_rest_route('tomato-members/v1', '/password-reset/confirm', array(
                'methods'             => 'POST',
                'callback'            => array($this, 'handle_password_reset_confirm'),
                'permission_callback' => '__return_true',
            ));

            register_rest_route('tomato-members/v1', '/login', array(
                'methods'             => 'POST',
                'callback'            => array($this, 'handle_login'),
                'permission_callback' => '__return_true',
            ));

            register_rest_route('tomato-members/v1', '/me', array(
                'methods'             => 'POST',
                'callback'            => array($this, 'handle_me'),
                'permission_callback' => '__return_true',
            ));

            register_rest_route('tomato-members/v1', '/logout', array(
                'methods'             => 'POST',
                'callback'            => array($this, 'handle_logout'),
                'permission_callback' => '__return_true',
            ));

            register_rest_route('tomato-members/v1', '/profile', array(
                'methods'             => 'POST',
                'callback'            => array($this, 'handle_profile'),
                'permission_callback' => '__return_true',
            ));
        }

        public function register_admin_menu() {
            add_options_page(
                '会員登録メール設定',
                '会員登録メール設定',
                'manage_options',
                self::MENU_SLUG,
                array($this, 'render_admin_page')
            );

            add_users_page(
                '会員情報一覧',
                '会員情報一覧',
                'list_users',
                self::MEMBERS_MENU_SLUG,
                array($this, 'render_members_page')
            );
        }

        public function handle_admin_actions() {
            if (!is_admin()) {
                return;
            }

            if (!empty($_GET['page']) && $_GET['page'] === self::MEMBERS_MENU_SLUG && !empty($_GET['member_registration_export_csv'])) {
                if (!$this->current_user_can_manage_members()) {
                    return;
                }
                check_admin_referer('member_registration_export_csv');
                $paper = isset($_GET['paper']) ? wp_unslash($_GET['paper']) : '';
                $search = isset($_GET['s']) ? wp_unslash($_GET['s']) : '';
                $this->export_members_csv(array(
                    'paper'  => $paper,
                    'search' => $search,
                ));
            }

            if (!current_user_can('manage_options')) {
                return;
            }

            if (!empty($_POST['member_registration_settings_submit'])) {
                check_admin_referer(self::NONCE_ACTION);
                $raw = isset($_POST['settings']) && is_array($_POST['settings']) ? wp_unslash($_POST['settings']) : array();
                $sanitized = $this->sanitize_settings($raw);
                update_option(self::OPTION_KEY, $sanitized, false);
                $this->redirect_admin(array('updated' => 'true'));
            }

            if (!empty($_POST['member_registration_test_send_submit'])) {
                check_admin_referer(self::NONCE_ACTION);

                $paper = $this->sanitize_paper_slug(isset($_POST['test_paper']) ? wp_unslash($_POST['test_paper']) : '');
                $to = sanitize_email(isset($_POST['test_to']) ? wp_unslash($_POST['test_to']) : '');
                if (!$to) {
                    $this->redirect_admin(array('mail_test' => 'invalid_email'));
                }

                $result = $this->send_test_email($paper, $to);
                $this->redirect_admin(array(
                    'mail_test' => $result['success'] ? 'success' : 'failed',
                    'paper'     => $paper,
                ));
            }

            if (!empty($_POST['member_registration_clear_logs_submit'])) {
                check_admin_referer(self::NONCE_ACTION);
                update_option(self::LOG_OPTION_KEY, array(), false);
                $this->redirect_admin(array('logs_cleared' => 'true'));
            }
        }

        private function redirect_admin(array $args) {
            $redirect = add_query_arg(
                array_merge(array('page' => self::MENU_SLUG), $args),
                admin_url('options-general.php')
            );
            wp_safe_redirect($redirect);
            exit;
        }


        public function capture_wp_mail_failed($wp_error) {
            if (!is_wp_error($wp_error)) {
                return;
            }

            $data = $wp_error->get_error_data();
            $this->mail_diagnostics['wp_mail_failed'] = array(
                'message' => $wp_error->get_error_message(),
                'data'    => is_array($data) ? $data : array(),
            );
        }

        public function capture_phpmailer_diagnostics($phpmailer) {
            if (!is_object($phpmailer)) {
                return;
            }

            $this->mail_diagnostics['phpmailer'] = array(
                'mailer'      => isset($phpmailer->Mailer) ? (string) $phpmailer->Mailer : '',
                'host'        => isset($phpmailer->Host) ? (string) $phpmailer->Host : '',
                'port'        => isset($phpmailer->Port) ? (string) $phpmailer->Port : '',
                'sendmail'    => isset($phpmailer->Sendmail) ? (string) $phpmailer->Sendmail : '',
                'from'        => isset($phpmailer->From) ? (string) $phpmailer->From : '',
                'from_name'   => isset($phpmailer->FromName) ? (string) $phpmailer->FromName : '',
                'sender'      => isset($phpmailer->Sender) ? (string) $phpmailer->Sender : '',
                'contenttype' => isset($phpmailer->ContentType) ? (string) $phpmailer->ContentType : '',
            );
        }

        private function reset_mail_diagnostics() {
            $this->mail_diagnostics = array();
        }

        private function build_mail_failure_message($fallback = '') {
            $parts = array();

            if (!empty($this->mail_diagnostics['wp_mail_failed']['message'])) {
                $parts[] = 'wp_mail_failed: ' . $this->mail_diagnostics['wp_mail_failed']['message'];
            }

            if (!empty($this->mail_diagnostics['phpmailer'])) {
                $phpmailer = $this->mail_diagnostics['phpmailer'];
                $mailer = isset($phpmailer['mailer']) ? $phpmailer['mailer'] : '';
                $host = isset($phpmailer['host']) ? $phpmailer['host'] : '';
                $port = isset($phpmailer['port']) ? $phpmailer['port'] : '';
                $sendmail = isset($phpmailer['sendmail']) ? $phpmailer['sendmail'] : '';

                $diag = array();
                if ($mailer !== '') {
                    $diag[] = 'mailer=' . $mailer;
                }
                if ($host !== '') {
                    $diag[] = 'host=' . $host;
                }
                if ($port !== '') {
                    $diag[] = 'port=' . $port;
                }
                if ($sendmail !== '') {
                    $diag[] = 'sendmail=' . $sendmail;
                }
                if (!empty($diag)) {
                    $parts[] = 'PHPMailer(' . implode(', ', $diag) . ')';
                }

                if ($mailer === 'mail' && !function_exists('mail')) {
                    $parts[] = 'PHP mail() が無効です。';
                }
            }

            if (empty($parts)) {
                $parts[] = $fallback ? $fallback : 'wp_mail() が false を返しました。';
            }

            $parts[] = '送信基盤（SMTP / sendmail / Postfix 等）が未設定、またはサーバー側で mail() が利用できない可能性があります。';

            return implode(' ', array_unique(array_filter($parts)));
        }

        public function render_admin_page() {
            if (!current_user_can('manage_options')) {
                return;
            }

            $settings = $this->get_settings();
            $papers   = $this->get_papers();
            $logs     = $this->get_logs();
            $default_test_to = sanitize_email(wp_get_current_user()->user_email);
            ?>
            <div class="wrap">
                <h1>会員登録メール設定</h1>

                <?php if (!empty($_GET['updated'])) : ?>
                    <div class="notice notice-success is-dismissible"><p>会員登録メール設定を保存しました。</p></div>
                <?php endif; ?>
                <?php if (!empty($_GET['mail_test'])) : ?>
                    <?php if ($_GET['mail_test'] === 'success') : ?>
                        <div class="notice notice-success is-dismissible"><p>テストメールを送信しました。</p></div>
                    <?php elseif ($_GET['mail_test'] === 'invalid_email') : ?>
                        <div class="notice notice-error is-dismissible"><p>テスト送信先メールアドレスが不正です。</p></div>
                    <?php else : ?>
                        <div class="notice notice-error is-dismissible"><p>テストメール送信に失敗しました。ログを確認してください。</p></div>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if (!empty($_GET['logs_cleared'])) : ?>
                    <div class="notice notice-success is-dismissible"><p>送信ログを削除しました。</p></div>
                <?php endif; ?>

                <p>紙面ごとに件名・本文・送信元を設定できます。カテゴリーのスラッグを紙面名として使用します。</p>
                <p>使用できる置換タグ：<code>{{nickname}}</code> <code>{{email}}</code> <code>{{paper}}</code> <code>{{member_page_url}}</code> <code>{{registration_info}}</code> <code>{{site_name}}</code></p>
                <p>紙面は、登録APIの <code>paper</code> 値 → ドメイン名 → 既定値 <code>tomato</code> の順で自動判定します。</p>

                <form method="post" action="" style="margin:20px 0 28px; padding:16px; background:#fff; border:1px solid #ccd0d4; max-width:900px;">
                    <?php wp_nonce_field(self::NONCE_ACTION); ?>
                    <h2 style="margin-top:0;">テストメール送信</h2>
                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row"><label for="test_paper">紙面</label></th>
                            <td>
                                <select id="test_paper" name="test_paper">
                                    <?php foreach ($papers as $paper) : ?>
                                        <option value="<?php echo esc_attr($paper); ?>"><?php echo esc_html($paper); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="test_to">送信先メールアドレス</label></th>
                            <td>
                                <input id="test_to" type="email" class="regular-text" name="test_to" value="<?php echo esc_attr($default_test_to); ?>">
                            </td>
                        </tr>
                    </table>
                    <p>
                        <button type="submit" name="member_registration_test_send_submit" value="1" class="button button-secondary">テストメールを送信</button>
                    </p>
                </form>

                <form method="post" action="">
                    <?php wp_nonce_field(self::NONCE_ACTION); ?>
                    <input type="hidden" name="member_registration_settings_submit" value="1">

                    <?php foreach ($papers as $paper) :
                        $paper_settings = isset($settings[$paper]) && is_array($settings[$paper]) ? $settings[$paper] : $this->get_default_paper_settings($paper);
                        $preview = $this->render_template_for_preview($paper_settings, $paper);
                        ?>
                        <div style="max-width:1200px; margin:0 0 24px; background:#fff; border:1px solid #ccd0d4; padding:18px;">
                            <h2 style="margin-top:0;"><?php echo esc_html($paper); ?> registration email settings</h2>
                            <table class="form-table" role="presentation">
                                <tr>
                                    <th scope="row">有効</th>
                                    <td>
                                        <label>
                                            <input type="checkbox" name="settings[<?php echo esc_attr($paper); ?>][enabled]" value="1" <?php checked(!empty($paper_settings['enabled'])); ?>>
                                            送信する
                                        </label>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><label for="from_email_<?php echo esc_attr($paper); ?>">送信元メール</label></th>
                                    <td><input id="from_email_<?php echo esc_attr($paper); ?>" type="email" class="regular-text" name="settings[<?php echo esc_attr($paper); ?>][from_email]" value="<?php echo esc_attr($paper_settings['from_email']); ?>"></td>
                                </tr>
                                <tr>
                                    <th scope="row"><label for="from_name_<?php echo esc_attr($paper); ?>">送信者名</label></th>
                                    <td><input id="from_name_<?php echo esc_attr($paper); ?>" type="text" class="regular-text" name="settings[<?php echo esc_attr($paper); ?>][from_name]" value="<?php echo esc_attr($paper_settings['from_name']); ?>"></td>
                                </tr>
                                <tr>
                                    <th scope="row"><label for="subject_<?php echo esc_attr($paper); ?>">件名</label></th>
                                    <td><input id="subject_<?php echo esc_attr($paper); ?>" type="text" class="large-text" name="settings[<?php echo esc_attr($paper); ?>][subject]" value="<?php echo esc_attr($paper_settings['subject']); ?>"></td>
                                </tr>
                                <tr>
                                    <th scope="row"><label for="body_<?php echo esc_attr($paper); ?>">本文</label></th>
                                    <td><textarea id="body_<?php echo esc_attr($paper); ?>" name="settings[<?php echo esc_attr($paper); ?>][body]" rows="16" class="large-text code"><?php echo esc_textarea($paper_settings['body']); ?></textarea></td>
                                </tr>
                                <tr>
                                    <th scope="row">プレビュー</th>
                                    <td>
                                        <div style="border:1px solid #dcdcde; background:#f6f7f7; padding:12px; white-space:pre-wrap; font-family:monospace;"><?php echo esc_html($preview); ?></div>
                                    </td>
                                </tr>
                            </table>
                        </div>
                    <?php endforeach; ?>

                    <?php submit_button('設定を保存'); ?>
                </form>

                <div style="max-width:1200px; margin-top:32px; background:#fff; border:1px solid #ccd0d4; padding:18px;">
                    <div style="display:flex; align-items:center; justify-content:space-between; gap:16px; flex-wrap:wrap;">
                        <h2 style="margin:0;">送信ログ</h2>
                        <form method="post" action="" style="margin:0;">
                            <?php wp_nonce_field(self::NONCE_ACTION); ?>
                            <button type="submit" name="member_registration_clear_logs_submit" value="1" class="button button-secondary">ログを削除</button>
                        </form>
                    </div>
                    <?php if (empty($logs)) : ?>
                        <p>まだログはありません。</p>
                    <?php else : ?>
                        <table class="widefat striped" style="margin-top:12px;">
                            <thead>
                                <tr>
                                    <th style="width:170px;">日時</th>
                                    <th style="width:100px;">種別</th>
                                    <th style="width:120px;">紙面</th>
                                    <th style="width:220px;">宛先</th>
                                    <th style="width:90px;">結果</th>
                                    <th>詳細</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($logs as $log) : ?>
                                <tr>
                                    <td><?php echo esc_html(isset($log['created_at']) ? $log['created_at'] : ''); ?></td>
                                    <td><?php echo esc_html(isset($log['type']) ? $log['type'] : ''); ?></td>
                                    <td><?php echo esc_html(isset($log['paper']) ? $log['paper'] : ''); ?></td>
                                    <td><?php echo esc_html(isset($log['to']) ? $log['to'] : ''); ?></td>
                                    <td><?php echo !empty($log['success']) ? '<span style="color:#008a20;font-weight:700;">SUCCESS</span>' : '<span style="color:#b32d2e;font-weight:700;">FAILED</span>'; ?></td>
                                    <td><?php echo esc_html(isset($log['message']) ? $log['message'] : ''); ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>

                <div style="max-width:1200px; margin-top:24px; background:#fff; border:1px solid #ccd0d4; padding:18px;">
                    <h2 style="margin-top:0;">メール診断</h2>
                    <table class="widefat striped">
                        <tbody>
                            <tr><th style="width:240px;">home_url()</th><td><?php echo esc_html(home_url('/')); ?></td></tr>
                            <tr><th>PHP mail()</th><td><?php echo function_exists('mail') ? 'available' : 'unavailable'; ?></td></tr>
                            <tr><th>SMTP host (php.ini)</th><td><?php echo esc_html((string) ini_get('SMTP')); ?></td></tr>
                            <tr><th>sendmail_path</th><td><?php echo esc_html((string) ini_get('sendmail_path')); ?></td></tr>
                            <tr><th>想定される原因</th><td>このプラグイン自体は wp_mail() まで到達しています。ログに <code>wp_mail() が false</code> と出る場合、アプリ側テンプレートではなく、WordPress / PHPMailer の送信基盤（SMTP・sendmail・Postfix など）未設定が主原因です。</td></tr>
                        </tbody>
                    </table>
                </div>
                </div>
            </div>
            <?php
        }



        public function maybe_setup_members_storage() {
            $this->ensure_members_table();
        }

        private function get_members_table_name() {
            global $wpdb;
            return $wpdb->prefix . self::MEMBERS_TABLE;
        }

        private function ensure_members_table() {
            global $wpdb;

            if ($this->members_table_ensured) {
                return;
            }
            $this->members_table_ensured = true;

            $table = $this->get_members_table_name();
            $charset_collate = $wpdb->get_charset_collate();
            // Existing tables keep the legacy constraint until the explicit CLI migration is run.
            $indexes = $this->get_members_indexes();
            $email_key = isset($indexes['email'])
                ? 'UNIQUE KEY email (email)'
                : 'UNIQUE KEY paper_email (paper,email)';

            require_once ABSPATH . 'wp-admin/includes/upgrade.php';

            $sql = "CREATE TABLE {$table} (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                email VARCHAR(190) NOT NULL,
                password_hash VARCHAR(255) NOT NULL,
                nickname VARCHAR(191) NOT NULL DEFAULT '',
                gender VARCHAR(50) NOT NULL DEFAULT '',
                prefecture VARCHAR(100) NOT NULL DEFAULT '',
                city VARCHAR(100) NOT NULL DEFAULT '',
                occupation VARCHAR(100) NOT NULL DEFAULT '',
                ja_group_name VARCHAR(191) NOT NULL DEFAULT '',
                farm_scale VARCHAR(100) NOT NULL DEFAULT '',
                crop_1 VARCHAR(191) NOT NULL DEFAULT '',
                crop_2 VARCHAR(191) NOT NULL DEFAULT '',
                future_crop VARCHAR(191) NOT NULL DEFAULT '',
                interests LONGTEXT NULL,
                newsletter_preference VARCHAR(100) NOT NULL DEFAULT '',
                paper VARCHAR(100) NOT NULL DEFAULT '',
                auth_token_hash VARCHAR(255) NOT NULL DEFAULT '',
                auth_token_expires BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
                reset_token_hash VARCHAR(255) NOT NULL DEFAULT '',
                reset_token_expires BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
                legacy_wp_user_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY  (id),
                {$email_key},
                KEY paper (paper),
                KEY auth_token_expires (auth_token_expires),
                KEY reset_token_expires (reset_token_expires),
                KEY legacy_wp_user_id (legacy_wp_user_id)
            ) {$charset_collate};";

            dbDelta($sql);
        }

        private function get_members_indexes() {
            global $wpdb;
            $table = $this->get_members_table_name();
            $previous = $wpdb->suppress_errors(true);
            $rows = $wpdb->get_results("SHOW INDEX FROM `{$table}`", ARRAY_A);
            $wpdb->suppress_errors($previous);
            $indexes = array();
            foreach ((array) $rows as $row) {
                $indexes[$row['Key_name']][(int) $row['Seq_in_index']] = array(
                    $row['Column_name'], (int) $row['Non_unique'], $row['Sub_part'] ?? null,
                );
            }
            foreach ($indexes as &$columns) {
                ksort($columns);
            }
            return $indexes;
        }

        /**
         * Check or migrate the member email index. Dry-run unless --apply is supplied.
         *
         * ## OPTIONS
         *
         * [--apply]
         * : Replace the legacy index. Does not modify member rows.
         */
        public function migrate_paper_email($args, $assoc_args) {
            global $wpdb;
            $table = $this->get_members_table_name();
            $indexes = $this->get_members_indexes();
            $legacy = array(1 => array('email', 0, null));
            $target = array(1 => array('paper', 0, null), 2 => array('email', 0, null));

            if (empty($indexes['PRIMARY'])) {
                WP_CLI::error('The member table indexes could not be read. No changes made.');
            }
            foreach ($indexes as $name => $columns) {
                if (($name === 'email' && $columns !== $legacy)
                    || ($name === 'paper_email' && $columns !== $target)
                    || ($name !== 'email' && $columns === $legacy)) {
                    WP_CLI::error('Unexpected member email index layout. No changes made.');
                }
            }
            if (!isset($indexes['email'])) {
                if (isset($indexes['paper_email'])) {
                    WP_CLI::success('Per-paper email uniqueness is already active.');
                    return;
                }
                WP_CLI::error('Neither the legacy nor the target index exists. No changes made.');
            }

            $changes = isset($indexes['paper_email']) ? '' : 'ADD UNIQUE INDEX `paper_email` (`paper`, `email`), ';
            $sql = "ALTER TABLE `{$table}` {$changes}DROP INDEX `email`";
            if (!isset($assoc_args['apply'])) {
                WP_CLI::success('Dry run: ready to replace the global email index. No changes made.');
                return;
            }
            if ($wpdb->query($sql) === false) {
                WP_CLI::error('The index migration failed. Inspect the database error before retrying.');
            }
            $indexes = $this->get_members_indexes();
            if (isset($indexes['email']) || ($indexes['paper_email'] ?? array()) !== $target) {
                WP_CLI::error('Unexpected index layout after migration. Stop before accepting registrations.');
            }
            WP_CLI::success('Per-paper email uniqueness is active. No member rows were changed.');
        }
        private function get_member_db_columns() {
            return array(
                'email',
                'password_hash',
                'nickname',
                'gender',
                'prefecture',
                'city',
                'occupation',
                'ja_group_name',
                'farm_scale',
                'crop_1',
                'crop_2',
                'future_crop',
                'interests',
                'newsletter_preference',
                'paper',
                'auth_token_hash',
                'auth_token_expires',
                'reset_token_hash',
                'reset_token_expires',
                'legacy_wp_user_id',
                'created_at',
                'updated_at',
            );
        }

        private function sanitize_member_record(array $data) {
            $sanitized = array();
            $sanitized['email'] = sanitize_email(isset($data['email']) ? $data['email'] : '');
            $sanitized['password_hash'] = isset($data['password_hash']) ? (string) $data['password_hash'] : '';
            $sanitized['nickname'] = sanitize_text_field(isset($data['nickname']) ? $data['nickname'] : '');
            $sanitized['gender'] = sanitize_text_field(isset($data['gender']) ? $data['gender'] : '');
            $sanitized['prefecture'] = sanitize_text_field(isset($data['prefecture']) ? $data['prefecture'] : '');
            $sanitized['city'] = sanitize_text_field(isset($data['city']) ? $data['city'] : '');
            $sanitized['occupation'] = sanitize_text_field(isset($data['occupation']) ? $data['occupation'] : '');
            $sanitized['ja_group_name'] = sanitize_text_field(isset($data['ja_group_name']) ? $data['ja_group_name'] : '');
            $sanitized['farm_scale'] = sanitize_text_field(isset($data['farm_scale']) ? $data['farm_scale'] : '');
            $sanitized['crop_1'] = sanitize_text_field(isset($data['crop_1']) ? $data['crop_1'] : '');
            $sanitized['crop_2'] = sanitize_text_field(isset($data['crop_2']) ? $data['crop_2'] : '');
            $sanitized['future_crop'] = sanitize_text_field(isset($data['future_crop']) ? $data['future_crop'] : '');
            $sanitized['interests'] = $this->normalize_interests_for_storage(isset($data['interests']) ? $data['interests'] : array());
            $sanitized['newsletter_preference'] = sanitize_text_field(isset($data['newsletter_preference']) ? $data['newsletter_preference'] : '');
            $sanitized['paper'] = $this->sanitize_paper_slug(isset($data['paper']) ? $data['paper'] : '');
            $sanitized['auth_token_hash'] = isset($data['auth_token_hash']) ? (string) $data['auth_token_hash'] : '';
            $sanitized['auth_token_expires'] = isset($data['auth_token_expires']) ? (int) $data['auth_token_expires'] : 0;
            $sanitized['reset_token_hash'] = isset($data['reset_token_hash']) ? (string) $data['reset_token_hash'] : '';
            $sanitized['reset_token_expires'] = isset($data['reset_token_expires']) ? (int) $data['reset_token_expires'] : 0;
            $sanitized['legacy_wp_user_id'] = isset($data['legacy_wp_user_id']) ? (int) $data['legacy_wp_user_id'] : 0;
            $sanitized['created_at'] = isset($data['created_at']) && $data['created_at'] ? (string) $data['created_at'] : current_time('mysql');
            $sanitized['updated_at'] = isset($data['updated_at']) && $data['updated_at'] ? (string) $data['updated_at'] : current_time('mysql');
            return $sanitized;
        }

        private function get_member_db_formats(array $data) {
            $formats = array();
            foreach ($data as $key => $value) {
                if (in_array($key, array('auth_token_expires', 'reset_token_expires', 'legacy_wp_user_id'), true)) {
                    $formats[] = '%d';
                } else {
                    $formats[] = '%s';
                }
            }
            return $formats;
        }

        private function insert_member(array $data) {
            global $wpdb;
            $this->ensure_members_table();
            $table = $this->get_members_table_name();
            $sanitized = $this->sanitize_member_record($data);
            $result = $wpdb->insert($table, $sanitized, $this->get_member_db_formats($sanitized));
            if ($result === false) {
                return false;
            }
            return (int) $wpdb->insert_id;
        }

        private function update_member($member_id, array $data) {
            global $wpdb;
            $this->ensure_members_table();
            $table = $this->get_members_table_name();
            $allowed = array_flip($this->get_member_db_columns());
            $filtered = array();
            foreach ($data as $key => $value) {
                if (isset($allowed[$key])) {
                    $filtered[$key] = $value;
                }
            }
            if (empty($filtered)) {
                return true;
            }
            $sanitized = $this->sanitize_member_record($filtered + array('updated_at' => current_time('mysql')));
            $to_update = array();
            foreach ($filtered as $key => $_) {
                $to_update[$key] = $sanitized[$key];
            }
            if (!isset($to_update['updated_at'])) {
                $to_update['updated_at'] = current_time('mysql');
            }
            return false !== $wpdb->update($table, $to_update, array('id' => (int) $member_id), $this->get_member_db_formats($to_update), array('%d'));
        }

        private function get_member_by_email($email, $paper) {
            global $wpdb;
            $this->ensure_members_table();
            $email = sanitize_email($email);
            if ($email === '') {
                return null;
            }
            $table = $this->get_members_table_name();
            return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE paper = %s AND email = %s LIMIT 1", $paper, $email), ARRAY_A);
        }

        private function get_member_by_id($member_id) {
            global $wpdb;
            $this->ensure_members_table();
            $table = $this->get_members_table_name();
            $member_id = (int) $member_id;
            if ($member_id <= 0) {
                return null;
            }
            return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d LIMIT 1", $member_id), ARRAY_A);
        }

        private function get_member_by_login_identifier($login, $paper) {
            $raw_login = is_string($login) ? wp_unslash($login) : '';
            $candidates = array();

            $primary = sanitize_email($raw_login);
            if ($primary !== '') {
                $candidates[] = $primary;
            }

            if (strpos($raw_login, ' ') !== false) {
                $plus_restored = sanitize_email(str_replace(' ', '+', $raw_login));
                if ($plus_restored !== '') {
                    $candidates[] = $plus_restored;
                }
            }

            $candidates = array_values(array_unique(array_filter($candidates, 'strlen')));
            foreach ($candidates as $candidate) {
                $member = $this->get_member_by_email($candidate, $paper);
                if ($member) {
                    return $member;
                }
            }

            return null;
        }

        private function find_member_by_auth_token($token, $member_id = null) {
            // The selector finds the member row. The full bearer token authenticates it.
            if (preg_match('/\Am1\.([1-9][0-9]*)\.[a-f0-9]{48}\z/', $token, $parts)) {
                $member = $this->get_member_by_id($parts[1]);
                $hash = (string) ($member['auth_token_hash'] ?? '');
                $prefix = self::AUTH_TOKEN_HASH_PREFIX;
                return strpos($hash, $prefix) === 0 && wp_check_password($token, substr($hash, strlen($prefix)))
                    ? $member
                    : null;
            }

            if (!preg_match('/\A[A-Za-z0-9]{48}\z/', $token)) {
                return null;
            }

            // Updated clients can resolve pre-release tokens by member ID too.
            if ($member_id !== null) {
                $id = filter_var($member_id, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
                $member = $id === false ? null : $this->get_member_by_id($id);
                return $member && !empty($member['auth_token_hash']) && wp_check_password($token, $member['auth_token_hash'])
                    ? $member
                    : null;
            }

            global $wpdb;
            $this->ensure_members_table();
            $table = $this->get_members_table_name();
            // Older clients can still use their legacy tokens until those sessions expire.
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$table} WHERE auth_token_expires > %d AND auth_token_hash NOT LIKE %s",
                time(),
                $wpdb->esc_like(self::AUTH_TOKEN_HASH_PREFIX) . '%'
            ), ARRAY_A);
            foreach ((array) $rows as $row) {
                if (!empty($row['auth_token_hash']) && wp_check_password($token, $row['auth_token_hash'])) {
                    return $row;
                }
            }
            return null;
        }

        private function normalize_interests_for_storage($value) {
            if (is_string($value)) {
                $decoded = json_decode($value, true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                    $value = $decoded;
                } else {
                    $value = array_filter(array_map('trim', explode(',', $value)));
                }
            }
            if (!is_array($value)) {
                $value = array();
            }
            $value = array_values(array_filter(array_map('sanitize_text_field', $value), 'strlen'));
            return wp_json_encode($value, JSON_UNESCAPED_UNICODE);
        }

        private function parse_member_interests($value) {
            if (is_array($value)) {
                return array_values(array_filter(array_map('strval', $value), 'strlen'));
            }
            $decoded = json_decode((string) $value, true);
            if (is_array($decoded)) {
                return array_values(array_filter(array_map('strval', $decoded), 'strlen'));
            }
            return array_values(array_filter(array_map('trim', explode(',', (string) $value)), 'strlen'));
        }

        private function build_member_row_from_member(array $member) {
            $paper = $this->sanitize_paper_slug(isset($member['paper']) ? $member['paper'] : '');
            if ($paper === '') {
                $paper = 'tomato';
            }
            $interests = $this->parse_member_interests(isset($member['interests']) ? $member['interests'] : '');
            return array(
                'id'                    => (int) $member['id'],
                'registered_at'         => mysql2date('Y-m-d H:i:s', isset($member['created_at']) ? $member['created_at'] : current_time('mysql'), false),
                'registered_at_mysql'   => isset($member['created_at']) ? $member['created_at'] : current_time('mysql'),
                'paper'                 => $paper,
                'paper_label'           => $this->get_paper_label($paper),
                'email'                 => isset($member['email']) ? (string) $member['email'] : '',
                'nickname'              => isset($member['nickname']) ? (string) $member['nickname'] : '',
                'gender'                => isset($member['gender']) ? (string) $member['gender'] : '',
                'prefecture'            => isset($member['prefecture']) ? (string) $member['prefecture'] : '',
                'city'                  => isset($member['city']) ? (string) $member['city'] : '',
                'occupation'            => isset($member['occupation']) ? (string) $member['occupation'] : '',
                'ja_group_name'           => isset($member['ja_group_name']) ? (string) $member['ja_group_name'] : '',
                'farm_scale'            => isset($member['farm_scale']) ? (string) $member['farm_scale'] : '',
                'crop_1'                => isset($member['crop_1']) ? (string) $member['crop_1'] : '',
                'crop_2'                => isset($member['crop_2']) ? (string) $member['crop_2'] : '',
                'future_crop'           => isset($member['future_crop']) ? (string) $member['future_crop'] : '',
                'interests'             => implode('、', $interests),
                'interests_array'       => $interests,
                'newsletter_preference' => isset($member['newsletter_preference']) ? (string) $member['newsletter_preference'] : '',
                'updated_at'            => isset($member['updated_at']) ? (string) $member['updated_at'] : current_time('mysql'),
            );
        }

        private function build_member_row_from_wp_user(WP_User $user) {
            $row = $this->build_member_row($user);
            $row['registered_at_mysql'] = $user->user_registered;
            return $row;
        }

        private function member_email_exists($email, $paper, $exclude_member_id = 0) {
            $member = $this->get_member_by_email($email, $paper);
            if (!$member) {
                return false;
            }
            return (int) $member['id'] !== (int) $exclude_member_id;
        }

        public function render_members_page() {
            if (!$this->current_user_can_manage_members()) {
                return;
            }

            $paper_filter = isset($_GET['paper']) ? $this->sanitize_member_filter_paper(wp_unslash($_GET['paper'])) : '';
            $search_filter = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
            $paged = isset($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1;
            $per_page = 50;

            $result = $this->get_registered_members(array(
                'paper'    => $paper_filter,
                'search'   => $search_filter,
                'paged'    => $paged,
                'per_page' => $per_page,
            ));

            $export_url = wp_nonce_url(add_query_arg(array(
                'page'                           => self::MEMBERS_MENU_SLUG,
                'paper'                          => $paper_filter,
                's'                              => $search_filter,
                'member_registration_export_csv' => '1',
            ), admin_url('users.php')), 'member_registration_export_csv');

            $base_url = add_query_arg(array(
                'page'  => self::MEMBERS_MENU_SLUG,
                'paper' => $paper_filter,
                's'     => $search_filter,
            ), admin_url('users.php'));
            ?>
            <div class="wrap">
                <h1>会員情報一覧</h1>
                <p>フロントエンド会員登録から作成されたユーザー情報を確認できます。絞り込み結果をCSVでダウンロードすることもできます。</p>

                <form method="get" action="" style="margin:16px 0 20px;">
                    <input type="hidden" name="page" value="<?php echo esc_attr(self::MEMBERS_MENU_SLUG); ?>">
                    <div style="display:flex; gap:12px; align-items:flex-end; flex-wrap:wrap;">
                        <div>
                            <label for="member-paper-filter" style="display:block; font-weight:600; margin-bottom:4px;">紙面</label>
                            <select id="member-paper-filter" name="paper">
                                <option value="">すべて</option>
                                <?php foreach ($this->get_papers() as $paper) : ?>
                                    <option value="<?php echo esc_attr($paper); ?>" <?php selected($paper_filter, $paper); ?>><?php echo esc_html($this->get_paper_label($paper)); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label for="member-search-filter" style="display:block; font-weight:600; margin-bottom:4px;">検索</label>
                            <input id="member-search-filter" type="search" name="s" value="<?php echo esc_attr($search_filter); ?>" placeholder="メールアドレス / ニックネーム / 都道府県 など" class="regular-text">
                        </div>
                        <div style="display:flex; gap:8px;">
                            <?php submit_button('絞り込む', 'secondary', '', false); ?>
                            <a href="<?php echo esc_url($export_url); ?>" class="button button-primary">CSVダウンロード</a>
                        </div>
                    </div>
                </form>

                <p>対象件数: <strong><?php echo esc_html(number_format_i18n($result['total'])); ?></strong> 件</p>

                <?php if (empty($result['items'])) : ?>
                    <div class="notice notice-info"><p>該当する会員情報はありません。</p></div>
                <?php else : ?>
                    <table class="widefat striped" style="margin-top:12px;">
                        <thead>
                            <tr>
                                <th style="width:70px;">ID</th>
                                <th style="width:140px;">登録日時</th>
                                <th style="width:110px;">紙面</th>
                                <th style="width:160px;">メールアドレス</th>
                                <th style="width:120px;">ニックネーム</th>
                                <th style="width:80px;">性別</th>
                                <th style="width:100px;">都道府県</th>
                                <th style="width:120px;">市町村</th>
                                <th style="width:120px;">職業</th>
                                <th style="width:140px;">JA部会名</th>
                                <th style="width:110px;">営農規模</th>
                                <th style="width:120px;">栽培品目1</th>
                                <th style="width:120px;">栽培品目2</th>
                                <th style="width:140px;">今後栽培したい品目</th>
                                <th>興味・関心</th>
                                <th style="width:110px;">情報配信</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($result['items'] as $item) : ?>
                                <tr>
                                    <td><?php echo esc_html($item['id']); ?></td>
                                    <td><?php echo esc_html($item['registered_at']); ?></td>
                                    <td><?php echo esc_html($item['paper_label']); ?></td>
                                    <td><a href="mailto:<?php echo esc_attr($item['email']); ?>"><?php echo esc_html($item['email']); ?></a></td>
                                    <td><?php echo esc_html($item['nickname']); ?></td>
                                    <td><?php echo esc_html($item['gender']); ?></td>
                                    <td><?php echo esc_html($item['prefecture']); ?></td>
                                    <td><?php echo esc_html($item['city']); ?></td>
                                    <td><?php echo esc_html($item['occupation']); ?></td>
                                    <td><?php echo esc_html($item['ja_group_name']); ?></td>
                                    <td><?php echo esc_html($item['farm_scale']); ?></td>
                                    <td><?php echo esc_html($item['crop_1']); ?></td>
                                    <td><?php echo esc_html($item['crop_2']); ?></td>
                                    <td><?php echo esc_html($item['future_crop']); ?></td>
                                    <td><?php echo esc_html($item['interests']); ?></td>
                                    <td><?php echo esc_html($item['newsletter_preference']); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>

                    <?php
                    $total_pages = max(1, (int) ceil($result['total'] / $per_page));
                    if ($total_pages > 1) {
                        echo '<div class="tablenav"><div class="tablenav-pages" style="margin:12px 0 0;">';
                        echo wp_kses_post(paginate_links(array(
                            'base'      => add_query_arg('paged', '%#%', $base_url),
                            'format'    => '',
                            'current'   => $paged,
                            'total'     => $total_pages,
                            'prev_text' => '«',
                            'next_text' => '»',
                        )));
                        echo '</div></div>';
                    }
                    ?>
                <?php endif; ?>
            </div>
            <?php
        }

        private function current_user_can_manage_members() {
            return current_user_can('list_users') || current_user_can('manage_options');
        }

        private function sanitize_member_filter_paper($paper) {
            $paper = sanitize_key((string) $paper);
            if ($paper === '') {
                return '';
            }

            $papers = $this->get_papers();
            return in_array($paper, $papers, true) ? $paper : '';
        }
        private function get_registered_members(array $args = array()) {
            global $wpdb;
            $this->ensure_members_table();

            $paper = isset($args['paper']) ? $this->sanitize_member_filter_paper($args['paper']) : '';
            $search = isset($args['search']) ? sanitize_text_field($args['search']) : '';
            $paged = isset($args['paged']) ? max(1, (int) $args['paged']) : 1;
            $per_page = isset($args['per_page']) ? max(1, (int) $args['per_page']) : 50;

            $table = $this->get_members_table_name();
            $rows = $wpdb->get_results("SELECT * FROM {$table} ORDER BY created_at DESC, id DESC", ARRAY_A);

            $items = array();
            foreach ((array) $rows as $row) {
                $item = $this->build_member_row_from_member($row);
                if ($paper !== '' && $item['paper'] !== $paper) {
                    continue;
                }
                if ($search !== '' && !$this->member_row_matches_search($item, $search)) {
                    continue;
                }
                $items[] = $item;
            }

            $total = count($items);
            $offset = ($paged - 1) * $per_page;
            $paged_items = array_slice($items, $offset, $per_page);

            return array(
                'items' => $paged_items,
                'total' => $total,
            );
        }


        private function is_registered_member_user($user) {
            if (!($user instanceof WP_User)) {
                return false;
            }

            $user_id = (int) $user->ID;
            if ($user_id <= 0) {
                return false;
            }

            $meta_keys = array(
                self::META_PREFIX . 'paper',
                self::META_PREFIX . 'nickname',
                self::META_PREFIX . 'gender',
                self::META_PREFIX . 'prefecture',
                self::META_PREFIX . 'city',
                self::META_PREFIX . 'occupation',
                self::META_PREFIX . 'ja_group_name',
                self::META_PREFIX . 'farm_scale',
                self::META_PREFIX . 'crop_1',
                self::META_PREFIX . 'crop_2',
                self::META_PREFIX . 'future_crop',
                self::META_PREFIX . 'interests',
                self::META_PREFIX . 'newsletter_preference',
            );

            foreach ($meta_keys as $meta_key) {
                $value = get_user_meta($user_id, $meta_key, true);
                if (is_array($value) && !empty($value)) {
                    return true;
                }
                if (!is_array($value) && $value !== '' && $value !== null) {
                    return true;
                }
            }

            return false;
        }

        private function build_member_row(WP_User $user) {
            $user_id = (int) $user->ID;
            $paper = $this->sanitize_paper_slug(get_user_meta($user_id, self::META_PREFIX . 'paper', true));
            if ($paper === '') {
                $paper = 'tomato';
            }
            $interests = get_user_meta($user_id, self::META_PREFIX . 'interests', true);
            if (!is_array($interests)) {
                $interests = array_filter(array_map('trim', explode(',', (string) $interests)));
            }

            return array(
                'id'                    => $user_id,
                'registered_at'         => mysql2date('Y-m-d H:i:s', $user->user_registered, false),
                'paper'                 => $paper,
                'paper_label'           => $this->get_paper_label($paper),
                'email'                 => (string) $user->user_email,
                'nickname'              => (string) get_user_meta($user_id, self::META_PREFIX . 'nickname', true),
                'gender'                => (string) get_user_meta($user_id, self::META_PREFIX . 'gender', true),
                'prefecture'            => (string) get_user_meta($user_id, self::META_PREFIX . 'prefecture', true),
                'city'                  => (string) get_user_meta($user_id, self::META_PREFIX . 'city', true),
                'occupation'            => (string) get_user_meta($user_id, self::META_PREFIX . 'occupation', true),
                'ja_group_name'           => (string) get_user_meta($user_id, self::META_PREFIX . 'ja_group_name', true),
                'farm_scale'            => (string) get_user_meta($user_id, self::META_PREFIX . 'farm_scale', true),
                'crop_1'                => (string) get_user_meta($user_id, self::META_PREFIX . 'crop_1', true),
                'crop_2'                => (string) get_user_meta($user_id, self::META_PREFIX . 'crop_2', true),
                'future_crop'           => (string) get_user_meta($user_id, self::META_PREFIX . 'future_crop', true),
                'interests'             => implode('、', array_map('strval', $interests)),
                'newsletter_preference' => (string) get_user_meta($user_id, self::META_PREFIX . 'newsletter_preference', true),
            );
        }

        private function member_row_matches_search(array $row, $search) {
            $needle = function_exists('mb_strtolower') ? mb_strtolower((string) $search) : strtolower((string) $search);
            foreach ($row as $value) {
                if (is_array($value)) {
                    $value = implode(' ', array_map('strval', $value));
                }
                $haystack = function_exists('mb_strtolower') ? mb_strtolower((string) $value) : strtolower((string) $value);
                if ($needle !== '' && strpos($haystack, $needle) !== false) {
                    return true;
                }
            }
            return false;
        }

        private function export_members_csv(array $args = array()) {
            $result = $this->get_registered_members(array(
                'paper'    => isset($args['paper']) ? $args['paper'] : '',
                'search'   => isset($args['search']) ? $args['search'] : '',
                'paged'    => 1,
                'per_page' => PHP_INT_MAX,
            ));

            $filename = 'member-accounts-' . current_time('Ymd-His') . '.csv';

            nocache_headers();
            header('Content-Type: text/csv; charset=UTF-8');
            header('Content-Disposition: attachment; filename=' . $filename);

            $output = fopen('php://output', 'w');
            if ($output === false) {
                exit;
            }

            fwrite($output, chr(0xEF) . chr(0xBB) . chr(0xBF));

            $columns = $this->get_member_csv_columns();
            fputcsv($output, array_values($columns));

            foreach ($result['items'] as $item) {
                $row = array();
                foreach (array_keys($columns) as $key) {
                    $row[] = isset($item[$key]) ? $item[$key] : '';
                }
                fputcsv($output, $row);
            }

            fclose($output);
            exit;
        }

        private function get_member_csv_columns() {
            return array(
                'id'                    => 'ID',
                'registered_at'         => '登録日時',
                'paper'                 => '紙面スラッグ',
                'paper_label'           => '紙面名',
                'email'                 => 'メールアドレス',
                'nickname'              => 'ニックネーム',
                'gender'                => '性別',
                'prefecture'            => '都道府県',
                'city'                  => '市町村',
                'occupation'            => '職業',
                'ja_group_name'           => 'JA部会名',
                'farm_scale'            => '営農規模',
                'crop_1'                => '栽培品目（1品目目）',
                'crop_2'                => '栽培品目（2品目目）',
                'future_crop'           => '今後栽培したい品目',
                'interests'             => '興味・関心',
                'newsletter_preference' => '情報配信の希望',
            );
        }
        public function handle_register(WP_REST_Request $request) {
            $this->maybe_setup_members_storage();

            $params = $request->get_json_params();
            if (!is_array($params)) {
                $params = $request->get_params();
            }

            $email            = sanitize_email(isset($params['email']) ? $params['email'] : '');
            $password         = isset($params['password']) ? (string) $params['password'] : '';
            $password_confirm = isset($params['password_confirm']) ? (string) $params['password_confirm'] : '';
            $paper            = $this->session_paper_from_request($request) ?: $this->resolve_paper($params, $request);
            $nickname         = sanitize_text_field(isset($params['nickname']) ? $params['nickname'] : '');

            if (!$email) {
                return new WP_REST_Response(array('success' => false, 'message' => 'メールアドレスを入力してください。'), 400);
            }

            if (!$password) {
                return new WP_REST_Response(array('success' => false, 'message' => 'パスワードを入力してください。'), 400);
            }

            if ($password !== $password_confirm) {
                return new WP_REST_Response(array('success' => false, 'message' => 'パスワードが一致しません。'), 400);
            }

            if (!$this->password_pattern_ok($password)) {
                return new WP_REST_Response(array('success' => false, 'message' => 'パスワードはアルファベット大文字・小文字、数字を含む8文字以上20字以内で入力してください。'), 400);
            }

            if ($this->member_email_exists($email, $paper)) {
                return new WP_REST_Response(array('success' => false, 'message' => 'このメールアドレスは既に登録されています。'), 409);
            }

            $profile = $this->extract_profile_fields($params);
            $member_id = $this->insert_member(array(
                'email'                 => $email,
                'password_hash'         => wp_hash_password($password),
                'nickname'              => $nickname ? $nickname : $email,
                'gender'                => isset($profile[self::META_PREFIX . 'gender']) ? $profile[self::META_PREFIX . 'gender'] : '',
                'prefecture'            => isset($profile[self::META_PREFIX . 'prefecture']) ? $profile[self::META_PREFIX . 'prefecture'] : '',
                'city'                  => isset($profile[self::META_PREFIX . 'city']) ? $profile[self::META_PREFIX . 'city'] : '',
                'occupation'            => isset($profile[self::META_PREFIX . 'occupation']) ? $profile[self::META_PREFIX . 'occupation'] : '',
                'ja_group_name'           => isset($profile[self::META_PREFIX . 'ja_group_name']) ? $profile[self::META_PREFIX . 'ja_group_name'] : '',
                'farm_scale'            => isset($profile[self::META_PREFIX . 'farm_scale']) ? $profile[self::META_PREFIX . 'farm_scale'] : '',
                'crop_1'                => isset($profile[self::META_PREFIX . 'crop_1']) ? $profile[self::META_PREFIX . 'crop_1'] : '',
                'crop_2'                => isset($profile[self::META_PREFIX . 'crop_2']) ? $profile[self::META_PREFIX . 'crop_2'] : '',
                'future_crop'           => isset($profile[self::META_PREFIX . 'future_crop']) ? $profile[self::META_PREFIX . 'future_crop'] : '',
                'interests'             => isset($profile[self::META_PREFIX . 'interests']) ? $profile[self::META_PREFIX . 'interests'] : array(),
                'newsletter_preference' => isset($profile[self::META_PREFIX . 'newsletter_preference']) ? $profile[self::META_PREFIX . 'newsletter_preference'] : '',
                'paper'                 => $paper,
            ));

            if (!$member_id) {
                if ($this->member_email_exists($email, $paper)) {
                    return new WP_REST_Response(array('success' => false, 'message' => 'このメールアドレスは既に登録されています。'), 409);
                }
                $message = '会員情報の保存に失敗しました。';
                $this->add_log(array(
                    'type'    => 'register',
                    'paper'   => $paper,
                    'to'      => $email,
                    'success' => false,
                    'message' => $message,
                ));
                return new WP_REST_Response(array('success' => false, 'message' => $message), 500);
            }

            $member = $this->get_member_by_id($member_id);
            $email_result = $this->send_registration_email($member, $paper, 'register');
            $token_bundle = $this->issue_auth_token($member_id);
            $user_payload = $this->build_member_user_payload($this->get_member_by_id($member_id), $paper);

            return new WP_REST_Response(array(
                'success'       => true,
                'message'       => '会員登録が完了しました。',
                'email_sent'    => !empty($email_result['success']),
                'email_message' => isset($email_result['message']) ? $email_result['message'] : '',
                'token'         => $token_bundle['token'],
                'token_expires' => $token_bundle['expires'],
                'user'          => $user_payload,
            ), 200);
        }
        public function handle_password_reset_request(WP_REST_Request $request) {
            $this->maybe_setup_members_storage();

            $params = $request->get_json_params();
            if (!is_array($params)) {
                $params = $request->get_params();
            }

            $email = sanitize_email(isset($params['email']) ? $params['email'] : '');
            $paper = $this->session_paper_from_request($request) ?: $this->resolve_paper($params, $request);
            $generic_message = '入力されたメールアドレス宛に、パスワード再設定用のURLを送信しました。';

            if (!$email) {
                return new WP_REST_Response(array('success' => false, 'message' => 'メールアドレスを入力してください。'), 400);
            }

            $member = $this->get_member_by_email($email, $paper);
            if (!$member) {
                $this->add_log(array(
                    'type'    => 'password_reset_request',
                    'paper'   => $paper,
                    'to'      => $email,
                    'success' => true,
                    'message' => '未登録メールアドレスのためメール送信は行いませんでした。',
                ));
                return new WP_REST_Response(array(
                    'success'    => true,
                    'message'    => $generic_message,
                    'email'      => $email,
                    'email_sent' => false,
                ), 200);
            }

            $result = $this->send_password_reset_email($member, $paper);

            return new WP_REST_Response(array(
                'success'    => true,
                'message'    => $generic_message,
                'email'      => $email,
                'email_sent' => !empty($result['success']),
            ), 200);
        }
        public function handle_password_reset_confirm(WP_REST_Request $request) {
            $this->maybe_setup_members_storage();

            $params = $request->get_json_params();
            if (!is_array($params)) {
                $params = $request->get_params();
            }

            $login            = isset($params['login']) ? wp_unslash($params['login']) : '';
            $key              = isset($params['key']) ? wp_unslash($params['key']) : '';
            $password         = isset($params['password']) ? (string) $params['password'] : '';
            $password_confirm = isset($params['password_confirm']) ? (string) $params['password_confirm'] : '';
            $paper            = $this->session_paper_from_request($request) ?: $this->resolve_paper($params, $request);

            if ($login === '' || $key === '') {
                return new WP_REST_Response(array('success' => false, 'message' => 'パスワード再設定URLが不正です。'), 400);
            }

            if (!$password) {
                return new WP_REST_Response(array('success' => false, 'message' => '新しいパスワードを入力してください。'), 400);
            }

            if ($password !== $password_confirm) {
                return new WP_REST_Response(array('success' => false, 'message' => 'パスワードが一致しません。'), 400);
            }

            if (!$this->password_pattern_ok($password)) {
                return new WP_REST_Response(array('success' => false, 'message' => 'パスワードはアルファベット大文字・小文字、数字を含む8文字以上20字以内で入力してください。'), 400);
            }

            $member = $this->get_member_by_login_identifier($login, $paper);
            if (!$member || empty($member['reset_token_hash']) || !wp_check_password($key, $member['reset_token_hash'])) {
                return new WP_REST_Response(array('success' => false, 'message' => 'パスワード再設定URLが無効です。'), 400);
            }

            if ((int) $member['reset_token_expires'] <= 0 || (int) $member['reset_token_expires'] < time()) {
                return new WP_REST_Response(array('success' => false, 'message' => 'パスワード再設定URLの有効期限が切れています。'), 400);
            }

            global $wpdb;
            $updated = $wpdb->update($this->get_members_table_name(), array(
                'password_hash'       => wp_hash_password($password),
                'reset_token_hash'    => '',
                'reset_token_expires' => 0,
                'updated_at'          => current_time('mysql'),
            ), array(
                'id'               => (int) $member['id'],
                'paper'            => $paper,
                'email'            => $member['email'],
                'reset_token_hash' => $member['reset_token_hash'],
            ), array('%s', '%s', '%d', '%s'), array('%d', '%s', '%s', '%s'));
            if (0 === $updated) {
                return new WP_REST_Response(array('success' => false, 'message' => 'パスワード再設定URLが無効です。'), 400);
            }
            if (false === $updated) {
                return new WP_REST_Response(array('success' => false, 'message' => 'パスワード再設定に失敗しました。'), 500);
            }

            $this->add_log(array(
                'type'    => 'password_reset_confirm',
                'paper'   => $paper,
                'to'      => $member['email'],
                'success' => true,
                'message' => 'パスワード再設定に成功しました。',
            ));

            $token_bundle = $this->issue_auth_token((int) $member['id']);

            return new WP_REST_Response(array(
                'success'       => true,
                'message'       => 'パスワードを再設定しました。',
                'token'         => $token_bundle['token'],
                'token_expires' => $token_bundle['expires'],
                'user'          => $this->build_member_user_payload($this->get_member_by_id((int) $member['id']), $paper),
            ), 200);
        }
        public function handle_login(WP_REST_Request $request) {
            $this->maybe_setup_members_storage();

            $params = $request->get_json_params();
            if (!is_array($params)) {
                $params = $request->get_params();
            }

            $email = sanitize_email(isset($params['email']) ? $params['email'] : '');
            $password = isset($params['password']) ? (string) $params['password'] : '';
            $paper = $this->session_paper_from_request($request) ?: $this->resolve_paper($params, $request);

            if (!$email || !$password) {
                return new WP_REST_Response(array('success' => false, 'message' => 'メールアドレスとパスワードを入力してください。'), 400);
            }

            $member = $this->get_member_by_email($email, $paper);
            if (!$member || !wp_check_password($password, (string) $member['password_hash'])) {
                return new WP_REST_Response(array('success' => false, 'message' => 'メールアドレスまたはパスワードが違います。'), 401);
            }

            $token_bundle = $this->issue_auth_token((int) $member['id']);

            return new WP_REST_Response(array(
                'success'       => true,
                'message'       => 'ログインしました。',
                'token'         => $token_bundle['token'],
                'token_expires' => $token_bundle['expires'],
                'user'          => $this->build_member_user_payload($this->get_member_by_id((int) $member['id']), $paper),
            ), 200);
        }
        public function handle_me(WP_REST_Request $request) {
            $member = $this->authenticate_member_from_request($request);
            if (is_wp_error($member)) {
                return new WP_REST_Response(array('success' => false, 'message' => $member->get_error_message()), 401);
            }

            $paper = !empty($member['paper']) ? $member['paper'] : $this->resolve_paper($request->get_params(), $request);

            return new WP_REST_Response(array(
                'success' => true,
                'user'    => $this->build_member_user_payload($member, $paper),
            ), 200);
        }
        public function handle_logout(WP_REST_Request $request) {
            if ($this->session_paper_from_request($request) === '') {
                return new WP_REST_Response(array('success' => false), 404);
            }

            global $wpdb;
            $member = $this->authenticate_member_from_request($request);
            if (is_wp_error($member)) {
                if (!empty($wpdb->last_error)) {
                    return new WP_REST_Response(array('success' => false), 503);
                }
                if ($member->get_error_code() === 'member_paper_mismatch') {
                    return new WP_REST_Response(array('success' => false), 401);
                }
                return new WP_REST_Response(array('success' => true), 200);
            }

            // Only revoke the token validated for this request.
            $result = $wpdb->update(
                $this->get_members_table_name(),
                array('auth_token_hash' => '', 'auth_token_expires' => 0),
                array('id' => (int) $member['id'], 'auth_token_hash' => (string) $member['auth_token_hash']),
                array('%s', '%d'),
                array('%d', '%s')
            );

            if ($result === false) {
                return new WP_REST_Response(array('success' => false), 500);
            }
            return new WP_REST_Response(array('success' => true), 200);
        }

        public function handle_profile(WP_REST_Request $request) {
            $member = $this->authenticate_member_from_request($request);
            if (is_wp_error($member)) {
                return new WP_REST_Response(array('success' => false, 'message' => $member->get_error_message()), 401);
            }

            $params = $request->get_json_params();
            if (!is_array($params)) {
                $params = $request->get_params();
            }

            $member_id = (int) $member['id'];
            $paper = (string) $member['paper'];
            $email = sanitize_email(isset($params['email']) ? $params['email'] : $member['email']);
            if (!$email) {
                return new WP_REST_Response(array('success' => false, 'message' => 'メールアドレスを入力してください。'), 400);
            }

            if ($this->member_email_exists($email, $paper, $member_id)) {
                return new WP_REST_Response(array('success' => false, 'message' => 'このメールアドレスは既に使用されています。'), 409);
            }

            $nickname = sanitize_text_field(isset($params['nickname']) ? $params['nickname'] : $member['nickname']);
            $password = isset($params['password']) ? (string) $params['password'] : '';
            $password_confirm = isset($params['password_confirm']) ? (string) $params['password_confirm'] : '';

            if ($password !== '' || $password_confirm !== '') {
                if ($password !== $password_confirm) {
                    return new WP_REST_Response(array('success' => false, 'message' => 'パスワードが一致しません。'), 400);
                }
                if (!$this->password_pattern_ok($password)) {
                    return new WP_REST_Response(array('success' => false, 'message' => 'パスワードはアルファベット大文字・小文字、数字を含む8文字以上20字以内で入力してください。'), 400);
                }
            }

            $profile = $this->extract_profile_fields($params);
            $email_changed = $email !== $member['email'];

            $update_data = array(
                'email'                 => $email,
                'nickname'              => $nickname ? $nickname : $email,
                'gender'                => isset($profile[self::META_PREFIX . 'gender']) ? $profile[self::META_PREFIX . 'gender'] : '',
                'prefecture'            => isset($profile[self::META_PREFIX . 'prefecture']) ? $profile[self::META_PREFIX . 'prefecture'] : '',
                'city'                  => isset($profile[self::META_PREFIX . 'city']) ? $profile[self::META_PREFIX . 'city'] : '',
                'occupation'            => isset($profile[self::META_PREFIX . 'occupation']) ? $profile[self::META_PREFIX . 'occupation'] : '',
                'farm_scale'            => isset($profile[self::META_PREFIX . 'farm_scale']) ? $profile[self::META_PREFIX . 'farm_scale'] : '',
                'crop_1'                => isset($profile[self::META_PREFIX . 'crop_1']) ? $profile[self::META_PREFIX . 'crop_1'] : '',
                'crop_2'                => isset($profile[self::META_PREFIX . 'crop_2']) ? $profile[self::META_PREFIX . 'crop_2'] : '',
                'future_crop'           => isset($profile[self::META_PREFIX . 'future_crop']) ? $profile[self::META_PREFIX . 'future_crop'] : '',
                'interests'             => isset($profile[self::META_PREFIX . 'interests']) ? $profile[self::META_PREFIX . 'interests'] : array(),
                'newsletter_preference' => isset($profile[self::META_PREFIX . 'newsletter_preference']) ? $profile[self::META_PREFIX . 'newsletter_preference'] : '',
            );
            if ($email_changed) {
                $update_data['reset_token_hash'] = '';
                $update_data['reset_token_expires'] = 0;
            }
            $member_paper = strtolower(trim((string) ($member['paper'] ?? '')));
            if (in_array($member_paper, array('tomato', 'ichigo'), true)
                && ($params['update_ja_group_name'] ?? false) === true
                && isset($params['ja_group_name'])
                && is_string($params['ja_group_name'])) {
                $update_data['ja_group_name'] = sanitize_text_field($params['ja_group_name']);
            }

            // Ichigo My Page does not expose these existing profile fields.
            if ($member_paper === 'ichigo') {
                foreach (array('gender', 'city', 'crop_2', 'future_crop') as $hidden_field) {
                    unset($update_data[$hidden_field]);
                }
            }

            if ($password !== '') {
                $update_data['password_hash'] = wp_hash_password($password);
            }

            if (!$this->update_member($member_id, $update_data)) {
                if ($this->member_email_exists($email, $paper, $member_id)) {
                    return new WP_REST_Response(array('success' => false, 'message' => 'このメールアドレスは既に使用されています。'), 409);
                }
                return new WP_REST_Response(array('success' => false, 'message' => '会員情報の更新に失敗しました。'), 500);
            }

            $updated_member = $this->get_member_by_id($member_id);
            $message = '会員情報を更新しました。';
            $email_sent = null;
            if ($email_changed && $updated_member && $updated_member['email'] === $email) {
                $label = $this->get_paper_label($paper);
                $email_sent = $this->send_email_changed_notice($updated_member, $paper);
                $message = $label . 'のメールアドレスを変更しました。';
                if (!$email_sent) {
                    $message .= '変更のお知らせメールは送信できませんでした。';
                }
            }
            return new WP_REST_Response(array(
                'success' => true,
                'message' => $message,
                'email_changed' => $email_changed,
                'email_notice_sent' => $email_sent,
                'user'    => $this->build_member_user_payload($updated_member, $paper),
            ), 200);
        }


        private function extract_bearer_token(WP_REST_Request $request) {
            $header = '';
            if (method_exists($request, 'get_header')) {
                $header = (string) $request->get_header('authorization');
                if ($header === '') {
                    $header = (string) $request->get_header('Authorization');
                }
            }
            if ($header === '' && isset($_SERVER['HTTP_AUTHORIZATION'])) {
                $header = (string) $_SERVER['HTTP_AUTHORIZATION'];
            }
            if ($header === '' && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
                $header = (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
            }

            if ($header && preg_match('/Bearer\s+(.+)/i', $header, $matches)) {
                return trim($matches[1]);
            }

            return '';
        }
        private function authenticate_member_from_request(WP_REST_Request $request) {
            $token = $this->extract_bearer_token($request);
            if ($token === '') {
                return new WP_Error('member_auth_required', 'ログインが必要です。');
            }

            $member = $this->find_member_by_auth_token($token, $request->get_param('member_id'));
            if (!$member) {
                return new WP_Error('member_auth_invalid', 'ログイン状態を確認できませんでした。');
            }

            $site_paper = $this->session_paper_from_request($request);
            if (!$this->member_matches_session_paper($member, $site_paper)) {
                return new WP_Error('member_paper_mismatch', 'ログイン状態を確認できませんでした。');
            }

            if ((int) $member['auth_token_expires'] <= 0 || (int) $member['auth_token_expires'] < time()) {
                return new WP_Error('member_auth_expired', 'ログインの有効期限が切れています。もう一度ログインしてください。');
            }

            return $member;
        }
        private function issue_auth_token($member_id) {
            $token = sprintf('m1.%d.%s', $member_id, bin2hex(random_bytes(24)));
            $expires = time() + self::AUTH_TOKEN_TTL;
            $this->update_member((int) $member_id, array(
                'auth_token_hash'    => self::AUTH_TOKEN_HASH_PREFIX . wp_hash_password($token),
                'auth_token_expires' => $expires,
            ));

            return array(
                'token'   => $token,
                'expires' => gmdate('c', $expires),
            );
        }
        private function is_member_user($user) {
            return false;
        }
        private function build_member_user_payload($user, $paper = '') {
            if (!is_array($user) || empty($user['id'])) {
                return array();
            }

            $row = $this->build_member_row_from_member($user);
            $resolved_paper = $paper ? $this->sanitize_paper_slug($paper) : $row['paper'];
            if ($resolved_paper === '') {
                $resolved_paper = 'tomato';
            }

            return array(
                'id'                    => (int) $user['id'],
                'email'                 => (string) $user['email'],
                'nickname'              => (string) $row['nickname'],
                'gender'                => (string) $row['gender'],
                'prefecture'            => (string) $row['prefecture'],
                'city'                  => (string) $row['city'],
                'occupation'            => (string) $row['occupation'],
                'ja_group_name'         => (string) ($row['ja_group_name'] ?? ''),
                'farm_scale'            => (string) $row['farm_scale'],
                'crop_1'                => (string) $row['crop_1'],
                'crop_2'                => (string) $row['crop_2'],
                'future_crop'           => (string) $row['future_crop'],
                'interests'             => $row['interests_array'],
                'newsletter_preference' => (string) $row['newsletter_preference'],
                'paper'                 => $resolved_paper,
                'created_at'            => get_date_from_gmt(isset($user['created_at']) ? $user['created_at'] : current_time('mysql'), 'c'),
                'updated_at'            => get_date_from_gmt(isset($user['updated_at']) ? $user['updated_at'] : current_time('mysql'), 'c'),
            );
        }


        private function send_test_email($paper, $to) {
            $paper = $this->sanitize_paper_slug($paper);
            $fake_user = (object) array(
                'ID'           => 0,
                'user_email'   => $to,
                'display_name' => 'テストユーザー',
            );

            return $this->deliver_email($paper, $to, $fake_user, array(
                '{{nickname}}'          => 'テストユーザー',
                '{{email}}'             => $to,
                '{{paper}}'             => $paper,
                '{{member_page_url}}'   => $this->build_member_page_url($paper),
                '{{registration_info}}' => "ニックネーム：テストユーザー\nメールアドレス：{$to}\n紙面：{$paper}",
                '{{site_name}}'         => wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES),
            ), 'test');
        }
        private function send_registration_email($member, $paper, $type) {
            if (!is_array($member) || empty($member['email'])) {
                return array('success' => false, 'message' => '会員情報の取得に失敗しました。');
            }

            $nickname = !empty($member['nickname']) ? $member['nickname'] : $member['email'];

            return $this->deliver_email($paper, $member['email'], (object) $member, array(
                '{{nickname}}'          => $nickname,
                '{{email}}'             => $member['email'],
                '{{paper}}'             => $paper,
                '{{member_page_url}}'   => $this->build_member_page_url($paper),
                '{{registration_info}}' => $this->build_registration_info($member),
                '{{site_name}}'         => wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES),
            ), $type);
        }


        private function deliver_email($paper, $to, $user, array $replacements, $type) {
            $settings = $this->get_settings();
            $paper = $this->sanitize_paper_slug($paper);
            $paper_settings = isset($settings[$paper]) && is_array($settings[$paper]) ? $settings[$paper] : $this->get_default_paper_settings($paper);

            if (empty($paper_settings['enabled'])) {
                $message = 'メール送信設定が無効です。';
                $this->add_log(array(
                    'type'    => $type,
                    'paper'   => $paper,
                    'to'      => $to,
                    'success' => false,
                    'message' => $message,
                ));
                return array('success' => false, 'message' => $message);
            }

            $subject = strtr((string) $paper_settings['subject'], $replacements);
            $body    = strtr((string) $paper_settings['body'], $replacements);
            $from_email = sanitize_email($paper_settings['from_email']);
            $from_name  = sanitize_text_field($paper_settings['from_name']);

            $headers = array('Content-Type: text/plain; charset=UTF-8');
            if ($from_email) {
                $formatted_from = $from_name ? sprintf('%s <%s>', $from_name, $from_email) : $from_email;
                $headers[] = 'From: ' . $formatted_from;
            }

            $this->reset_mail_diagnostics();
            $sent = wp_mail($to, $subject, $body, $this->with_paper_reply_to($headers, $paper));
            $message = $sent ? 'メール送信に成功しました。' : $this->build_mail_failure_message('wp_mail() が false を返しました。');

            $this->add_log(array(
                'type'    => $type,
                'paper'   => $paper,
                'to'      => $to,
                'success' => (bool) $sent,
                'message' => $message,
            ));

            return array('success' => (bool) $sent, 'message' => $message);
        }
        private function with_paper_reply_to(array $headers, $paper) {
            $reply_to = is_callable(array('Tomato_Contact_Inquiry_Manager', 'get_notification_recipient'))
                ? Tomato_Contact_Inquiry_Manager::get_notification_recipient($paper)
                : sanitize_email((string) get_option('admin_email'));

            if (is_email($reply_to)) {
                $headers[] = 'Reply-To: ' . $reply_to;
            }

            return $headers;
        }

        private function paper_mail_from($paper) {
            $saved = get_option(self::OPTION_KEY, array());
            $address = sanitize_email($saved[$paper]['from_email'] ?? '');
            // Older settings may contain the Tomato default for every paper.
            if ($paper !== 'tomato' && strcasecmp($address, 'noreply@tomato.agrinews.jp') === 0) {
                $address = '';
            }
            return sprintf('%s <%s>', $this->get_paper_label($paper), $address ?: 'noreply@agrinews.jp');
        }

        private function send_email_changed_notice(array $member, $paper) {
            $label = $this->get_paper_label($paper);
            $body = implode("\n", array(
                $label . 'の会員アカウントのメールアドレスを変更しました。',
                '',
                '次回から変更後のメールアドレスでログインしてください。',
                $this->build_account_login_url($paper) . '?paper=' . rawurlencode($paper),
                '',
                $label . '運営事務局',
            ));
            $this->reset_mail_diagnostics();
            $headers = $this->with_paper_reply_to(array(
                'Content-Type: text/plain; charset=UTF-8',
                'From: ' . $this->paper_mail_from($paper),
            ), $paper);
            $sent = wp_mail($member['email'], $label . '：メールアドレス変更のお知らせ', $body, $headers);
            $this->add_log(array(
                'type'    => 'email_changed',
                'paper'   => $paper,
                'to'      => $member['email'],
                'success' => (bool) $sent,
                'message' => $sent ? 'メールアドレス変更のお知らせを送信しました。' : $this->build_mail_failure_message(),
            ));
            return (bool) $sent;
        }

        private function send_password_reset_email($member, $paper) {
            if (!is_array($member) || empty($member['email'])) {
                return array('success' => false, 'message' => '会員情報の取得に失敗しました。');
            }

            $paper = !empty($member['paper']) ? $this->sanitize_paper_slug($member['paper']) : $this->sanitize_paper_slug($paper);
            $nickname = !empty($member['nickname']) ? $member['nickname'] : $member['email'];

            $reset_key = wp_generate_password(48, false, false);
            $reset_expires = time() + HOUR_IN_SECONDS * 24;
            global $wpdb;
            $updated = $wpdb->update($this->get_members_table_name(), array(
                'reset_token_hash'    => wp_hash_password($reset_key),
                'reset_token_expires' => $reset_expires,
                'updated_at'          => current_time('mysql'),
            ), array(
                'id'    => (int) $member['id'],
                'paper' => $paper,
                'email' => $member['email'],
            ), array('%s', '%d', '%s'), array('%d', '%s', '%s'));
            if (!$updated) {
                $message = 'パスワード再設定情報の保存に失敗しました。';
                $this->add_log(array(
                    'type'    => 'password_reset_request',
                    'paper'   => $paper,
                    'to'      => $member['email'],
                    'success' => false,
                    'message' => $message,
                ));
                return array('success' => false, 'message' => $message);
            }

            $reset_url = $this->build_password_reset_url($paper, $member, $reset_key);
            $paper_label = $this->get_paper_label($paper);
            $subject = $paper_label . ': パスワード再設定';
            $body = $this->build_password_reset_email_html($paper_label, $nickname, $reset_url);

            $headers = array('Content-Type: text/html; charset=UTF-8');
            $headers[] = 'From: ' . sprintf('%s <%s>', $paper_label, 'noreply@agrinews.jp');

            $this->reset_mail_diagnostics();
            $sent = wp_mail($member['email'], $subject, $body, $headers);
            $message = $sent ? 'パスワード再設定メール送信に成功しました。' : $this->build_mail_failure_message('wp_mail() が false を返しました。');

            $this->add_log(array(
                'type'    => 'password_reset_request',
                'paper'   => $paper,
                'to'      => $member['email'],
                'success' => (bool) $sent,
                'message' => $message,
            ));

            return array('success' => (bool) $sent, 'message' => $message, 'reset_url' => $reset_url);
        }


        private function build_password_reset_email_html($paper_label, $nickname, $reset_url) {
            $safe_paper_label = esc_html($paper_label);
            $safe_nickname = esc_html($nickname);
            $safe_reset_url = esc_url($reset_url);

            return <<<HTML
<!doctype html>
<html lang="ja">
<head>
<meta charset="UTF-8">
</head>
<body style="margin:0;padding:0;background:#f5f5f5;color:#555;font-family:-apple-system,BlinkMacSystemFont,'Hiragino Kaku Gothic ProN','Hiragino Sans','Yu Gothic',Meiryo,sans-serif;">
  <div style="max-width:860px;margin:0 auto;padding:56px 32px;background:#f5f5f5;">
    <p style="margin:0 0 44px;font-size:24px;line-height:1.7;font-weight:700;">{$safe_nickname} さん</p>
    <p style="margin:0 0 28px;font-size:22px;line-height:1.8;">{$safe_paper_label}をご利用いただきありがとうございます。</p>
    <p style="margin:0 0 42px;font-size:22px;line-height:1.8;">以下のリンクからパスワードを再設定してください。</p>
    <div style="text-align:center;margin:0 0 42px;">
      <a href="{$safe_reset_url}" style="display:inline-block;min-width:280px;padding:28px 52px;background:#c9654b;color:#ffffff;text-decoration:none;font-size:26px;font-weight:700;border-radius:4px;">再設定する</a>
    </div>
    <p style="margin:0 0 8px;font-size:18px;line-height:1.8;">※ボタンが動作しない場合は、以下のURLからアクセスしてください。</p>
    <p style="margin:0 0 48px;font-size:18px;line-height:1.8;word-break:break-all;"><a href="{$safe_reset_url}">{$safe_reset_url}</a></p>
    <hr style="border:none;border-top:1px solid #d9dce4;margin:0 0 48px;">
    <p style="margin:0 0 12px;font-size:18px;line-height:1.8;">※このメールは送信専用のメールアドレスからお送りしています。<br>ご返信いただいても回答はできませんので、あらかじめご了承ください。</p>
    <p style="margin:0;font-size:18px;line-height:1.8;">※このメールに心当たりがない場合、どなたかが誤って入力したものと思われます。お手数ですが、メールを破棄してください。</p>
  </div>
</body>
</html>
HTML;
        }
        private function build_password_reset_url($paper, $member, $reset_key) {
            $paper = $this->sanitize_paper_slug($paper);
            $base_url = $this->build_account_login_url($paper);
            $query = array(
                'paper'     => $paper,
                'mode'      => 'reset',
                'login'     => is_array($member) ? $member['email'] : '',
                'key'       => $reset_key,
                'cms_hint'  => $this->encode_frontend_cms_hint(home_url()),
            );

            $separator = strpos($base_url, '?') === false ? '?' : '&';
            return $base_url . $separator . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }


        private function encode_frontend_cms_hint($url) {
            $normalized = untrailingslashit((string) $url);
            if ($normalized === '') {
                return '';
            }

            return rtrim(strtr(base64_encode($normalized), '+/', '-_'), '=');
        }

        private function build_account_login_url($paper) {
            $paper = $this->sanitize_paper_slug($paper);
            $host = wp_parse_url(home_url(), PHP_URL_HOST);
            $home = trailingslashit(home_url('/'));
            // Only use the incoming public host to determine the environment, never the target paper.
            $request_host = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? '')));
            if (preg_match('/^(stg-)?(tomato|ichigo|negi)\.agrinews\.jp(?::[0-9]+)?$/D', $request_host, $matches)) {
                return 'https://' . ($matches[1] ?? '') . $paper . '.agrinews.jp/static/account/login.html';
            }
            if (!$host) {
                return $home . 'static/account/login.html';
            }

            if (preg_match('/(^|\.)localhost$/i', $host) || preg_match('/^127\.0\.0\.1$/', $host)) {
                return $home . 'static/account/login.html';
            }

            if (stripos($host, 'stg-') === 0 || stripos($host, '.stg.') !== false || preg_match('/(^|\.)stg[-.]/i', $host)) {
                return 'https://stg-' . $paper . '.agrinews.jp/static/account/login.html';
            }

            return 'https://' . $paper . '.agrinews.jp/static/account/login.html';
        }

        private function render_template_for_preview(array $paper_settings, $paper) {
            $replacements = array(
                '{{nickname}}'          => '山田太郎',
                '{{email}}'             => 'sample@example.com',
                '{{paper}}'             => $paper,
                '{{member_page_url}}'   => $this->build_member_page_url($paper),
                '{{registration_info}}' => "ニックネーム：山田太郎\nメールアドレス：sample@example.com\n都道府県：大阪府\n職業：生産者",
                '{{site_name}}'         => wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES),
            );

            $subject = strtr((string) $paper_settings['subject'], $replacements);
            $body = strtr((string) $paper_settings['body'], $replacements);
            return "件名：{$subject}\n\n{$body}";
        }

        private function extract_profile_fields(array $params) {
            $interests = array();
            if (isset($params['interests']) && is_array($params['interests'])) {
                $interests = array_values(array_filter(array_map('sanitize_text_field', $params['interests'])));
            }

            return array(
                self::META_PREFIX . 'nickname'              => sanitize_text_field(isset($params['nickname']) ? $params['nickname'] : ''),
                self::META_PREFIX . 'gender'                => sanitize_text_field(isset($params['gender']) ? $params['gender'] : ''),
                self::META_PREFIX . 'prefecture'            => sanitize_text_field(isset($params['prefecture']) ? $params['prefecture'] : ''),
                self::META_PREFIX . 'city'                  => sanitize_text_field(isset($params['city']) ? $params['city'] : ''),
                self::META_PREFIX . 'occupation'            => sanitize_text_field(isset($params['occupation']) ? $params['occupation'] : ''),
                self::META_PREFIX . 'ja_group_name'           => sanitize_text_field(isset($params['ja_group_name']) ? $params['ja_group_name'] : ''),
                self::META_PREFIX . 'farm_scale'            => sanitize_text_field(isset($params['farm_scale']) ? $params['farm_scale'] : ''),
                self::META_PREFIX . 'crop_1'                => sanitize_text_field(isset($params['crop_1']) ? $params['crop_1'] : ''),
                self::META_PREFIX . 'crop_2'                => sanitize_text_field(isset($params['crop_2']) ? $params['crop_2'] : ''),
                self::META_PREFIX . 'future_crop'           => sanitize_text_field(isset($params['future_crop']) ? $params['future_crop'] : ''),
                self::META_PREFIX . 'interests'             => $interests,
                self::META_PREFIX . 'newsletter_preference' => sanitize_text_field(isset($params['newsletter_preference']) ? $params['newsletter_preference'] : '希望する'),
            );
        }

        private function password_pattern_ok($password) {
            return (bool) preg_match('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)[a-zA-Z\d]{8,20}$/', (string) $password);
        }

        private function build_unique_username($email, $nickname) {
            $base_name = $nickname ? $nickname : strstr($email, '@', true);
            $base = sanitize_user((string) $base_name, true);
            if (!$base) {
                $base = 'member';
            }
            $candidate = $base;
            $suffix = 1;
            while (username_exists($candidate)) {
                $candidate = $base . $suffix;
                $suffix++;
            }
            return $candidate;
        }
        private function build_registration_info($member) {
            if (!is_array($member)) {
                return '';
            }

            $interests = $this->parse_member_interests(isset($member['interests']) ? $member['interests'] : array());
            $pairs = array(
                'ニックネーム'        => isset($member['nickname']) ? $member['nickname'] : '',
                'メールアドレス'      => isset($member['email']) ? $member['email'] : '',
                '性別'                => isset($member['gender']) ? $member['gender'] : '',
                '都道府県'            => isset($member['prefecture']) ? $member['prefecture'] : '',
                '市町村'              => isset($member['city']) ? $member['city'] : '',
                '職業'                => isset($member['occupation']) ? $member['occupation'] : '',
                'JA部会名'            => isset($member['ja_group_name']) ? $member['ja_group_name'] : '',
                '営農規模'            => isset($member['farm_scale']) ? $member['farm_scale'] : '',
                '栽培品目（1品目目）' => isset($member['crop_1']) ? $member['crop_1'] : '',
                '栽培品目（2品目目）' => isset($member['crop_2']) ? $member['crop_2'] : '',
                '今後栽培したい品目'  => isset($member['future_crop']) ? $member['future_crop'] : '',
            );

            if (!empty($interests)) {
                $pairs['興味・関心'] = implode('、', $interests);
            }

            if (!empty($member['newsletter_preference'])) {
                $pairs['情報配信の希望'] = $member['newsletter_preference'];
            }

            $lines = array();
            foreach ($pairs as $label => $value) {
                $value = is_array($value) ? implode('、', $value) : (string) $value;
                if ($value === '') {
                    continue;
                }
                $lines[] = sprintf('%s：%s', $label, $value);
            }

            return implode("
", $lines);
        }


        private function build_member_page_url($paper) {
            $paper = $this->sanitize_paper_slug($paper);
            $host = wp_parse_url(home_url(), PHP_URL_HOST);
            $home = home_url('/');
            $request_host = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? '')));
            if ($paper === 'negi'
                && preg_match('/^(stg-)?negi\.agrinews\.jp(?::[0-9]+)?$/D', $request_host, $matches)) {
                return 'https://' . ($matches[1] ?? '') . 'negi.agrinews.jp/';
            }
            if (!$host) {
                return trailingslashit($home) . 'static/' . rawurlencode($paper) . '/index.html';
            }

            if (preg_match('/(^|\.)localhost$/i', $host) || preg_match('/^127\.0\.0\.1$/', $host)) {
                return trailingslashit($home) . 'static/' . rawurlencode($paper) . '/index.html';
            }

            if (stripos($host, 'stg-') === 0 || stripos($host, '.stg.') !== false || preg_match('/(^|\.)stg[-.]/i', $host)) {
                return 'https://stg-' . $paper . '.agrinews.jp/';
            }

            return 'https://' . $paper . '.agrinews.jp/';
        }

        private function session_paper_from_request(WP_REST_Request $request) {
            $host = strtolower(trim((string) ($request->get_header('host') ?: ($_SERVER['HTTP_HOST'] ?? ''))));
            if (preg_match('/^(?:stg-)?(tomato|ichigo|negi)\.agrinews\.jp(?::[0-9]+)?$/D', $host, $matches)) {
                return $matches[1];
            }
            // Local previews share a host, so Negi requests include their paper explicitly.
            if (preg_match('/^(?:localhost|127\.0\.0\.1|\[::1\])(?::[0-9]+)?$/D', $host)
                && $request->get_param('paper') === 'negi') {
                return 'negi';
            }
            return '';
        }

        private function member_matches_session_paper(array $member, $paper) {
            $member_paper = strtolower(trim((string) ($member['paper'] ?? '')));
            return $paper === $member_paper || ($paper === '' && $member_paper !== 'negi');
        }

        private function resolve_paper(array $params, WP_REST_Request $request) {
            if (!empty($params['paper'])) {
                return $this->sanitize_paper_slug($params['paper']);
            }

            $host = '';
            if (method_exists($request, 'get_header')) {
                $host = (string) $request->get_header('host');
                if (!$host) {
                    $host = (string) $request->get_header('x-forwarded-host');
                }
            }
            if (!$host && !empty($_SERVER['HTTP_HOST'])) {
                $host = (string) $_SERVER['HTTP_HOST'];
            }
            $host = strtolower(trim($host));
            $host = preg_replace('/:\d+$/', '', $host);

            foreach ($this->get_papers() as $paper) {
                if ($host === $paper . '.agrinews.jp' || $host === 'stg-' . $paper . '.agrinews.jp') {
                    return $paper;
                }
                if (strpos($host, $paper . '.') === 0 || strpos($host, 'stg-' . $paper . '.') === 0) {
                    return $paper;
                }
            }

            return 'tomato';
        }

        private function get_settings() {
            $saved = get_option(self::OPTION_KEY, array());
            $settings = array();
            foreach ($this->get_papers() as $paper) {
                $defaults = $this->get_default_paper_settings($paper);
                $current  = isset($saved[$paper]) && is_array($saved[$paper]) ? $saved[$paper] : array();
                $settings[$paper] = wp_parse_args($current, $defaults);
            }
            return $settings;
        }

        private function sanitize_settings(array $raw) {
            $sanitized = array();
            foreach ($this->get_papers() as $paper) {
                $defaults = $this->get_default_paper_settings($paper);
                $row = isset($raw[$paper]) && is_array($raw[$paper]) ? $raw[$paper] : array();
                $sanitized[$paper] = array(
                    'enabled'    => empty($row['enabled']) ? 0 : 1,
                    'from_email' => !empty($row['from_email']) ? sanitize_email($row['from_email']) : $defaults['from_email'],
                    'from_name'  => !empty($row['from_name']) ? sanitize_text_field($row['from_name']) : $defaults['from_name'],
                    'subject'    => !empty($row['subject']) ? sanitize_text_field($row['subject']) : $defaults['subject'],
                    'body'       => isset($row['body']) ? trim((string) $row['body']) : $defaults['body'],
                );
            }
            return $sanitized;
        }

        private function get_papers() {
            $terms = get_terms(array(
                'taxonomy'   => 'category',
                'hide_empty' => false,
            ));

            $papers = array();
            if (!is_wp_error($terms)) {
                foreach ($terms as $term) {
                    if (empty($term->slug) || $term->slug === 'uncategorized') {
                        continue;
                    }
                    $papers[] = sanitize_key($term->slug);
                }
            }

            return array_values(array_unique(array_filter(array_merge(array('tomato', 'ichigo', 'negi'), $papers))));
        }

        private function sanitize_paper_slug($paper) {
            $paper = sanitize_key((string) $paper);
            if ($paper === 'leek') {
                return 'negi';
            }
            $papers = $this->get_papers();
            if (!$paper || !in_array($paper, $papers, true)) {
                return 'tomato';
            }
            return $paper;
        }

        private function get_default_paper_settings($paper) {
            $label = $this->get_paper_label($paper);
            return array(
                'enabled'    => 1,
                'from_email' => $paper === 'negi' ? 'noreply@agrinews.jp' : 'noreply@tomato.agrinews.jp',
                'from_name'  => $label,
                'subject'    => $label . '会員登録完了のお知らせ',
                'body'       => $this->get_default_body_template($paper),
            );
        }

        private function get_default_body_template($paper) {
            $label = $this->get_paper_label($paper);
            return implode("\n", array(
                '※このメールは自動返信メールです。',
                '',
                '{{nickname}} 様',
                '',
                $label . 'の会員登録が完了いたしました。',
                'ご登録ありがとうございます。',
                '',
                '■登録情報',
                '{{registration_info}}',
                '',
                '■会員ページのURL',
                '{{member_page_url}}',
                '',
                '※会員情報の変更は、会員ページよりお手続きください。',
                '',
                'それでは今後ともよろしくお願い申し上げます。',
                '',
                '━━━━━━━━━━━━━━━━━━━━━━━━',
                $label . '運営事務局',
                ...($paper === 'negi' ? array() : array('Email：info@tomato.agrinews.jp')),
                '━━━━━━━━━━━━━━━━━━━━━━━━',
            ));
        }

        private function get_paper_label($paper) {
            $map = array(
                'tomato'     => 'トマト新聞',
                'negi'       => 'ネギ新聞',
                'ichigo' => 'イチゴ新聞',
            );
            if (isset($map[$paper])) {
                return $map[$paper];
            }
            return ucfirst($paper);
        }

        private function get_logs() {
            $logs = get_option(self::LOG_OPTION_KEY, array());
            return is_array($logs) ? $logs : array();
        }

        private function add_log(array $log) {
            $logs = $this->get_logs();
            array_unshift($logs, array(
                'created_at' => current_time('Y-m-d H:i:s'),
                'type'       => isset($log['type']) ? sanitize_text_field($log['type']) : '',
                'paper'      => isset($log['paper']) ? sanitize_text_field($log['paper']) : '',
                'to'         => isset($log['to']) ? sanitize_email($log['to']) : '',
                'success'    => !empty($log['success']) ? 1 : 0,
                'message'    => isset($log['message']) ? sanitize_textarea_field($log['message']) : '',
            ));
            if (count($logs) > self::LOG_LIMIT) {
                $logs = array_slice($logs, 0, self::LOG_LIMIT);
            }
            update_option(self::LOG_OPTION_KEY, $logs, false);
        }
    }

    new Member_Registration_Manager();
}
