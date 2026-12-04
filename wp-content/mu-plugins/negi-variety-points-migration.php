<?php
/**
 * Plugin Name: Negi variety points migration
 * Description: Imports the initial Negi variety guide copy with WP-CLI.
 */

if (!defined('WP_CLI') || !WP_CLI) {
  return;
}

WP_CLI::add_command('negi migrate-variety-points', static function ($args, $assoc_args): void {
  $papers = tomato_get_available_papers_for_variety_points();
  if (!isset($papers['negi'])) {
    WP_CLI::error('The Negi paper is not available in 品種選びのポイント.');
  }

  $seed = [
    'summer-autumn' => [
      '_heading' => [
        'title' => '春夏作型向け<br>品種選びと最新動向',
        'subtitle' => '春夏ネギの品種選びに必要な視点と、各種苗メーカーが勧める品種を紹介します。（監修：農研機構野菜花き研究部門）',
      ],
      '_expert_intro' => [
        'text' => <<<'INTRO'
        監修：藤戸 聡史
        農研機構 野菜花き研究部門 野菜育種研究領域 露地野菜育種グループ 主任研究員

        春夏ネギの安定生産には産地に適した品種選びや栽培管理が重要だ。農研機構・野菜花き研究部門の監修で各種苗メーカーが薦める春夏作型向けの品種リストと品種選びのポイントを紹介する。
        INTRO,
      ],
      1 => [
        'title' => '3年連続で高温記録更新',
        'text' => <<<'POINT'
        　収穫適期が春から夏であるネギ品種は数多くあるものの、その特徴はさまざまである。春から夏に収穫する作型に用いる品種を選定するためには、目標とする収穫時期や、栽培する地域・土壌に適した品種の特徴を把握しておくことが重要である。

        　品種の特徴を把握するには、種子袋に記載されている品種の特徴欄の内容を読み込むだけではなく、実際に栽培することで、求めている特徴が発揮されているかどうか確かめることが大切だ。

        　例えば、春から初夏に収穫する作型では晩抽性が必要なことはもちろんのことだが、それ以外の特徴で、在圃（ざいほ）性があるため長い期間収穫することができるのか、もしくは肥大・伸張性があり一気に収穫時期を迎えるのかなど、栽培して初めて分かる特徴は多数ある。

        　2025年度の夏（6月から8月）は記録的な高温となり、平均気温偏差は23度と24年度の記録を上回り、3年連続で最も高い記録となった。　歴代最高気温を観測し、猛暑日や40度以上の延べ地点数の記録も更新したほか、多くの地方で過去最も早い梅雨明けとなるなど、季節進行が早まった。この影響もあり、東京都中央卸売市場の統計によると、25年8月中下旬のネギの卸売価格は平年よりも1kgあたり100以上も高く、600円前後で推移した。

        　26年は春からエルニーニョ現象が発生していることが報告されている（6月10日気象庁発表）。　エルニーニョ現象が発生すると、一般的に夏の平均気温が平年並みか低い傾向となることが知られている。だが、前回、エルニーニョ現象が発生した23年度は猛暑だったこともあり、26年度も猛暑になる可能性は捨てきれない。

        　こういった気象条件の予想は直前においても難しく、春夏取り作型の播種（はしゅ）時期に収穫期の気象条件を予想することは不可能だ。
        POINT,
      ],
      2 => [
        'title' => 'BSなど対策資材を活用',
        'text' => <<<'POINT'
        　品種の選定に加えてバイオスティミュラント（BS）資材や酸素供給剤、リビングマルチなどを活用した栽培体系を確立しておくに越したことはない。BS資材や酸素供給剤であれば、高温や土壌過湿などの発生後に葉面散布することで乗り切れるものもある。一方、リビングマルチであれば、どの種子をどの時期に播種するのかなど、事前に計画しておく必要がある。

        　また、近年の気候変動によって病害虫の発生時期も拡大していることから、品種の病害虫に対する得手不得手を理解した上で、経済的被害許容水準（経済的損害をもたらす最低の病害虫密度）を上回らないように適切に防除を行うことも重要である。

        　適切な品種の利用に上記のさまざまな資材をうまく組み合わせつつ、病害虫防除も適切に行うことで、安定した春夏取り作型におけるネギ生産が期待できる。
        POINT,
      ],
    ],
    'winter-spring' => [
      '_heading' => [
        'title' => '秋冬作型向け<br>品種選びと最新動向',
        'subtitle' => '秋冬ネギの品種選びに必要な視点と、各種苗メーカーが勧める品種を紹介します。（監修：農研機構野菜花き研究部門）',
      ],
    ],
  ];

  $settings = tomato_get_raw_variety_points_settings();
  $saved = is_array($settings['negi'] ?? null) ? $settings['negi'] : [];
  $labels = tomato_get_variety_points_season_labels('negi');
  $added = [];

  foreach ($seed as $season => $content) {
    if (tomato_variety_points_paper_has_registered_content([$season => $saved[$season] ?? []])) {
      WP_CLI::log($labels[$season] . ': keeping existing Negi settings.');
      continue;
    }

    $saved[$season] = $content;
    $added[] = $labels[$season];
    WP_CLI::log($labels[$season] . ': seed the heading and subtitle'
      . (isset($content[1]) ? ', expert comment and two point cards.' : '.'));
  }

  if (!$added) {
    WP_CLI::success('No changes needed.');
    return;
  }

  if (!isset($assoc_args['apply'])) {
    WP_CLI::success('Dry run complete. Pass --apply to perform the migration.');
    return;
  }

  $settings['negi'] = $saved;
  if (!update_option(tomato_get_variety_points_option_name(), $settings, false)) {
    WP_CLI::error('Could not save the Negi variety guide settings.');
  }

  WP_CLI::success('Saved Negi variety guide settings for ' . implode(' / ', $added) . '.');
}, [
  'shortdesc' => 'Seed the missing Negi variety guide settings.',
  'synopsis' => '[--apply]',
]);
