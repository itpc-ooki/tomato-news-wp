<?php
/**
 * Plugin Name: Tomato summer-autumn variety points migration
 * Description: Updates only approved Tomato summer-autumn editorial content.
 */

if (!defined('WP_CLI') || !WP_CLI) {
    return;
}

WP_CLI::add_command(
    'tomato migrate-summer-variety-points',
    static function ($args, $assoc_args): void {

        $option = 'tomato_variety_points_settings';
        $paper = 'tomato';
        $season = 'summer-autumn';

        $replacement = [
            '_expert_intro' => [
                'text' => '本年も高温の日が多く、昨年、一昨年と比べるとやや落ち着いたものの、平年と比べるとかなり暑い日が続いた。加えて本年は、地域によっては、多雨・寡日照の日が続き、トマトに限らず、全体的に農作物の栽培には厳しい状況が続いた。',
            ],

            1 => [
                'title' => '高温下の着果・肥大性を重視',
                'text' => <<<'POINT'
このような状況下でのトマト品種選びでは、様々なことを考慮する必要があるが、まずは着果性、果実肥大性に着目したい。一般的に高温下では、花粉稔性が低下し十分に着果しないことや、着果した果実でも、成熟が速くなり、十分に果実肥大せずに着色する果実が多くなる危険性がある。このような状態が懸念されるが、我が国で近年開発されたトマト品種には、高温下での着果性、果実肥大性に優れた品種が多いので、その点を考慮して品種を選びたい。
POINT,
            ],

            2 => [
                'title' => '単為結果性品種も選択肢に',
                'text' => <<<'POINT'
また、高温下での着果性の低下が懸念されているが、そのような時に頼もしいのは、受粉しなくても果実を形成する単為結果性を有する品種である。大玉トマトではいくつかの単為結果性を有する品種が開発されていたが、ミニトマトでも単為結果性を有する品種が開発されている。高温下での着果に不安のある地域では、単為結果性品種を試してみてはどうだろうか。
POINT,
            ],

            3 => [
                'title' => '耐裂果性と硬玉に注目',
                'text' => <<<'POINT'
一方、高温条件下では、急激に果実肥大が進むことにより、裂果が多発しやすくなる。高温時の耐裂果性については品種間差異が大きいので、裂果の多発が懸念される地域では、裂果に強いとされる品種を選択するようにしたい。また、裂果は果実の輸送時にも発生しやすいため、注意が必要だ。このような状況で効果を発揮するのが硬玉と呼ばれる果実が硬い特性である。近年、耐裂果性と硬玉を併せ持つ品種も増えており、品種選びの重要なポイントとなるであろう。
POINT,
            ],

            4 => [
                'title' => '黄変果の少ない品種、穂木・台木の抵抗性を確認',
                'text' => <<<'POINT'
高温時には果実肩部の緑色部が完熟しても赤くならずに黄緑色が残る果実が多くなる。このような果実を黄変果と呼ぶことが多いが、黄変果は外観がやや劣るだけでなく、黄緑色に残った部分の食味が劣るなど、果実品質の低下を招いている。最近では、このような黄変果が生じにくく、高温時でも果実全体が赤く色づく品種が開発されている。高温時に黄変果が発生しやすい産地では、黄変果の少ない品種がおすすめである。

また、夏秋トマト栽培では、これまでも述べているが、病害抵抗性についても着目したい。特に穂木用品種では、黄化葉巻病、葉かび病抵抗性の有無、台木用品種では青枯病、褐色根腐病抵抗性の強度が重要になる。栽培地域、栽培方法などによって適する品種が異なる場合があるので、それぞれの地域で検討された栽培結果や本紙の情報を参考に、最適な品種を選定したい。
POINT,
            ],
        ];

        $before = get_option($option, null);

        if (!is_array($before) ||
            !isset($before[$paper][$season]) ||
            !is_array($before[$paper][$season])) {

            WP_CLI::error(
                'Existing Tomato summer-autumn settings not found or invalid.'
            );
        }

        $fingerprint = hash('sha256', serialize($before));
        $after = $before;
        $changed = 0;

        WP_CLI::log('Paper: tomato');
        WP_CLI::log('SEASON: summer-autumn (夏秋)');
        WP_CLI::log('Original SHA256: ' . $fingerprint);

        foreach ($replacement as $key => $fields) {

            if (array_key_exists(
                $key,
                $after[$paper][$season]
            ) && !is_array($after[$paper][$season][$key])) {
                WP_CLI::error(
                    'Unexpected content structure: ' . $key
                );
            }

            foreach ($fields as $field => $value) {

                $old = $before[$paper][$season][$key][$field] ?? null;

                if ($old !== $value) {
                    $changed++;
                    WP_CLI::log("UPDATE: $key / $field");
                }

                $after[$paper][$season][$key][$field] = $value;
            }
        }

        $protected = static function (array $settings)
            use ($paper, $season, $replacement): array {

            foreach ($replacement as $key => $fields) {

                foreach ($fields as $field => $value) {
                    unset(
                        $settings[$paper][$season][$key][$field]
                    );
                }

                if (isset($settings[$paper][$season][$key]) &&
                    $settings[$paper][$season][$key] === []) {
                    unset($settings[$paper][$season][$key]);
                }
            }

            return $settings;
        };

        if ($protected($before) !== $protected($after)) {
            WP_CLI::error('Unrelated settings would change.');
        }

        WP_CLI::log('Changed fields: ' . $changed);
        WP_CLI::log('OK: All unrelated settings preserved.');

        if ($before === $after) {
            WP_CLI::success('Already updated. No changes needed.');
            return;
        }

        if (!isset($assoc_args['apply'])) {
            WP_CLI::success(
                'Dry run completed. No database changes.'
            );
            return;
        }

        $expected = (string) (
            $assoc_args['expect-sha256'] ?? ''
        );

        if (!hash_equals($fingerprint, $expected)) {
            WP_CLI::error(
                'Missing or incorrect fingerprint. Run dry run again.'
            );
        }

        if (get_option($option, null) !== $before) {
            WP_CLI::error(
                'Settings changed during verification. Aborted.'
            );
        }

        if (!update_option($option, $after)) {
            WP_CLI::error('Unable to save settings.');
        }

        $saved = get_option($option, null);

        if ($saved !== $after ||
            $protected($saved) !== $protected($before)) {
            WP_CLI::error(
                'Unexpected saved settings. Immediate review required.'
            );
        }

        WP_CLI::success(
            'Only approved Tomato summer-autumn editorial fields updated.'
        );
    },
    [
        'shortdesc' => 'Update Tomato summer-autumn variety guide content.',
        'synopsis' => '[--apply] [--expect-sha256=<hash>]',
    ]
);
